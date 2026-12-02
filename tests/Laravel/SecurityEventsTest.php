<?php

use Codeva\Watch\Core;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;
use Symfony\Component\HttpFoundation\Response;

require_once __DIR__.'/../stubs/fortify/TwoFactorAuthenticationFailed.php';

beforeEach(function () {
    config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
    $this->core = app(Core::class);
    $this->core->dontSample();
});

/** @return list<array<string, mixed>> the security records that went out */
function securityRecords(object $t): array
{
    $t->core->finishExecution();
    $inner = (new ReflectionProperty($t->core->ingest, 'inner'))->getValue($t->core->ingest);

    return array_values(array_filter(json_decode(json_encode($inner->records), true), fn (array $r) => $r['t'] === 'security'));
}

function routed(Request $request, string $uri, ?string $name = null): Request
{
    $route = (new Route(['POST'], $uri, fn () => null))->bind($request);

    if ($name !== null) {
        $route->name($name);
    }

    $request->setRouteResolver(fn () => $route);

    return $request;
}

it('records a failed login with hashes in place of the IP and the login name', function () {
    $request = routed(Request::create('/login', 'POST', server: ['REMOTE_ADDR' => '203.0.113.9']), 'login');
    app()->instance('request', $request);

    event(new Failed('web', null, ['email' => 'Anna@Example.com', 'password' => 'hunter2']));
    event(new Failed('web', null, ['email' => 'anna@example.com', 'password' => 'hunter3']));

    $records = securityRecords($this);
    $wire = json_encode($records);

    expect($records)->toHaveCount(2)
        ->and($records[0])->toMatchArray(['event' => 'login_failed', 'guard' => 'web', 'route' => '/login', 'method' => 'POST', 'sample_rate' => 1])
        ->and($records[0]['ip_bucket'])->toMatch('/^[0-9a-f]{16}$/')
        ->and($records[0]['account_bucket'])->toMatch('/^[0-9a-f]{16}$/')
        ->and($records[1]['account_bucket'])->toBe($records[0]['account_bucket'])
        ->and($records[0])->not->toHaveKeys(['user', 'trace_id', 'execution_id', 'ip', 'url'])
        ->and($wire)->not->toContain('203.0.113.9')->not->toContain('example.com')->not->toContain('hunter');
});

it('records lockouts, completed resets and failed two-factor codes for the same account', function () {
    $request = Request::create('/login', 'POST', ['email' => 'anna@example.com', 'password' => 'x']);
    app()->instance('request', $request);
    $user = new class(['id' => 7]) extends GenericUser
    {
        public function getEmailForPasswordReset(): string
        {
            return 'Anna@example.com';
        }
    };

    event(new Lockout($request));
    event(new PasswordReset($user));
    event(new TwoFactorAuthenticationFailed($user));

    $records = securityRecords($this);

    expect(array_column($records, 'event'))->toBe(['lockout', 'password_reset', 'two_factor_failed'])
        ->and(array_unique(array_column($records, 'account_bucket')))->toHaveCount(1)
        ->and($records[0]['account_bucket'])->toMatch('/^[0-9a-f]{16}$/');
});

it('names a probe by its pattern and never sends the URL', function () {
    $request = Request::create('/products?id=1%20UNION%20SELECT%20secret_column%20FROM%20users', 'GET');

    $this->core->securityRequest($request, new Response('', 404));

    $records = securityRecords($this);

    expect(array_column($records, 'event'))->toBe(['probe', 'not_found'])
        ->and($records[0])->toMatchArray(['pattern' => 'sql_injection', 'route' => '', 'status' => 404])
        ->and(json_encode($records))->not->toContain('secret_column')->not->toContain('products');
});

it('counts refusals, and 404s only when no route matched', function () {
    $this->core->securityRequest(Request::create('/missing'), new Response('', 404));
    $this->core->securityRequest(routed(Request::create('/orders/9', 'POST'), 'orders/{order}'), new Response('', 404));
    $this->core->securityRequest(routed(Request::create('/orders/9', 'POST'), 'orders/{order}'), new Response('', 419));
    $this->core->securityRequest(routed(Request::create('/orders/9', 'POST'), 'orders/{order}'), new Response('', 403));
    $this->core->securityRequest(routed(Request::create('/login', 'POST'), 'login'), new Response('', 429));
    $this->core->securityRequest(routed(Request::create('/orders', 'POST'), 'orders'), new Response('', 200));

    $records = securityRecords($this);

    expect(array_map(fn (array $r) => "{$r['event']} {$r['route']}", $records))->toBe([
        'not_found ', 'csrf_mismatch /orders/{order}', 'forbidden /orders/{order}', 'throttled /login',
    ]);
});

it('counts every request for a reset link, sent or not', function () {
    $request = routed(Request::create('/forgot-password', 'POST', ['email' => 'nobody@example.com']), 'forgot-password', 'password.email');

    $this->core->securityRequest($request, new Response('', 302));

    $records = securityRecords($this);

    expect($records)->toHaveCount(1)
        ->and($records[0])->toMatchArray(['event' => 'reset_link_requested', 'route' => '/forgot-password'])
        ->and($records[0]['account_bucket'])->toMatch('/^[0-9a-f]{16}$/');
});

it('sends at most twenty security records for one execution', function () {
    foreach (range(1, 30) as $attempt) {
        event(new Failed('web', null, ['email' => "user{$attempt}@example.com", 'password' => 'x']));
    }

    expect(securityRecords($this))->toHaveCount(20);
});

it('records nothing when security events are turned off', function () {
    $this->core->config['security'] = false;

    event(new Failed('web', null, ['email' => 'anna@example.com', 'password' => 'x']));
    $this->core->securityRequest(Request::create('/?q=../../etc/passwd'), new Response('', 404));

    expect(securityRecords($this))->toBe([]);
});
