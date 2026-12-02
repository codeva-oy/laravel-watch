<?php

declare(strict_types=1);

namespace Codeva\Watch\Support;

use Codeva\Watch\Sensors\SecuritySensor;
use Codeva\Watch\Transport\ServerClient;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\Request;
use Throwable;

use function explode;
use function hash_equals;
use function hash_hmac;
use function json_encode;
use function mb_strcut;
use function mb_strtolower;
use function strlen;
use function substr;
use function trim;

/**
 * Fake admin accounts planted as canary tokens (WATCH_CANARY_LOGINS, printed by
 * watch:canary). A login as one, or a failed try, is sent to Watch at once, on its
 * own and not in a batch, with the IP and user agent: nobody legitimate uses these
 * accounts, so whoever does is the attacker, and that is the evidence.
 *
 * The list holds "reference.hash" pairs, the hash a keyed HMAC of the account's
 * email under its reference, so the .env does not name the accounts. Whoever can
 * read both the .env and the users table could still match them up: the email is
 * not a secret, it is in the database the canary was planted in.
 *
 * At most one report per account and outcome a minute, so a script hammering the
 * login cannot turn the app into a flood of calls to Watch.
 *
 * @internal
 */
final class CanaryLogins
{
    /** The reference is 16 characters, the hash 32 hex characters. */
    private const int REF_LENGTH = 16;

    private const int THROTTLE_SECONDS = 60;

    /** @var array<string, string> reference => hash */
    private array $hashes = [];

    /**
     * @param  list<string>  $entries
     */
    public function __construct(
        array $entries,
        private readonly ServerClient $server,
        private readonly string $token,
    ) {
        foreach ($entries as $entry) {
            [$ref, $hash] = explode('.', trim($entry), 2) + [1 => ''];

            if (strlen($ref) === self::REF_LENGTH && $hash !== '') {
                $this->hashes[$ref] = $hash;
            }
        }
    }

    public static function hash(string $ref, string $identifier): string
    {
        return substr(hash_hmac('sha256', mb_strtolower(trim($identifier)), $ref), 0, 32);
    }

    /** The reference of the canary account this login name is, if it is one. */
    public function match(string $identifier): ?string
    {
        if ($identifier === '') {
            return null;
        }

        foreach ($this->hashes as $ref => $hash) {
            if (hash_equals($hash, self::hash($ref, $identifier))) {
                return $ref;
            }
        }

        return null;
    }

    public function authEvent(object $event): void
    {
        if ($this->hashes === []) {
            return;
        }

        [$identifier, $outcome] = match (true) {
            $event instanceof Failed => [SecuritySensor::identifier($event->credentials), 'failed'],
            $event instanceof Login => [SecuritySensor::userIdentifier($event->user), 'login'],
            default => ['', ''],
        };

        $ref = $this->match($identifier);

        if ($ref !== null) {
            $this->report($ref, $outcome);
        }
    }

    private function report(string $ref, string $outcome): void
    {
        if ($this->server->configured() === false || $this->token === '' || ! $this->firstInAWhile("watch:canary:{$ref}:{$outcome}")) {
            return;
        }

        $request = self::currentRequest();

        $this->server->post('/api/canary-hits', (string) json_encode([
            'canary' => $ref,
            'event' => $outcome,
            'ip' => $request?->ip(),
            'method' => $request?->getRealMethod(),
            'path' => $request === null ? null : mb_strcut('/'.trim($request->path(), '/'), 0, 500),
            'user_agent' => $request === null ? null : (mb_strcut((string) $request->userAgent(), 0, 500) ?: null),
        ]), [
            'Authorization: Bearer '.$this->token,
            'Content-Type: application/json',
            'Accept: application/json',
        ]);
    }

    /** Without a working cache every hit is sent: a missed canary is worse than a repeat. */
    private function firstInAWhile(string $key): bool
    {
        try {
            return Container::getInstance()->make(Cache::class)->add($key, 1, self::THROTTLE_SECONDS);
        } catch (Throwable) {
            return true;
        }
    }

    /** The request being handled, also under Octane, where the container is the request's sandbox. */
    private static function currentRequest(): ?Request
    {
        $container = Container::getInstance();
        $request = $container->bound('request') ? $container->make('request') : null;

        return $request instanceof Request ? $request : null;
    }
}
