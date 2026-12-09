<?php

use App\Models\AuditLog;
use App\Models\Environment;
use App\Models\Flag;
use App\Models\Rule;
use App\Models\Ruleset;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
    $this->operator = User::factory()->create();
    $this->actingAs($this->operator);
});

it('records one row for a flag creation with the actor and an after snapshot', function () {
    $this->post('/flags', ['key' => 'checkout-redesign', 'name' => 'Checkout', 'type' => 'boolean']);

    expect(AuditLog::count())->toBe(1);

    $entry = AuditLog::latest('id')->firstOrFail();

    expect($entry->action)->toBe('flag.created')
        ->and($entry->user_id)->toBe($this->operator->id)
        ->and($entry->before)->toBeNull()
        ->and($entry->after['key'])->toBe('checkout-redesign')
        ->and($entry->after['variants'])->toBe(['true', 'false'])
        ->and($entry->environment_id)->toBeNull();
});

it('records a before and after snapshot for a flag update', function () {
    $this->post('/flags', ['key' => 'checkout-redesign', 'name' => 'Old', 'type' => 'boolean']);
    $this->put('/flags/checkout-redesign', ['name' => 'New']);

    expect(AuditLog::count())->toBe(2);

    $entry = AuditLog::latest('id')->firstOrFail();

    expect($entry->action)->toBe('flag.updated')
        ->and($entry->before['name'])->toBe('Old')
        ->and($entry->after['name'])->toBe('New');
});

it('records the environment on a per environment state change', function () {
    $this->post('/flags', ['key' => 'checkout-redesign', 'name' => 'Checkout', 'type' => 'boolean']);
    $flag = Flag::where('key', 'checkout-redesign')->firstOrFail();

    $this->put('/flags/checkout-redesign/environments/staging', [
        'enabled' => '1',
        'off_variant_id' => $flag->variants->firstWhere('value', 'false')->id,
        'serve' => 'variant',
        'serve_variant_id' => $flag->variants->firstWhere('value', 'true')->id,
    ]);

    $entry = AuditLog::latest('id')->firstOrFail();

    expect(AuditLog::count())->toBe(2)
        ->and($entry->action)->toBe('environment.state_changed')
        ->and($entry->environment->name)->toBe('staging')
        ->and($entry->before['enabled'])->toBeFalse()
        ->and($entry->after['enabled'])->toBeTrue();
});

it('records an archive with a null after snapshot', function () {
    $this->post('/flags', ['key' => 'checkout-redesign', 'name' => 'Checkout', 'type' => 'boolean']);
    $this->followingRedirects()->post('/flags/checkout-redesign/archive');

    $entry = AuditLog::latest('id')->firstOrFail();

    expect(AuditLog::count())->toBe(2)
        ->and($entry->action)->toBe('flag.archived')
        ->and($entry->before['key'])->toBe('checkout-redesign')
        ->and($entry->after)->toBeNull();
});

it('writes no audit row when the mutation is rejected', function () {
    $payload = ['key' => 'checkout-redesign', 'name' => 'Checkout', 'type' => 'boolean'];

    $this->post('/flags', $payload);
    $this->post('/flags', $payload);

    expect(AuditLog::count())->toBe(1);
});

it('shows an empty state before anything is recorded', function () {
    $this->get('/audit')->assertOk()->assertSee('No changes recorded yet');
});

it('filters the trail by flag, environment, and action', function () {
    $this->post('/flags', ['key' => 'one-flag', 'name' => 'One', 'type' => 'boolean']);
    $this->post('/flags', ['key' => 'two-flag', 'name' => 'Two', 'type' => 'boolean']);

    $one = Flag::where('key', 'one-flag')->firstOrFail();
    $this->put('/flags/two-flag/environments/staging', [
        'off_variant_id' => Flag::where('key', 'two-flag')->firstOrFail()->variants->first()->id,
        'serve' => 'variant',
        'serve_variant_id' => Flag::where('key', 'two-flag')->firstOrFail()->variants->first()->id,
    ]);

    expect($this->get('/audit')->viewData('entries')->count())->toBe(3);

    expect($this->get('/audit?flag_id='.$one->id)->viewData('entries')->pluck('flag_id')->unique()->all())
        ->toBe([$one->id]);

    expect($this->get('/audit?action=flag.created')->viewData('entries')->pluck('action')->unique()->all())
        ->toBe(['flag.created']);

    $staging = Environment::where('name', 'staging')->firstOrFail();
    expect($this->get('/audit?environment_id='.$staging->id)->viewData('entries')->pluck('action')->all())
        ->toBe(['environment.state_changed']);
});

it('combines filters and reports a filtered empty state', function () {
    $this->post('/flags', ['key' => 'one-flag', 'name' => 'One', 'type' => 'boolean']);
    $one = Flag::where('key', 'one-flag')->firstOrFail();

    $this->get('/audit?flag_id='.$one->id.'&action=flag.archived')
        ->assertOk()
        ->assertSee('No audit entries match');
});

it('paginates the trail', function () {
    foreach (range(1, 30) as $index) {
        $this->post('/flags', ['key' => "flag-{$index}", 'name' => "Flag {$index}", 'type' => 'boolean']);
    }

    $response = $this->get('/audit');

    expect($response->viewData('entries')->count())->toBe(25)
        ->and($response->viewData('entries')->total())->toBe(30);

    expect($this->get('/audit?page=2')->viewData('entries')->count())->toBe(5);
});

it('stamps every per-environment change with the ruleset version it published', function () {
    $this->post('/flags', ['key' => 'checkout-redesign', 'name' => 'Checkout', 'type' => 'boolean']);
    $flag = Flag::where('key', 'checkout-redesign')->firstOrFail();
    $production = Environment::where('name', 'production')->firstOrFail();
    $staging = Environment::where('name', 'staging')->firstOrFail();
    [$true, $false] = [$flag->variants->firstWhere('value', 'true'), $flag->variants->firstWhere('value', 'false')];

    // Staging publishes too, so production's versions are not just a global counter.
    $this->put('/flags/checkout-redesign/environments/staging', [
        'enabled' => '1', 'off_variant_id' => $false->id, 'serve' => 'variant', 'serve_variant_id' => $true->id,
    ]);

    $rule = fn (string $plan) => [
        'description' => $plan,
        'clauses' => [['attribute' => 'plan', 'operator' => 'eq', 'values' => $plan]],
        'serve' => 'variant',
        'serve_variant_id' => $true->id,
    ];

    $steps = [
        'environment.state_changed' => fn () => $this->put('/flags/checkout-redesign/environments/production', [
            'enabled' => '1', 'off_variant_id' => $false->id, 'serve' => 'variant', 'serve_variant_id' => $true->id,
        ]),
        'rule.created' => function () use ($rule) {
            $this->post('/flags/checkout-redesign/environments/production/rules', $rule('pro'));
            $this->post('/flags/checkout-redesign/environments/production/rules', $rule('team'));
        },
        'rule.updated' => fn () => $this->put('/rules/'.Rule::where('description', 'pro')->value('id'), $rule('enterprise')),
        'rule.moved' => fn () => $this->post('/rules/'.Rule::where('description', 'team')->value('id').'/move', ['direction' => 'up']),
        'rule.deleted' => fn () => $this->delete('/rules/'.Rule::where('description', 'team')->value('id')),
        'flag.killed' => fn () => $this->post('/flags/checkout-redesign/environments/production/kill'),
        'flag.restored' => fn () => $this->post('/flags/checkout-redesign/environments/production/restore'),
    ];

    foreach ($steps as $step => $run) {
        $run();

        $entry = AuditLog::latest('id')->firstOrFail();
        $served = Ruleset::latestFor($production)->firstOrFail()->version;

        expect($entry->environment_id)->toBe($production->id, $step)
            ->and($entry->ruleset_version)->toBe($served, $step);
    }

    expect(AuditLog::where('environment_id', $staging->id)->sole()->ruleset_version)
        ->toBe(Ruleset::latestFor($staging)->firstOrFail()->version)
        ->and(AuditLog::whereNotNull('environment_id')->whereNull('ruleset_version')->exists())->toBeFalse();
});

it('leaves the version empty on flag-level changes, which publish to every environment', function () {
    $this->post('/flags', ['key' => 'checkout-redesign', 'name' => 'Checkout', 'type' => 'boolean']);
    $this->put('/flags/checkout-redesign', ['name' => 'Renamed']);
    $this->post('/flags/checkout-redesign/archive');

    expect(AuditLog::pluck('ruleset_version')->unique()->all())->toBe([null])
        ->and(AuditLog::pluck('environment_id')->unique()->all())->toBe([null]);
});

it('shows CLI as the actor of command line changes', function () {
    $this->artisan('app:rotate-sdk-key', ['environment' => 'production'])->assertExitCode(0);
    $this->post('/flags', ['key' => 'checkout-redesign', 'name' => 'Checkout', 'type' => 'boolean']);

    $this->get('/audit')->assertOk()
        ->assertSeeInOrder([$this->operator->email, 'flag.created', 'CLI', 'environment.sdk_key_rotated']);

    $this->get('/audit?action=environment.sdk_key_rotated')->assertOk()
        ->assertSee('<td class="small">CLI</td>', false)
        ->assertDontSee('<td class="mono">flag.created</td>', false);
});

it('refuses an operator audit row when nobody is signed in', function () {
    auth()->logout();

    expect(fn () => AuditLog::record('flag.created', null, ['key' => 'x']))
        ->toThrow(LogicException::class, 'signed in');
});

it('refuses an environment-scoped audit row without its ruleset version', function () {
    $production = Environment::where('name', 'production')->firstOrFail();

    expect(fn () => AuditLog::record('environment.state_changed', [], [], null, $production))
        ->toThrow(LogicException::class, 'ruleset version');
});
