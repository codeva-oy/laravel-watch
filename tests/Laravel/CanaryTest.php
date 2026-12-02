<?php

use Codeva\Watch\Support\CanaryLogins;
use Codeva\Watch\Transport\ServerClient;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/watch-canary-'.uniqid();
    mkdir($this->dir);
    $this->port = freePort();
    $this->stub = startStub($this->dir, $this->port);
});

afterEach(function () {
    proc_terminate($this->stub, 9);
    @exec('rm -rf '.escapeshellarg($this->dir));
    putenv('WATCH_SERVER_URL');
    putenv('WATCH_CANARY_LOGINS');
});

/** Sets these canary accounts; the provider reads them while registering, so boot again after. */
function canaryLoginsEnv(int $port, string ...$emails): string
{
    $ref = 'abcdefghijklmnop';
    $entries = array_map(fn (string $email) => $ref.'.'.CanaryLogins::hash($ref, $email), $emails);

    putenv("WATCH_SERVER_URL=http://127.0.0.1:{$port}");
    putenv('WATCH_CANARY_LOGINS='.implode(',', $entries));

    return $ref;
}

function loginRequest(): void
{
    app()->instance('request', Request::create('/login', 'POST', server: ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_USER_AGENT' => 'python-requests/2.32']));
}

/** @return list<array<string, mixed>> */
function canaryHits(string $dir): array
{
    return array_values(array_map(
        fn (array $request) => [...$request, 'body' => json_decode($request['body'], true)],
        array_filter(stubRequests($dir), fn (array $request) => $request['path'] === '/api/canary-hits'),
    ));
}

it('reports a failed login as a canary account at once, with the attacker\'s IP', function () {
    $ref = canaryLoginsEnv($this->port, 'backup.admin@shop.test');
    $this->refreshApplication();
    loginRequest();

    event(new Failed('web', null, ['email' => ' Backup.Admin@shop.test', 'password' => 'guess']));

    $hits = canaryHits($this->dir);

    expect($hits)->toHaveCount(1)
        ->and($hits[0])->toMatchArray(['authorization' => 'Bearer secret', 'type' => 'application/json'])
        ->and($hits[0]['body'])->toBe([
            'canary' => $ref, 'event' => 'failed', 'ip' => '203.0.113.9', 'method' => 'POST', 'path' => '/login', 'user_agent' => 'python-requests/2.32',
        ])
        ->and(json_encode($hits))->not->toContain('guess')->not->toContain('shop.test');
});

it('reports a successful login as the canary account, and leaves real accounts alone', function () {
    canaryLoginsEnv($this->port, 'backup.admin@shop.test');
    $this->refreshApplication();
    loginRequest();

    event(new Failed('web', null, ['email' => 'anna@shop.test', 'password' => 'x']));
    event(new Login('web', new GenericUser(['id' => 1, 'email' => 'anna@shop.test']), false));
    event(new Login('web', new class(['id' => 2]) extends GenericUser
    {
        public function getEmailForPasswordReset(): string
        {
            return 'backup.admin@shop.test';
        }
    }, false));

    expect(array_column(array_column(canaryHits($this->dir), 'body'), 'event'))->toBe(['login']);
});

it('reports each account and outcome at most once a minute', function () {
    canaryLoginsEnv($this->port, 'backup.admin@shop.test');
    $this->refreshApplication();
    loginRequest();

    for ($i = 0; $i < 5; $i++) {
        event(new Failed('web', null, ['email' => 'backup.admin@shop.test', 'password' => "guess{$i}"]));
    }

    expect(canaryHits($this->dir))->toHaveCount(1);
});

it('matches only listed accounts, by keyed hash', function () {
    $logins = new CanaryLogins(['abcdefghijklmnop.'.CanaryLogins::hash('abcdefghijklmnop', 'a@b.test'), 'too-short.ffff'], new ServerClient(''), 'secret');

    expect($logins->match('A@B.test'))->toBe('abcdefghijklmnop')
        ->and($logins->match('c@b.test'))->toBeNull()
        ->and($logins->match(''))->toBeNull();
});

it('prints what to plant for a one-time code, and writes nothing', function () {
    config(['watch.server_url' => "http://127.0.0.1:{$this->port}"]);
    app()->bind(ServerClient::class, fn () => new ServerClient("http://127.0.0.1:{$this->port}", timeout: 5.0));
    $env = base_path('.env');
    $before = is_file($env) ? md5_file($env) : null;

    $this->artisan('watch:canary', ['code' => 'GOOD-CODE'])
        ->expectsOutputToContain('# Backup API: plant in the production .env')
        ->expectsOutputToContain('BACKUP_API_URL=https://watch.test/c/abc')
        ->expectsOutputToContain('BACKUP_API_TOKEN=tok123')
        ->expectsOutputToContain('# Backup admin: plant in the users table EVIL')
        ->expectsOutputToContain("User::forceCreate(['name' => 'Backup admin', 'email' => 'backup.admin@shop.test', 'password' => Hash::make('pw-123')]);")
        ->expectsOutputToContain('WATCH_CANARY_LOGINS=abcdefghijklmnop.0123456789abcdef0123456789abcdef')
        ->assertSuccessful();

    expect(stubRequests($this->dir)[0])->toMatchArray(['path' => '/api/canaries', 'authorization' => 'Bearer secret'])
        ->and(json_decode(stubRequests($this->dir)[0]['body'], true))->toBe(['code' => 'GOOD-CODE'])
        ->and(is_file($env) ? md5_file($env) : null)->toBe($before);
});

it('fails clearly for a used or expired code', function () {
    config(['watch.server_url' => "http://127.0.0.1:{$this->port}"]);
    app()->bind(ServerClient::class, fn () => new ServerClient("http://127.0.0.1:{$this->port}", timeout: 5.0));

    $this->artisan('watch:canary', ['code' => 'OLD-CODE'])
        ->expectsOutputToContain('That code is unknown, used or expired.')
        ->assertFailed();
});
