<?php

declare(strict_types=1);

namespace Codeva\Watch\Support;

use function preg_match;
use function preg_replace;
use function rawurldecode;
use function str_replace;
use function strtolower;
use function substr;

/**
 * Names the kind of attack a request's path and query look like. Only the
 * name ever leaves the app: never the URL, which can hold whatever the
 * attacker (or a real visitor) put in it.
 *
 * @internal
 */
final class AttackPatterns
{
    /**
     * Longer input is cut before matching: the patterns are simple, but the
     * request line is chosen by whoever sends it.
     */
    private const int MAX_BYTES = 4_096;

    /** Checked in order; the first that matches names the request. */
    private const array CLASSES = [
        'jndi' => '/\$\{\s*jndi\s*:/',
        'sql_injection' => '/\bunion\s+(?:all\s+|distinct\s+)?select\b|\'\s*or\s+\'?\d+\'?\s*=\s*\'?\d+|\bor\s+1\s*=\s*1\b|\b(?:sleep|benchmark|pg_sleep)\s*\(\s*\d|\binformation_schema\b|;\s*drop\s+table\b/',
        'path_traversal' => '/(?:\.\.[\/\\\\]){1,}|\/etc\/(?:passwd|shadow|hosts)\b|\/proc\/self\/|\bwin\.ini\b|\bboot\.ini\b/',
        'php_wrapper' => '/\b(?:php|phar|zip|expect|data|glob):\/\//',
        'code_injection' => '/\b(?:base64_decode|eval|assert|system|shell_exec|passthru|proc_open|popen)\s*\(|<\?php/',
        'xss' => '/<\s*script\b|\bjavascript\s*:|\bon(?:error|load|mouseover)\s*=|<\s*(?:svg|img|iframe)\b[^>]*\bon\w+\s*=/',
    ];

    /** The kinds this class knows, for the server to tell a real class from a typo. */
    public const array NAMES = ['jndi', 'sql_injection', 'path_traversal', 'php_wrapper', 'code_injection', 'xss'];

    /**
     * Decoded twice, as double encoding (%252e%252e) is how scanners slip past
     * filters that decode once.
     */
    public static function classify(string $pathAndQuery): ?string
    {
        if ($pathAndQuery === '') {
            return null;
        }

        $subject = substr($pathAndQuery, 0, self::MAX_BYTES);
        $subject = rawurldecode(rawurldecode(str_replace('+', ' ', $subject)));
        $subject = strtolower((string) preg_replace('/\s+/', ' ', $subject));

        foreach (self::CLASSES as $name => $pattern) {
            if (preg_match($pattern, $subject) === 1) {
                return $name;
            }
        }

        return null;
    }
}
