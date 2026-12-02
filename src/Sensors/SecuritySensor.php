<?php

namespace Codeva\Watch\Sensors;

use Codeva\Watch\Clock;
use Codeva\Watch\State\CommandState;
use Codeva\Watch\State\RequestState;
use Codeva\Watch\Support\AttackPatterns;
use Codeva\Watch\Support\SecurityBuckets;
use Codeva\Watch\Types\Str;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\PasswordResetLinkSent;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function get_object_vars;
use function is_a;
use function is_int;
use function is_object;
use function is_string;
use function method_exists;
use function str_contains;
use function strtolower;

/**
 * Signs of an attack, as they happen: failed logins, lockouts, password resets,
 * failed two-factor codes, requests that look like a probe and the 403, 404
 * (no route), 419 and 429 answers. Each is one small record of what happened,
 * where (the route pattern, never the URL) and two keyed hashes in place of
 * the IP and the login name (SecurityBuckets). Never the email, the username,
 * the IP or the user's id.
 *
 * @internal
 */
final class SecuritySensor
{
    /** The route Laravel's starter kits and Fortify give the "email me a reset link" form. */
    public const string RESET_LINK_ROUTE = 'password.email';

    /** Fortify's event, when Fortify is installed; it carries the user who got the code wrong. */
    public const string TWO_FACTOR_FAILED = 'Laravel\\Fortify\\Events\\TwoFactorAuthenticationFailed';

    /** Login fields that name the account, in the order they are looked for. */
    private const array IDENTIFIER_FIELDS = ['email', 'username', 'login', 'user', 'name', 'phone'];

    /** Answers worth counting on their own: the app said no, or no route matched. */
    private const array STATUSES = [403 => 'forbidden', 404 => 'not_found', 419 => 'csrf_mismatch', 429 => 'throttled'];

    public function __construct(
        private RequestState|CommandState $executionState,
        private Clock $clock,
        private SecurityBuckets $buckets,
    ) {
        //
    }

    /**
     * @return array<mixed>|null null for an event that is not a security signal
     */
    public function authEvent(object $event, ?Request $request): ?array
    {
        return match (true) {
            $event instanceof Failed => $this->record('login_failed', $request, guard: (string) $event->guard, account: self::identifier($event->credentials)),
            $event instanceof Lockout => $this->record('lockout', $event->request, account: self::identifier($event->request->all())),
            $event instanceof PasswordReset => $this->record('password_reset', $request, account: self::userIdentifier($event->user)),
            // The request to the reset-link route is already counted, sent or not (see request()).
            $event instanceof PasswordResetLinkSent => self::routeName($request) === self::RESET_LINK_ROUTE ? null : $this->record('reset_link_requested', $request, account: self::userIdentifier($event->user)),
            is_a($event, self::TWO_FACTOR_FAILED) => $this->record('two_factor_failed', $request, account: self::userIdentifier(get_object_vars($event)['user'] ?? null)),
            default => null,
        };
    }

    /**
     * What one finished request shows: a probe pattern in its path or query, a
     * refusal, a 404 that matched no route, or a request for a reset link.
     *
     * @return list<array<mixed>>
     */
    public function request(Request $request, Response $response): array
    {
        $records = [];

        $pattern = AttackPatterns::classify($request->getRequestUri());

        if ($pattern !== null) {
            $records[] = $this->record('probe', $request, pattern: $pattern, status: $response->getStatusCode());
        }

        $status = $response->getStatusCode();
        $event = self::STATUSES[$status] ?? null;

        // A 404 from a matched route is a missing model, not someone guessing paths.
        if ($event !== null && ($status !== 404 || self::unmatched($request))) {
            $records[] = $this->record($event, $request, status: $status);
        }

        if (self::routeName($request) === self::RESET_LINK_ROUTE && self::method($request) === 'POST') {
            $records[] = $this->record('reset_link_requested', $request, account: self::identifier($request->all()), status: $status);
        }

        return $records;
    }

    /**
     * @return array<mixed>
     */
    private function record(string $event, ?Request $request, string $guard = '', string $account = '', string $pattern = '', ?int $status = null): array
    {
        $now = $this->clock->microtime();

        return [
            'v' => 1,
            't' => 'security',
            'timestamp' => $now,
            'deploy' => $this->executionState->deploy,
            'server' => $this->executionState->server,
            'event' => $event,
            'guard' => Str::tinyText($guard),
            'route' => Str::tinyText(self::routePath($request)),
            'method' => $request === null ? '' : self::method($request),
            'status' => $status,
            'pattern' => $pattern,
            'ip_bucket' => $request === null ? '' : $this->buckets->ip((string) $request->ip(), $now),
            'account_bucket' => $this->buckets->account($account, $now),
        ];
    }

    /**
     * The login name from submitted credentials or form input: the first known
     * field, or else any field named like an email or username. Hashed, never sent.
     * Also how CanaryLogins tells a canary account.
     *
     * @param  array<mixed>  $values
     */
    public static function identifier(array $values): string
    {
        foreach (self::IDENTIFIER_FIELDS as $field) {
            if (is_string($values[$field] ?? null) && $values[$field] !== '') {
                return $values[$field];
            }
        }

        foreach ($values as $key => $value) {
            $key = is_string($key) ? strtolower($key) : '';

            if (is_string($value) && $value !== '' && ! str_contains($key, 'password') && (str_contains($key, 'email') || str_contains($key, 'user'))) {
                return $value;
            }
        }

        return '';
    }

    /** The same name a login would have used, so "one account from many places" lines up with the logins. */
    public static function userIdentifier(mixed $user): string
    {
        if (! is_object($user)) {
            return '';
        }

        try {
            $identifier = method_exists($user, 'getEmailForPasswordReset') ? $user->getEmailForPasswordReset() : (method_exists($user, 'getAuthIdentifier') ? $user->getAuthIdentifier() : null);
        } catch (Throwable) {
            return '';
        }

        return is_string($identifier) || is_int($identifier) ? (string) $identifier : '';
    }

    private static function routePath(?Request $request): string
    {
        $route = $request?->route();

        if (! $route instanceof Route || $route->isFallback) {
            return '';
        }

        return $route->uri() === '/' ? '/' : '/'.$route->uri();
    }

    private static function routeName(?Request $request): ?string
    {
        $route = $request?->route();

        return $route instanceof Route ? $route->getName() : null;
    }

    private static function unmatched(Request $request): bool
    {
        $route = $request->route();

        return ! $route instanceof Route || $route->isFallback;
    }

    /** A malformed method override makes getMethod() throw; the method actually sent will do. */
    private static function method(Request $request): string
    {
        try {
            return Str::tinyText($request->getMethod());
        } catch (Throwable) {
            return Str::tinyText($request->getRealMethod());
        }
    }
}
