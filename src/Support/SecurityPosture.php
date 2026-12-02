<?php

declare(strict_types=1);

namespace Codeva\Watch\Support;

use Closure;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Encryption\Encrypter;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rules\Password;
use ReflectionProperty;
use Throwable;

use function array_intersect;
use function array_unique;
use function base64_decode;
use function class_exists;
use function count;
use function explode;
use function filter_var;
use function in_array;
use function is_a;
use function is_array;
use function is_callable;
use function is_numeric;
use function is_string;
use function max;
use function method_exists;
use function min;
use function parse_str;
use function parse_url;
use function preg_match;
use function reset;
use function str_contains;
use function str_ends_with;
use function str_split;
use function str_starts_with;
use function strtolower;
use function substr;
use function trim;
use function value;

/**
 * How the app is configured where security is concerned, as flags and short
 * names only: never a secret, a host or any other value from the environment.
 * Each check stands alone and reports null ("unknown") when it cannot tell or
 * fails, so a broken check never costs the rest of the inventory.
 *
 * @phpstan-type Tool array{installed: bool, enabled: bool|null}
 * @phpstan-type Dashboard array{installed: bool, gate: bool|null, open: bool|null}
 * @phpstan-type Connection array{remote: bool|null, encrypted: bool|null}
 * @phpstan-type Posture array{
 *     version: int,
 *     production: bool,
 *     debug: bool|null,
 *     app_key: 'ok'|'missing'|'default'|'invalid'|null,
 *     url_https: bool|null,
 *     session: array{driver: string|null, secure: bool|null, http_only: bool|null, same_site: 'lax'|'strict'|'none'|null, encrypt: bool|null, lifetime: int|null},
 *     cookies_encrypted: bool|null,
 *     tools: array{telescope: Tool, debugbar: Tool, clockwork: Tool, ignition: Tool, log_viewer: Tool},
 *     dashboards: array{horizon: Dashboard, telescope: Dashboard, pulse: Dashboard},
 *     password: array{defaults: bool|null, uncompromised: bool|null},
 *     cors_wildcard_credentials: bool|null,
 *     trusted_proxies_all: bool|null,
 *     tls: array{database: Connection, redis: Connection, mail: Connection},
 *     two_factor: array{fortify: bool, enabled: bool|null},
 * }
 *
 * @internal
 */
final class SecurityPosture
{
    /** Raised when a check changes meaning, so the server can tell old answers apart. */
    public const int VERSION = 1;

    /** Environments that count as production. */
    private const array PRODUCTION = ['production', 'prod', 'live'];

    /**
     * Keys copied from examples and tutorials: compared here, never sent.
     */
    private const array KNOWN_KEYS = ['SomeRandomString', 'SomeRandomKey', 'base64:', 'secret', 'changeme'];

    public function __construct(
        private readonly Application $app,
        private readonly Config $config,
    ) {
        //
    }

    /**
     * @return Posture
     */
    public function collect(): array
    {
        // Resolving the HTTP kernel applies bootstrap/app.php's middleware, trusted proxies included.
        $kernel = $this->check(fn () => $this->app->bound(HttpKernel::class) ? $this->app->make(HttpKernel::class) : null);
        // Renamed when it moved to fruitcake/laravel-debugbar.
        $debugbar = class_exists('Fruitcake\LaravelDebugbar\ServiceProvider') ? 'Fruitcake\LaravelDebugbar\ServiceProvider' : 'Barryvdh\Debugbar\ServiceProvider';

        return [
            'version' => self::VERSION,
            'production' => self::isProduction((string) $this->config->get('app.env', 'production')),
            'debug' => $this->check(fn () => (bool) $this->config->get('app.debug')),
            'app_key' => $this->check(fn () => self::appKey($this->config->get('app.key'), (string) $this->config->get('app.cipher', 'AES-256-CBC'))),
            'url_https' => $this->check(fn () => is_string($url = $this->config->get('app.url')) && $url !== '' ? str_starts_with(strtolower($url), 'https://') : null),
            'session' => [
                'driver' => $this->check(fn () => self::name($this->config->get('session.driver'))),
                'secure' => $this->check(fn () => (bool) $this->config->get('session.secure')),
                'http_only' => $this->check(fn () => (bool) $this->config->get('session.http_only', true)),
                'same_site' => $this->check(fn () => self::sameSite($this->config->get('session.same_site'))),
                'encrypt' => $this->check(fn () => (bool) $this->config->get('session.encrypt', false)),
                'lifetime' => $this->check(fn () => is_numeric($lifetime = $this->config->get('session.lifetime')) ? max(0, min((int) $lifetime, 10_000_000)) : null),
            ],
            'cookies_encrypted' => $this->check(fn () => $kernel === null ? null : $this->cookiesEncrypted($kernel)),
            'tools' => [
                'telescope' => $this->tool('Laravel\Telescope\Telescope', 'Laravel\Telescope\TelescopeServiceProvider', fn () => $this->config->get('telescope.enabled', true) !== false),
                'debugbar' => $this->tool($debugbar, $debugbar, fn () => (bool) (value($this->config->get('debugbar.enabled')) ?? $this->config->get('app.debug'))),
                'clockwork' => $this->tool('Clockwork\Clockwork', 'Clockwork\Support\Laravel\ClockworkServiceProvider', fn () => (bool) ($this->config->get('clockwork.enable') ?? $this->config->get('app.debug'))),
                // Ignition only shows itself when debug is on.
                'ignition' => $this->tool('Spatie\LaravelIgnition\IgnitionServiceProvider', 'Spatie\LaravelIgnition\IgnitionServiceProvider', fn () => (bool) $this->config->get('app.debug')),
                'log_viewer' => $this->logViewer(),
            ],
            'dashboards' => [
                'horizon' => $this->dashboard('Laravel\Horizon\HorizonServiceProvider', 'viewHorizon', fn () => (bool) self::call('Laravel\Horizon\Horizon', 'check', Request::create('/horizon'))),
                'telescope' => $this->dashboard('Laravel\Telescope\TelescopeServiceProvider', 'viewTelescope', fn () => (bool) self::call('Laravel\Telescope\Telescope', 'check', Request::create('/telescope'))),
                'pulse' => $this->dashboard('Laravel\Pulse\PulseServiceProvider', 'viewPulse', fn () => Gate::forUser(null)->allows('viewPulse')),
            ],
            'password' => $this->password(),
            'cors_wildcard_credentials' => $this->check(fn () => in_array('*', (array) $this->config->get('cors.allowed_origins', []), true) && $this->config->get('cors.supports_credentials') === true),
            'trusted_proxies_all' => $this->check(fn () => $kernel === null ? null : self::trustsAllProxies()),
            'tls' => [
                'database' => $this->connection(fn () => $this->database()),
                'redis' => $this->connection(fn () => $this->redis()),
                'mail' => $this->connection(fn () => $this->mail()),
            ],
            'two_factor' => $this->twoFactor(),
        ];
    }

    public static function isProduction(string $environment): bool
    {
        return in_array(strtolower(trim($environment)), self::PRODUCTION, true);
    }

    /**
     * Whether the key can encrypt at all, and is not one copied from somewhere.
     *
     * @return 'ok'|'missing'|'default'|'invalid'
     */
    public static function appKey(mixed $key, string $cipher): string
    {
        if (! is_string($key) || trim($key) === '') {
            return 'missing';
        }

        if (in_array($key, self::KNOWN_KEYS, true)) {
            return 'default';
        }

        $raw = str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7), true) : $key;

        if ($raw === false) {
            return 'invalid';
        }

        // All zeros, one letter repeated and the like: anyone can guess it.
        if (count(array_unique(str_split($raw))) <= 2) {
            return 'default';
        }

        return Encrypter::supported($raw, $cipher) ? 'ok' : 'invalid';
    }

    /**
     * Whether a host is reached over a network someone else could be on: not the
     * machine itself, a private address or a bare service name (Docker, Kubernetes).
     */
    public static function isRemoteHost(mixed $host): ?bool
    {
        if (! is_string($host) || ($host = strtolower(trim($host, " \t\n\r\0\x0B[]"))) === '') {
            return null;
        }

        if ($host === 'localhost' || str_starts_with($host, '/') || ! str_contains($host, '.') && ! str_contains($host, ':')) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }

        foreach (['.internal', '.local', '.localhost', '.lan', '.svc', '.test'] as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $check
     * @return T|null
     */
    private function check(Closure $check): mixed
    {
        try {
            return $check();
        } catch (Throwable) {
            return null;
        }
    }

    private function loaded(string $provider): bool
    {
        return (bool) $this->check(fn () => $this->app->getProviders($provider) !== []);
    }

    /**
     * @param  Closure(): bool  $enabled
     * @return array{installed: bool, enabled: bool|null}
     */
    private function tool(string $class, string $provider, Closure $enabled): array
    {
        $installed = class_exists($class);

        return ['installed' => $installed, 'enabled' => $installed ? ($this->loaded($provider) ? $this->check($enabled) : false) : false];
    }

    /**
     * opcodesio/log-viewer can be switched off in config; rap2hpoutre/laravel-log-viewer
     * shows wherever the app routes it, which cannot be told from here.
     *
     * @return array{installed: bool, enabled: bool|null}
     */
    private function logViewer(): array
    {
        if (class_exists('Opcodes\LogViewer\LogViewerServiceProvider')) {
            return $this->tool('Opcodes\LogViewer\LogViewerServiceProvider', 'Opcodes\LogViewer\LogViewerServiceProvider', fn () => (bool) $this->config->get('log-viewer.enabled', true));
        }

        $installed = class_exists('Rap2hpoutre\LaravelLogViewer\LaravelLogViewerServiceProvider');

        return ['installed' => $installed, 'enabled' => $installed ? null : false];
    }

    /**
     * Whether its gate exists, and whether someone who is not signed in gets in:
     * the package's own check, asked with a request that has no user.
     *
     * @param  Closure(): bool  $guestAllowed
     * @return array{installed: bool, gate: bool|null, open: bool|null}
     */
    private function dashboard(string $provider, string $gate, Closure $guestAllowed): array
    {
        if (! $this->loaded($provider)) {
            return ['installed' => false, 'gate' => null, 'open' => null];
        }

        return ['installed' => true, 'gate' => $this->check(fn () => Gate::has($gate)), 'open' => $this->check($guestAllowed)];
    }

    /**
     * @return array{defaults: bool|null, uncompromised: bool|null}
     */
    private function password(): array
    {
        $defaults = $this->check(fn () => Password::$defaultCallback !== null);

        if ($defaults !== true) {
            return ['defaults' => $defaults, 'uncompromised' => $defaults === false ? false : null];
        }

        // A default that is some other rule than Password fails here, and stays unknown.
        return ['defaults' => true, 'uncompromised' => $this->check(fn (): bool => (bool) (new ReflectionProperty(Password::class, 'uncompromised'))->getValue(Password::default()))];
    }

    private function cookiesEncrypted(object $kernel): ?bool
    {
        if (! method_exists($kernel, 'getMiddlewareGroups')) {
            return null;
        }

        $web = $kernel->getMiddlewareGroups()['web'] ?? null;

        if (! is_array($web)) {
            return null;
        }

        foreach ($web as $middleware) {
            if (is_string($middleware) && is_a(explode(':', $middleware, 2)[0], EncryptCookies::class, true)) {
                return true;
            }
        }

        return false;
    }

    /** Set by `$middleware->trustProxies(at: '*')`, or on an app's own TrustProxies middleware. */
    private static function trustsAllProxies(): bool
    {
        $proxies = (new ReflectionProperty(TrustProxies::class, 'alwaysTrustProxies'))->getValue();

        $legacy = 'App\Http\Middleware\TrustProxies';

        if ($proxies === null && is_a($legacy, TrustProxies::class, true)) {
            $proxies = (new ReflectionProperty($legacy, 'proxies'))->getDefaultValue();
        }

        return array_intersect((array) $proxies, ['*', '**']) !== [];
    }

    /**
     * @param  Closure(): array{remote: bool|null, encrypted: bool|null}  $read
     * @return array{remote: bool|null, encrypted: bool|null}
     */
    private function connection(Closure $read): array
    {
        return $this->check($read) ?? ['remote' => null, 'encrypted' => null];
    }

    /**
     * @return array{remote: bool|null, encrypted: bool|null}
     */
    private function database(): array
    {
        $connection = $this->config->get('database.connections.'.$this->config->get('database.default'));

        if (! is_array($connection) || ($connection['driver'] ?? null) === 'sqlite') {
            return ['remote' => false, 'encrypted' => null];
        }

        $url = is_string($connection['url'] ?? null) ? parse_url($connection['url']) : false;
        $host = is_array($url) && isset($url['host']) ? $url['host'] : $connection['host'] ?? null;
        $host = is_array($host) ? reset($host) : $host;

        parse_str(is_array($url) ? $url['query'] ?? '' : '', $query);
        $options = is_array($connection['options'] ?? null) ? $connection['options'] : [];

        $encrypted = match ($connection['driver'] ?? null) {
            'pgsql' => in_array($query['sslmode'] ?? $connection['sslmode'] ?? 'prefer', ['require', 'verify-ca', 'verify-full'], true),
            // PDO::MYSQL_ATTR_SSL_CA and Pdo\Mysql::ATTR_SSL_CA are both 1009.
            'mysql', 'mariadb' => ($options[1009] ?? null) !== null && $options[1009] !== '',
            'sqlsrv' => in_array(strtolower((string) ($connection['encrypt'] ?? '')), ['yes', 'true', '1', 'strict'], true),
            default => null,
        };

        return ['remote' => self::isRemoteHost($host), 'encrypted' => $encrypted];
    }

    /**
     * @return array{remote: bool|null, encrypted: bool|null}
     */
    private function redis(): array
    {
        $connection = $this->config->get('database.redis.default');

        if (! is_array($connection)) {
            return ['remote' => null, 'encrypted' => null];
        }

        $url = is_string($connection['url'] ?? null) && $connection['url'] !== '' ? parse_url($connection['url']) : false;
        $host = is_array($url) && isset($url['host']) ? $url['host'] : $connection['host'] ?? null;
        $scheme = strtolower((string) (is_array($url) ? $url['scheme'] ?? '' : $connection['scheme'] ?? ''));

        if (is_string($host) && preg_match('#^(\w+)://(.*)$#', $host, $match) === 1) {
            [$scheme, $host] = [strtolower($match[1]), $match[2]];
        }

        return ['remote' => self::isRemoteHost($host), 'encrypted' => in_array($scheme, ['tls', 'rediss', 'ssl'], true)];
    }

    /**
     * API mailers (SES, Postmark, Resend, Mailgun) always use HTTPS. SMTP upgrades
     * with STARTTLS when the server offers it, unless auto_tls is switched off.
     *
     * @return array{remote: bool|null, encrypted: bool|null}
     */
    private function mail(): array
    {
        $mailer = $this->config->get('mail.mailers.'.$this->config->get('mail.default'));
        $transport = is_array($mailer) ? $mailer['transport'] ?? null : null;

        return match ($transport) {
            'smtp' => [
                'remote' => self::isRemoteHost($mailer['host'] ?? null),
                'encrypted' => ($mailer['scheme'] ?? null) === 'smtps' || (int) ($mailer['port'] ?? 0) === 465 || ($mailer['auto_tls'] ?? true) !== false,
            ],
            'ses', 'ses-v2', 'postmark', 'resend', 'mailgun' => ['remote' => true, 'encrypted' => true],
            'log', 'array', 'sendmail' => ['remote' => false, 'encrypted' => null],
            default => ['remote' => null, 'encrypted' => null],
        };
    }

    /**
     * @return array{fortify: bool, enabled: bool|null}
     */
    private function twoFactor(): array
    {
        if (! class_exists('Laravel\Fortify\Features') || ! $this->loaded('Laravel\Fortify\FortifyServiceProvider')) {
            return ['fortify' => false, 'enabled' => null];
        }

        return ['fortify' => true, 'enabled' => $this->check(fn () => (bool) self::call('Laravel\Fortify\Features', 'canManageTwoFactorAuthentication'))];
    }

    /** A static method of an optional package, null when it is not there. */
    private static function call(string $class, string $method, mixed ...$arguments): mixed
    {
        $callable = [$class, $method];

        return is_callable($callable) ? $callable(...$arguments) : null;
    }

    private static function name(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[a-z0-9_-]{1,32}$/i', $value) === 1 ? strtolower($value) : (is_string($value) ? 'custom' : null);
    }

    /**
     * @return 'lax'|'strict'|'none'|null
     */
    private static function sameSite(mixed $value): ?string
    {
        $value = is_string($value) ? strtolower($value) : null;

        return in_array($value, ['lax', 'strict', 'none'], true) ? $value : null;
    }
}
