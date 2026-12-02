<?php

use Codeva\Watch\Support\SecurityPosture;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Validation\Rules\Password;

function posture(): array
{
    return app(SecurityPosture::class)->collect();
}

afterEach(function () {
    Password::$defaultCallback = null;
    TrustProxies::flushState();
});

it('flags debug on in production, a missing app key and an insecure session cookie', function () {
    config([
        'app.env' => 'production', 'app.debug' => true, 'app.key' => '', 'app.url' => 'http://shop.test',
        'session.driver' => 'redis', 'session.secure' => null, 'session.http_only' => false, 'session.same_site' => 'None', 'session.lifetime' => '43200',
    ]);

    expect(posture())->toMatchArray([
        'production' => true,
        'debug' => true,
        'app_key' => 'missing',
        'url_https' => false,
        'session' => ['driver' => 'redis', 'secure' => false, 'http_only' => false, 'same_site' => 'none', 'encrypt' => false, 'lifetime' => 43200],
    ]);
});

it('passes a well configured app', function () {
    config([
        'app.env' => 'production', 'app.debug' => false, 'app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.url' => 'https://shop.test',
        'session.secure' => true, 'cors.allowed_origins' => ['https://shop.test'], 'cors.supports_credentials' => true,
    ]);
    Password::defaults(fn () => Password::min(12)->uncompromised());

    expect(posture())->toMatchArray([
        'debug' => false,
        'app_key' => 'ok',
        'url_https' => true,
        'password' => ['defaults' => true, 'uncompromised' => true],
        'cors_wildcard_credentials' => false,
        'trusted_proxies_all' => false,
    ])->and(posture()['session']['secure'])->toBeTrue();
});

it('tells a default, weak or unusable app key from a good one, without sending it', function (mixed $key, string $expected) {
    config(['app.key' => $key]);

    $payload = posture();

    expect($payload['app_key'])->toBe($expected)
        ->and(json_encode($payload))->not->toContain((string) $key ?: 'never-empty');
})->with([
    'tutorial key' => ['SomeRandomString', 'default'],
    'all zeros' => ['base64:'.base64_encode(str_repeat("\0", 32)), 'default'],
    'wrong length' => ['base64:'.base64_encode(random_bytes(10)), 'invalid'],
    'not base64' => ['base64:@@@', 'invalid'],
    'null' => [null, 'missing'],
]);

it('reports password defaults without uncompromised, and none at all', function () {
    expect(posture()['password'])->toBe(['defaults' => false, 'uncompromised' => false]);

    Password::defaults(fn () => Password::min(8));

    expect(posture()['password'])->toBe(['defaults' => true, 'uncompromised' => false]);
});

it('reports unknown rather than failing when a check throws', function () {
    Password::defaults(fn () => throw new RuntimeException('boom'));

    expect(posture()['password'])->toBe(['defaults' => true, 'uncompromised' => null]);
});

it('flags CORS for any origin with credentials, and trusting every proxy', function () {
    config(['cors.allowed_origins' => ['*'], 'cors.supports_credentials' => true]);
    TrustProxies::at('*');

    expect(posture())->toMatchArray(['cors_wildcard_credentials' => true, 'trusted_proxies_all' => true]);
});

it('says whether remote connections are encrypted, never where they go', function () {
    config([
        'database.default' => 'pgsql',
        'database.connections.pgsql' => ['driver' => 'pgsql', 'host' => 'db.example.com', 'sslmode' => 'prefer'],
        'database.redis.default' => ['host' => 'tls://cache.example.com', 'port' => 6379],
        'mail.default' => 'smtp',
        'mail.mailers.smtp' => ['transport' => 'smtp', 'host' => 'smtp.example.com', 'port' => 587, 'auto_tls' => false],
    ]);

    $payload = posture();

    expect($payload['tls'])->toBe([
        'database' => ['remote' => true, 'encrypted' => false],
        'redis' => ['remote' => true, 'encrypted' => true],
        'mail' => ['remote' => true, 'encrypted' => false],
    ])->and(json_encode($payload))->not->toContain('example.com');

    config(['database.connections.pgsql.sslmode' => 'verify-full', 'database.connections.pgsql.host' => '10.0.0.5']);

    expect(posture()['tls']['database'])->toBe(['remote' => false, 'encrypted' => true]);
});

it('tells remote hosts from local, private and service names', function (string $host, ?bool $remote) {
    expect(SecurityPosture::isRemoteHost($host))->toBe($remote);
})->with([
    ['127.0.0.1', false],
    ['localhost', false],
    ['/var/run/mysqld.sock', false],
    ['mysql', false],
    ['192.168.1.20', false],
    ['db.internal', false],
    ['203.0.113.10', true],
    ['my-db.abc123.eu-north-1.rds.amazonaws.com', true],
    ['', null],
]);

it('reports the tools it does not find as not installed', function () {
    expect(posture()['tools'])->toBe([
        'telescope' => ['installed' => false, 'enabled' => false],
        'debugbar' => ['installed' => false, 'enabled' => false],
        'clockwork' => ['installed' => false, 'enabled' => false],
        'ignition' => ['installed' => false, 'enabled' => false],
        'log_viewer' => ['installed' => false, 'enabled' => false],
    ])->and(posture()['two_factor'])->toBe(['fortify' => false, 'enabled' => null])
        ->and(posture()['dashboards']['horizon'])->toBe(['installed' => false, 'gate' => null, 'open' => null]);
});

it('finds cookie encryption in the web middleware group', function () {
    expect(posture()['cookies_encrypted'])->toBeTrue();
});
