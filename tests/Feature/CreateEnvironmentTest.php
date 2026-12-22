<?php

use App\Models\AuditLog;
use App\Models\Environment;
use App\Models\FlagEnvironment;
use App\Models\Ruleset;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
});

it('creates an environment and prints its credentials once', function () {
    $this->artisan('app:create-environment', ['name' => 'qa'])
        ->expectsOutputToContain('Environment qa created.')
        ->expectsOutputToContain('SDK key:        fl_sdk_')
        ->expectsOutputToContain('Signing secret: fl_sig_')
        ->assertExitCode(0);

    $qa = Environment::where('name', 'qa')->firstOrFail();

    expect($qa->sdk_key)->toStartWith('fl_sdk_')
        ->and(Ruleset::where('environment_id', $qa->id)->count())->toBe(0);

    $document = json_decode($this->get('/api/v1/ruleset', ['Authorization' => 'Bearer '.$qa->sdk_key])->getContent(), true);

    expect($document)->toMatchArray(['environment' => 'qa', 'version' => 0, 'flags' => []]);
});

it('starts every existing flag off in the new environment and publishes it', function () {
    $this->actingAs(User::factory()->create());
    $this->post('/flags', ['key' => 'checkout-redesign', 'name' => 'Checkout', 'type' => 'boolean']);
    $this->post('/flags', ['key' => 'pricing-copy', 'name' => 'Pricing', 'type' => 'string', 'variants' => ['short', 'long']]);

    $this->artisan('app:create-environment', ['name' => 'qa'])
        ->expectsOutputToContain('2 existing flag(s) start off in qa.')
        ->assertExitCode(0);

    $qa = Environment::where('name', 'qa')->firstOrFail();
    $states = FlagEnvironment::with(['flag', 'offVariant', 'fallthroughVariant'])
        ->where('environment_id', $qa->id)
        ->get()
        ->keyBy(fn (FlagEnvironment $state) => $state->flag->key);

    expect($states->keys()->sort()->values()->all())->toBe(['checkout-redesign', 'pricing-copy'])
        ->and($states['checkout-redesign']->enabled)->toBeFalse()
        ->and($states['checkout-redesign']->killed)->toBeFalse()
        ->and($states['checkout-redesign']->offVariant->value)->toBe('false')
        ->and($states['checkout-redesign']->fallthroughVariant->value)->toBe('true')
        ->and($states['pricing-copy']->offVariant->value)->toBe('short');

    $this->get('/flags/checkout-redesign/edit?env=qa')->assertOk();

    $document = json_decode($this->get('/api/v1/ruleset', ['Authorization' => 'Bearer '.$qa->sdk_key])->getContent(), true);

    expect($document['version'])->toBe(1)
        ->and(array_keys($document['flags']))->toBe(['checkout-redesign', 'pricing-copy'])
        ->and($document['flags']['checkout-redesign']['enabled'])->toBeFalse();
});

it('records the creation in the audit trail as a command line change, without credentials', function () {
    $this->artisan('app:create-environment', ['name' => 'qa'])->assertExitCode(0);

    $qa = Environment::where('name', 'qa')->firstOrFail();
    $entry = AuditLog::sole();

    expect($entry->action)->toBe('environment.created')
        ->and($entry->user_id)->toBeNull()
        ->and($entry->actor)->toBe('cli')
        ->and($entry->environment_id)->toBe($qa->id)
        ->and($entry->flag_id)->toBeNull()
        ->and($entry->ruleset_version)->toBe(0)
        ->and($entry->before)->toBeNull()
        ->and($entry->after)->toMatchArray(['name' => 'qa', 'flags_started_off' => 0])
        ->and(json_encode([$entry->before, $entry->after]))
        ->not->toContain($qa->sdk_key)
        ->not->toContain($qa->signing_secret);
});

it('stamps the creation with the version that started existing flags off', function () {
    $this->actingAs(User::factory()->create());
    $this->post('/flags', ['key' => 'checkout-redesign', 'name' => 'Checkout', 'type' => 'boolean']);
    auth()->logout();

    $this->artisan('app:create-environment', ['name' => 'qa'])->assertExitCode(0);

    $entry = AuditLog::where('action', 'environment.created')->sole();

    expect($entry->ruleset_version)->toBe(1)
        ->and($entry->actor)->toBe('cli')
        ->and($entry->user_id)->toBeNull()
        ->and($entry->after['flags_started_off'])->toBe(1);
});

it('rejects an invalid or taken environment name', function (string $name) {
    $this->artisan('app:create-environment', ['name' => $name])->assertExitCode(1);

    expect(Environment::count())->toBe(2)
        ->and(AuditLog::count())->toBe(0);
})->with([
    'taken' => 'production',
    'uppercase' => 'QA',
    'leading dash' => '-qa',
    'too long' => str_repeat('q', 51),
    'trailing newline' => "qa\n",
]);
