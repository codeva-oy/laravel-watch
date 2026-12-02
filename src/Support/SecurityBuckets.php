<?php

declare(strict_types=1);

namespace Codeva\Watch\Support;

use function gmdate;
use function hash_hmac;
use function mb_strtolower;
use function substr;
use function trim;

/**
 * Stand-ins for an IP address and a login name that let Watch count "how many
 * different sources" and "how many different accounts" without ever seeing
 * either. Each is a keyed hash (HMAC-SHA256) under a key derived from the
 * app's APP_KEY and the UTC date, cut to 64 bits:
 *
 * - The Watch server does not have APP_KEY, so it cannot try every IPv4
 *   address (or a list of emails) to reverse a bucket.
 * - The key changes every day, so the same address or account cannot be
 *   followed from one day to the next.
 *
 * Without an APP_KEY there is no key to hash with, and no bucket is sent.
 *
 * @internal
 */
final class SecurityBuckets
{
    /** 16 hex characters: 64 bits, plenty to count distinct values, too few to be a fingerprint on its own. */
    public const int LENGTH = 16;

    /** @var array{0: string, 1: string}|null the day and its key, kept for the process (it depends on nothing per request) */
    private ?array $dailyKey = null;

    public function __construct(private readonly string $appKey)
    {
        //
    }

    public function ip(string $ip, float $timestamp): string
    {
        return $this->bucket('ip', $ip, $timestamp);
    }

    /** Lowercased and trimmed, so "Anna@Example.com " and "anna@example.com" are the same account. */
    public function account(string $identifier, float $timestamp): string
    {
        return $this->bucket('account', mb_strtolower(trim($identifier)), $timestamp);
    }

    private function bucket(string $kind, string $value, float $timestamp): string
    {
        if ($value === '' || $this->appKey === '') {
            return '';
        }

        return substr(hash_hmac('sha256', "{$kind}:{$value}", $this->key($timestamp)), 0, self::LENGTH);
    }

    private function key(float $timestamp): string
    {
        $day = gmdate('Y-m-d', (int) $timestamp);

        if ($this->dailyKey === null || $this->dailyKey[0] !== $day) {
            $this->dailyKey = [$day, hash_hmac('sha256', "codeva-watch-security:{$day}", $this->appKey, true)];
        }

        return $this->dailyKey[1];
    }
}
