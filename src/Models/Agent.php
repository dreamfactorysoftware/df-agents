<?php

namespace DreamFactory\Core\Agents\Models;

use DreamFactory\Core\Agents\Support\OldKeys;
use DreamFactory\Core\Models\App;
use DreamFactory\Core\Models\BaseSystemModel;
use DreamFactory\Core\Models\Role;
use DreamFactory\Core\Models\Service;
use DreamFactory\Core\Models\User;

/**
 * An AI agent: a first-class API consumer with its own identity, a Role
 * (existing RBAC) and a short-lived API key.
 *
 * Auth reuse: rather than build a parallel auth stack, each agent provisions a
 * backing App named "agent:{id}" carrying the same role_id + api_key. The whole
 * existing api_key -> App -> role.services pipeline (REST RBAC, MCP service
 * discovery, audit tagging) then works unchanged. The ONLY net-new auth code is
 * the TTL gate (AgentKeyTtl middleware), since DF has no key-expiry concept.
 *
 * @property int    $id
 * @property string $name
 * @property string $api_key
 * @property int    $role_id
 * @property int    $key_ttl_hours
 * @property string $key_issued_at
 */
class Agent extends BaseSystemModel
{
    protected $table = 'agents';

    protected $fillable = [
        'name',
        'description',
        'owner_id',
        'role_id',
        'api_key',
        'key_ttl_hours',
        'is_active',
        'skills',
        'chat_service_id',
    ];

    protected $guarded = [
        'id',
        'key_issued_at',
        'last_active_at',
        'created_date',
        'last_modified_date',
        'created_by_id',
        'last_modified_by_id',
    ];

    protected $casts = [
        'id'              => 'integer',
        'owner_id'        => 'integer',
        'role_id'         => 'integer',
        'key_ttl_hours'   => 'integer',
        'is_active'       => 'boolean',
        // JSON array of capability keywords, matched by AgentRouteResource.
        'skills'          => 'array',
        'chat_service_id' => 'integer',
    ];

    // Defaults present in memory on create, so the saved hook syncs an ACTIVE
    // backing app (DB-level defaults don't reach the model before the hook runs).
    protected $attributes = [
        'is_active'     => true,
        'key_ttl_hours' => 4,
    ];

    protected $rules = [
        'name'          => 'required|regex:/(^[A-Za-z0-9_\-]+$)+/',
        'role_id'       => 'required|integer',
        'key_ttl_hours' => 'integer|min:1|max:24',
    ];

    /**
     * Transient reason tag ('manual', 'owner_deactivated', 'owner_deleted')
     * read by the saved hook when is_active flips. Declared property, so it
     * bypasses Eloquent attribute magic and is never persisted.
     */
    public ?string $lifecycleReason = null;

    /**
     * Sponsor rule: an agent may not outlive its owner's account. Called when
     * a user is deactivated or deleted; each owned agent suspends (backing app
     * deactivates via the saved hook, so its key stops authenticating) until
     * re-sponsored.
     */
    public static function suspendOwnedBy(int $ownerId, string $reason): int
    {
        $count = 0;
        foreach (static::where('owner_id', $ownerId)->where('is_active', true)->get() as $agent) {
            $agent->lifecycleReason = $reason;
            $agent->is_active = false;
            $agent->save();
            $count++;
        }
        return $count;
    }

    public static function boot()
    {
        parent::boot();

        // Mint a key + start the TTL clock on creation.
        static::creating(function (Agent $agent) {
            // The core invariant: every agent is bonded to a live human owner.
            // 100% traceable or it doesn't run — no orphan agents, ever.
            if (empty($agent->owner_id)) {
                throw new \DreamFactory\Core\Exceptions\BadRequestException(
                    'Every agent must be bonded to a human owner (owner_id is required).'
                );
            }
            $owner = \DreamFactory\Core\Models\User::find($agent->owner_id);
            if (!$owner || !$owner->is_active) {
                throw new \DreamFactory\Core\Exceptions\BadRequestException(
                    'Agent owner_id must reference an active user account.'
                );
            }
            if (empty($agent->api_key)) {
                $agent->api_key = App::generateApiKey($agent->name);
            }
            $agent->key_issued_at = $agent->key_issued_at ?? now();
            return true;
        });

        // Keep the backing App in lock-step with the agent's role + key.
        static::saved(function (Agent $agent) {
            $agent->syncBackingApp();

            // Lifecycle alert on every activation flip: the kill switch and the
            // sponsor auto-suspend both land here, tagged with their reason.
            if ($agent->wasChanged('is_active')) {
                \DreamFactory\Core\Agents\Support\AgentAlerts::lifecycle(
                    $agent,
                    $agent->lifecycleReason ?? 'manual'
                );
                $agent->lifecycleReason = null;
            }
            return true;
        });

        static::deleted(function (Agent $agent) {
            $agent->removeBackingApp();
            return true;
        });
    }

    public function owner()
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function role()
    {
        return $this->belongsTo(Role::class, 'role_id');
    }

    public function access_requests()
    {
        return $this->hasMany(AgentAccessRequest::class, 'agent_id');
    }

    /** The agent's chat persona service, handed out by the route resource. */
    public function chat_service()
    {
        return $this->belongsTo(Service::class, 'chat_service_id');
    }

    /** Stable name for this agent's backing App, independent of key rotation. */
    public function backingAppName(): string
    {
        return 'agent:' . $this->id;
    }

    /** The agent id in a backing App's name (see backingAppName()), null for any other app. */
    public static function idFromAppName(?string $name): ?int
    {
        return preg_match('/^agent:(\d+)$/D', (string) $name, $m) ? (int) $m[1] : null;
    }

    /** True once key_issued_at + key_ttl_hours has elapsed. */
    public function keyExpired(): bool
    {
        if (empty($this->key_issued_at)) {
            return false;
        }
        $issued = $this->key_issued_at instanceof \DateTimeInterface
            ? $this->key_issued_at
            : new \DateTime((string)$this->key_issued_at);
        $expiresAt = (clone $issued)->modify('+' . (int)$this->key_ttl_hours . ' hours');
        return now() > $expiresAt;
    }

    /** Issue a fresh key and restart the TTL clock (used on access approval). */
    public function rotateKey(): void
    {
        $this->api_key = App::generateApiKey($this->name);
        $this->key_issued_at = now();
        $this->save();
    }

    /**
     * Provision/update the hidden backing App so existing auth+RBAC+audit treat
     * the agent key like any app key.
     *
     * ponytail: backing apps surface in the API Keys list as "agent:N". Harmless;
     * hide them with a list filter only if it actually bothers anyone.
     */
    public function syncBackingApp(): void
    {
        $app = App::whereName($this->backingAppName())->first() ?: new App();
        $app->name = $this->backingAppName();
        $app->description = 'Backing app for agent "' . $this->name . '" (managed by df-agents).';
        $app->role_id = $this->role_id;
        $app->api_key = $this->api_key;
        $app->is_active = (bool)$this->is_active;
        $app->type = 0;
        $app->save();
    }

    public function removeBackingApp(): void
    {
        // Through the model, so the app's deleted event runs.
        foreach (App::whereName($this->backingAppName())->get() as $app) {
            $app->delete();
            OldKeys::remember($app, $app->api_key, $this->name);
        }
    }
}
