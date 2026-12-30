<?php

namespace DreamFactory\Core\Agents\Support;

use DreamFactory\Core\Http\Middleware\AuthCheck;
use DreamFactory\Core\Models\App;
use DreamFactory\Core\Utility\Session;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Why a call was turned away, and by whose key it came.
 *
 * Read from the state the request left behind (session, app, role) in the
 * order auth_check and access_check look at it, not from the wording of the
 * answer, which differs between df-core versions.
 */
final class Refusal
{
    public const NOT_ALLOWED = 'not_allowed';
    public const KEY_OFF = 'key_off';
    public const ROLE_OFF = 'role_off';
    public const NO_ROLE = 'no_role';
    public const UNKNOWN_KEY = 'unknown_key';
    public const OLD_KEY = 'old_key';
    public const NO_KEY = 'no_key';
    public const SIGNED_OUT = 'signed_out';
    public const BAD_LOGIN = 'bad_login';
    /** The role gives rows of whoever calls: nobody is signed in, or the person has no value for it. */
    public const NEEDS_PERSON = 'needs_person';
    public const NO_VALUE = 'no_value';
    public const OTHER = 'other';

    private function __construct(
        public readonly string $reason,
        /** The app whose key was sent, also when that key no longer works. */
        public readonly ?int $appId = null,
        public readonly ?string $appName = null,
        public readonly ?int $roleId = null,
    ) {
    }

    /**
     * A call that did not get past the access check. Null when it was not turned
     * away for who sent it, but failed for another reason.
     */
    public static function before(Request $request, int $status, ?string $message): ?self
    {
        $key = AuthCheck::getApiKey($request);
        $token = Session::getSessionToken();
        $login = empty($token) && !empty($request->getUser()) && !Session::isAuthenticated();

        $refused = in_array($status, [401, 403], true)
            // A wrong Basic login is answered with 500 by df-core versions that do not map it.
            || ($status === 500 && $login && $message === 'Invalid credentials.')
            // access_check: no key, a key it does not know, or neither key nor person has a role
            || ($status === 400 && empty(Session::getRoleId()));
        if (!$refused) {
            return null;
        }

        $appId = Session::get('app.id') ?: App::getAppIdByApiKey($key);
        $app = $appId ? DB::table('app')->where('id', $appId)->first(['id', 'name', 'is_active', 'role_id']) : null;
        $old = (!$app && $key !== null) ? OldKeys::find($key) : null;
        $roleId = Session::getRoleId() ?: ($app->role_id ?? null);

        $reason = match (true) {
            Session::getBool('token_expired'),
            Session::getBool('token_blacklisted'),
            Session::getBool('token_invalid')      => self::SIGNED_OUT,
            $login && $status !== 403              => self::BAD_LOGIN,
            $app && !$app->is_active               => self::KEY_OFF,
            // a session whose user was switched off or deleted
            !empty($token) && !Session::isAuthenticated() => self::SIGNED_OUT,
            $old !== null                          => self::OLD_KEY,
            !$app && $key !== null                 => self::UNKNOWN_KEY,
            // signed requests (AAuth) carry their own proof instead of a key
            $request->headers->has('Signature-Key') => self::OTHER,
            $key === null && $roleId === null      => self::NO_KEY,
            $roleId === null                       => self::NO_ROLE,
            !self::roleIsActive((int) $roleId)     => self::ROLE_OFF,
            default                                => self::NOT_ALLOWED,
        };
        // Turned away for something else, a call is not put down to the app its old key was from.
        $old = $reason === self::OLD_KEY ? $old : null;

        return new self(
            $reason,
            $app->id ?? $old->app_id ?? null,
            $app->name ?? $old->name ?? null,
            $roleId === null ? null : (int) $roleId
        );
    }

    /** A 401 or 403 from the service itself, after the access check had let the call through. */
    public static function after(?string $message): self
    {
        // Services check the role again for what they find on the way (related
        // tables, a table named in the body) with Session::checkServicePermission();
        // these are the two ways its message names the role.
        $byRole = $message !== null
            && preg_match("/not allowed by this user.{1,6}s role|role does not allow/", $message) === 1;

        // the two endings of df-core's FilterValues
        return new self(match (true) {
            $byRole => self::NOT_ALLOWED,
            $message !== null && str_contains($message, ' depends on who is signed in.') => self::NEEDS_PERSON,
            $message !== null && str_contains($message, ' depends on a value that is not set for this caller.') => self::NO_VALUE,
            default => self::OTHER,
        });
    }

    /**
     * The service and table a role does not cover, as the answer names them. For
     * a call with related records these are often not the ones in its path.
     *
     * @return array{0: string, 1: ?string}|null null when the answer names none
     */
    public static function notCovered(?string $message): ?array
    {
        // The messages of access_check and Session::checkServicePermission(), HTML-encoded in an answer.
        $text = html_entity_decode((string) $message, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (preg_match('#role does not allow \w+ on ([^/\s]+?)(?:/(.*?))?\.(?: An administrator can |\s*$)#su', $text, $m)) {
            [$service, $component] = [$m[1], $m[2] ?? ''];
        } elseif (preg_match("#access to (?:component '(.*?)' of )?service '([^']+)' is not allowed by this user#su", $text, $m)) {
            [$component, $service] = [$m[1], $m[2]];
        } else {
            return null;
        }
        $service = Text::fit(strtolower($service), 128);

        return $service === null ? null : [$service, QueryShape::table($component)];
    }

    private static function roleIsActive(int $roleId): bool
    {
        return (bool) DB::table('role')->where('id', $roleId)->value('is_active');
    }
}
