<?php

use App\Models\Environment;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Log;

/*
 * The per-key throttle gives every new key a fresh budget, so it never slows down
 * someone trying keys. Each client address also gets a budget of distinct
 * unrecognized keys per minute, which never applies to a request with a valid key.
 */

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
    $this->production = Environment::where('name', 'production')->firstOrFail();
    $this->auth = ['Authorization' => 'Bearer '.$this->production->sdk_key];
    config(['flagline.sdk_key_guess_limit' => 3]);
});

function unknownKey(int $i): array
{
    return ['Authorization' => 'Bearer fl_sdk_guess'.$i];
}

function fromAddress(string $ip): array
{
    return ['REMOTE_ADDR' => $ip];
}

it('answers 429 to unrecognized keys once an address has tried too many', function () {
    foreach (range(1, 3) as $i) {
        $this->get('/api/v1/ruleset', unknownKey($i))->assertStatus(401);
    }

    $response = $this->get('/api/v1/ruleset', unknownKey(4))
        ->assertStatus(429)
        ->assertJsonPath('error.code', 'rate_limited');

    expect((int) $response->headers->get('Retry-After'))->toBeGreaterThan(0)->toBeLessThanOrEqual(60);

    // A key that was already refused is refused the same way while the block lasts.
    $this->get('/api/v1/ruleset', unknownKey(1))->assertStatus(429);
});

it('keeps serving valid keys from an address that is over the limit', function () {
    foreach (range(1, 50) as $i) {
        $this->get('/api/v1/ruleset', unknownKey($i));
    }
    $this->get('/api/v1/ruleset', unknownKey(51))->assertStatus(429);

    // Behind a proxy that is not trusted, the attacker and every SDK share this address:
    // the flood must not cut SDKs off from the ruleset, and so from the kill switch.
    foreach (range(1, 5) as $i) {
        $this->get('/api/v1/ruleset', $this->auth)->assertOk();
    }
});

it('never spends the budget on valid keys', function () {
    foreach (range(1, 10) as $i) {
        $this->get('/api/v1/ruleset', $this->auth)->assertOk();
    }

    $this->get('/api/v1/ruleset', unknownKey(1))->assertStatus(401);
    $this->get('/api/v1/ruleset', unknownKey(2))->assertStatus(401);
    $this->get('/api/v1/ruleset', unknownKey(3))->assertStatus(401);
    $this->get('/api/v1/ruleset', unknownKey(4))->assertStatus(429);
});

it('counts a repeated stale key once, so it keeps getting a clear 401', function () {
    foreach (range(1, 10) as $i) {
        $this->get('/api/v1/ruleset', ['Authorization' => 'Bearer fl_sdk_rotated_away'])->assertStatus(401);
    }

    $this->get('/api/v1/ruleset', unknownKey(1))->assertStatus(401);
});

it('counts missing and malformed keys like unknown ones', function () {
    $this->get('/api/v1/ruleset')->assertStatus(401);
    $this->get('/api/v1/ruleset', ['Authorization' => 'Bearer not-a-flagline-key'])->assertStatus(401);
    $this->get('/api/v1/ruleset', ['Authorization' => 'Bearer also-wrong'])->assertStatus(401);

    $this->get('/api/v1/ruleset')->assertStatus(429);
});

it('keeps budgets separate per address', function () {
    foreach (range(1, 3) as $i) {
        $this->withServerVariables(fromAddress('203.0.113.9'))->get('/api/v1/ruleset', unknownKey($i));
    }

    $this->withServerVariables(fromAddress('203.0.113.9'))->get('/api/v1/ruleset', unknownKey(4))->assertStatus(429);
    $this->withServerVariables(fromAddress('198.51.100.7'))->get('/api/v1/ruleset', unknownKey(4))->assertStatus(401);
});

it('lifts the block when the minute is over', function () {
    foreach (range(1, 3) as $i) {
        $this->get('/api/v1/ruleset', unknownKey($i));
    }
    $this->get('/api/v1/ruleset', unknownKey(4))->assertStatus(429);

    $this->travel(61)->seconds();

    $this->get('/api/v1/ruleset', unknownKey(5))->assertStatus(401);
});

it('logs reaching the limit once, not every refused request', function () {
    Log::spy();

    foreach (range(1, 8) as $i) {
        $this->get('/api/v1/ruleset', unknownKey($i));
    }

    Log::shouldHaveReceived('warning')->with('sdk.unknown_key_limit_reached', Mockery::any())->once();
});

it('can be turned off', function () {
    config(['flagline.sdk_key_guess_limit' => 0]);

    foreach (range(1, 10) as $i) {
        $this->get('/api/v1/ruleset', unknownKey($i))->assertStatus(401);
    }
});

it('reads the client address through a trusted proxy', function () {
    $viaProxy = fn (string $client) => array_merge(fromAddress('10.0.0.5'), ['HTTP_X_FORWARDED_FOR' => $client]);

    // Not trusted: every client behind the proxy shares the proxy's budget.
    foreach (range(1, 3) as $i) {
        $this->withServerVariables($viaProxy('203.0.113.'.$i))->get('/api/v1/ruleset', unknownKey($i));
    }
    $this->withServerVariables($viaProxy('198.51.100.7'))->get('/api/v1/ruleset', unknownKey(4))->assertStatus(429);

    // Trusted: each client has its own.
    config(['trustedproxy.proxies' => '10.0.0.0/8']);

    $this->withServerVariables($viaProxy('198.51.100.7'))->get('/api/v1/ruleset', unknownKey(4))->assertStatus(401);
});
