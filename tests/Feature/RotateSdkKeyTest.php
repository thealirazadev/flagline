<?php

use App\Models\AuditLog;
use App\Models\Environment;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Log;

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
    $this->production = Environment::where('name', 'production')->firstOrFail();
    $this->oldKey = $this->production->sdk_key;
});

function rotationBearer(string $key): array
{
    return ['Authorization' => 'Bearer '.$key];
}

function rotatedKey(): string
{
    return Environment::where('name', 'production')->firstOrFail()->sdk_key;
}

it('issues a new key, prints it once, and keeps the old one working for the grace window', function () {
    $this->artisan('app:rotate-sdk-key', ['environment' => 'production'])
        ->expectsOutputToContain('New SDK key issued for production.')
        ->expectsOutputToContain('keeps working until')
        ->expectsOutputToContain('SDK key: fl_sdk_')
        ->assertExitCode(0);

    $newKey = rotatedKey();
    expect($newKey)->toStartWith('fl_sdk_')->not->toBe($this->oldKey);

    $this->get('/api/v1/ruleset', rotationBearer($newKey))->assertOk();
    $this->get('/api/v1/ruleset', rotationBearer($this->oldKey))->assertOk()
        ->assertJsonPath('environment', 'production');

    $this->travel(61)->minutes();

    $this->get('/api/v1/ruleset', rotationBearer($this->oldKey))->assertStatus(401);
    $this->get('/api/v1/ruleset', rotationBearer($newKey))->assertOk();
});

it('revokes the old key immediately with a zero grace window', function () {
    $this->artisan('app:rotate-sdk-key', ['environment' => 'production', '--grace' => '0'])
        ->expectsOutputToContain('The previous key stopped working immediately.')
        ->assertExitCode(0);

    $this->get('/api/v1/ruleset', rotationBearer($this->oldKey))->assertStatus(401);
    $this->get('/api/v1/ruleset', rotationBearer(rotatedKey()))->assertOk();
    expect($this->production->fresh()->previous_sdk_key)->toBeNull();
});

it('honours a custom grace window', function () {
    $this->artisan('app:rotate-sdk-key', ['environment' => 'production', '--grace' => '5'])->assertExitCode(0);

    $this->travel(4)->minutes();
    $this->get('/api/v1/ruleset', rotationBearer($this->oldKey))->assertOk();

    $this->travel(2)->minutes();
    $this->get('/api/v1/ruleset', rotationBearer($this->oldKey))->assertStatus(401);
});

it('keeps only one previous key, so a second rotation ends the first key at once', function () {
    $this->artisan('app:rotate-sdk-key', ['environment' => 'production'])->assertExitCode(0);
    $middleKey = rotatedKey();

    $this->artisan('app:rotate-sdk-key', ['environment' => 'production'])
        ->expectsOutputToContain('stopped working now')
        ->assertExitCode(0);

    $this->get('/api/v1/ruleset', rotationBearer($this->oldKey))->assertStatus(401);
    $this->get('/api/v1/ruleset', rotationBearer($middleKey))->assertOk();
    $this->get('/api/v1/ruleset', rotationBearer(rotatedKey()))->assertOk();
});

it('scopes the previous key to its own environment', function () {
    $staging = Environment::where('name', 'staging')->firstOrFail();

    $this->artisan('app:rotate-sdk-key', ['environment' => 'staging'])->assertExitCode(0);

    $this->get('/api/v1/ruleset', rotationBearer($staging->sdk_key))->assertOk()->assertJsonPath('environment', 'staging');
    $this->get('/api/v1/ruleset', rotationBearer($this->oldKey))->assertOk()->assertJsonPath('environment', 'production');
});

it('logs requests that still use the previous key, and never the key itself', function () {
    Log::spy();

    $this->artisan('app:rotate-sdk-key', ['environment' => 'production'])->assertExitCode(0);
    $this->get('/api/v1/ruleset', rotationBearer($this->oldKey))->assertOk();
    $this->get('/api/v1/ruleset', rotationBearer(rotatedKey()))->assertOk();

    Log::shouldHaveReceived('notice')->with('sdk.previous_key_used', Mockery::on(
        fn (array $context) => $context['environment'] === 'production' && ! in_array($this->oldKey, $context, true)
    ))->once();
    Log::shouldHaveReceived('warning')->with('environment.sdk_key_rotated', Mockery::on(
        fn (array $context) => ! str_contains(json_encode($context), rotatedKey())
    ))->once();
});

it('records the rotation in the audit trail as a command line change, without any key', function () {
    $this->artisan('app:rotate-sdk-key', ['environment' => 'production', '--grace' => '30'])->assertExitCode(0);

    $production = $this->production->fresh();
    $entry = AuditLog::sole();

    expect($entry->action)->toBe('environment.sdk_key_rotated')
        ->and($entry->user_id)->toBeNull()
        ->and($entry->actor)->toBe('cli')
        ->and($entry->environment_id)->toBe($production->id)
        ->and($entry->ruleset_version)->toBe(0)
        ->and($entry->before)->toBe(['sdk_key_prefix' => substr($this->oldKey, 0, 9).'...', 'previous_key_expires_at' => null])
        ->and($entry->after)->toBe([
            'sdk_key_prefix' => $production->sdkKeyPrefix(),
            'previous_key_expires_at' => $production->previous_sdk_key_expires_at->toIso8601String(),
            'grace_minutes' => 30,
        ])
        ->and(json_encode([$entry->before, $entry->after]))
        ->not->toContain($this->oldKey)
        ->not->toContain($production->sdk_key);
});

it('stamps the rotation with the ruleset version being served', function () {
    $this->actingAs(User::factory()->create());
    $this->post('/flags', ['key' => 'checkout-redesign', 'name' => 'Checkout', 'type' => 'boolean']);
    $this->post('/flags', ['key' => 'pricing-copy', 'name' => 'Pricing', 'type' => 'boolean']);
    auth()->logout();

    $this->artisan('app:rotate-sdk-key', ['environment' => 'production'])->assertExitCode(0);

    expect(AuditLog::where('action', 'environment.sdk_key_rotated')->sole()->ruleset_version)->toBe(2);
});

it('refuses an unknown environment and a bad grace value without changing anything', function (array $arguments, string $message) {
    $this->artisan('app:rotate-sdk-key', $arguments)
        ->expectsOutputToContain($message)
        ->assertExitCode(1);

    expect(rotatedKey())->toBe($this->oldKey)
        ->and(AuditLog::count())->toBe(0);
})->with([
    'unknown environment' => [['environment' => 'nope'], 'There is no environment named nope.'],
    'negative grace' => [['environment' => 'production', '--grace' => '-5'], '--grace must be'],
    'text grace' => [['environment' => 'production', '--grace' => 'soon'], '--grace must be'],
    'grace over a week' => [['environment' => 'production', '--grace' => '10081'], '--grace must be'],
]);

it('shows the grace window on the environments page without revealing the old key', function () {
    $this->artisan('app:rotate-sdk-key', ['environment' => 'production'])->assertExitCode(0);

    $this->actingAs(User::factory()->create())
        ->get('/environments')
        ->assertOk()
        ->assertSee('The previous key still works until')
        ->assertDontSee($this->oldKey);
});

it('keeps the previous key out of serialized output', function () {
    $this->artisan('app:rotate-sdk-key', ['environment' => 'production'])->assertExitCode(0);

    expect(Environment::where('name', 'production')->firstOrFail()->toArray())->not->toHaveKey('previous_sdk_key');
});
