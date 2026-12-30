<?php

namespace DreamFactory\Core\Agents\Support;

use DreamFactory\Core\Agents\Models\Agent;
use DreamFactory\Core\Models\App;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * API keys that no longer work because they were replaced or their app was
 * deleted (app_old_key). Only a SHA-256 digest is kept, enough to recognize
 * the key when a client still sends it and to say whose it was.
 */
final class OldKeys
{
    public const TABLE = 'app_old_key';

    /**
     * Called from the App model's saved and deleted events. Never fails the change itself.
     *
     * @param string|null $name whose key it was, when that is not the app's name
     */
    public static function remember(App $app, ?string $key, ?string $name = null): void
    {
        if ($key === null || $key === '') {
            return;
        }

        try {
            // Asked first: on PostgreSQL a failed insert would also undo the
            // transaction the change runs in.
            if (!Schema::hasTable(self::TABLE)) {
                return;
            }
            DB::table(self::TABLE)->updateOrInsert(['digest' => self::digest($key)], [
                'app_id'     => $app->id,
                'name'       => Text::fit($name ?? self::nameOf($app), 80) ?? '',
                'retired_at' => Carbon::now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('app_old_key write failed: ' . $e->getMessage());
        }
    }

    /** @return object{app_id: int, name: string}|null */
    public static function find(string $key): ?object
    {
        try {
            return DB::table(self::TABLE)->where('digest', self::digest($key))->first(['app_id', 'name']);
        } catch (\Throwable) {
            // The table arrives with this package's migrations.
            return null;
        }
    }

    public static function prune(\DateTimeInterface $before): int
    {
        return Schema::hasTable(self::TABLE)
            ? DB::table(self::TABLE)->where('retired_at', '<', $before)->delete()
            : 0;
    }

    private static function digest(string $key): string
    {
        return hash('sha256', $key);
    }

    /** An agent's key belongs to a backing app named "agent:{id}"; people know the agent's own name. */
    private static function nameOf(App $app): string
    {
        $agentId = Agent::idFromAppName($app->name);

        return ($agentId ? Agent::whereId($agentId)->value('name') : null) ?? (string) $app->name;
    }
}
