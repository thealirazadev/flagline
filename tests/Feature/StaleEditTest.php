<?php

use App\Models\AuditLog;
use App\Models\Environment;
use App\Models\Flag;
use App\Models\FlagEnvironment;
use App\Models\Rule;
use App\Models\Ruleset;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\DB;

/*
 * Two operators open the same edit form; the second save must not silently undo the
 * first. Each form carries the lock_version it was rendered with, and a save made
 * from an outdated page is refused inside the publish transaction.
 */

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
    $this->actingAs(User::factory()->create());
    $this->post('/flags', ['key' => 'checkout-redesign', 'name' => 'Checkout', 'type' => 'boolean']);

    $this->flag = Flag::where('key', 'checkout-redesign')->firstOrFail();
    $this->true = $this->flag->variants->firstWhere('value', 'true');
    $this->false = $this->flag->variants->firstWhere('value', 'false');
    $this->production = Environment::where('name', 'production')->firstOrFail();
    $this->stateUrl = '/flags/checkout-redesign/environments/production';
    $this->editUrl = '/flags/checkout-redesign/edit?env=production';
});

function staleEditState(): FlagEnvironment
{
    return FlagEnvironment::query()
        ->where('environment_id', Environment::where('name', 'production')->firstOrFail()->id)
        ->firstOrFail();
}

function staleEditVersion(): int
{
    return (int) Ruleset::where('environment_id', Environment::where('name', 'production')->firstOrFail()->id)->max('version');
}

/**
 * @return array<string, mixed>
 */
function staleEditStatePayload(int $lockVersion, int $trueWeight): array
{
    $flag = Flag::where('key', 'checkout-redesign')->firstOrFail();
    [$true, $false] = [$flag->variants->firstWhere('value', 'true'), $flag->variants->firstWhere('value', 'false')];

    return [
        'form_id' => 'state',
        'lock_version' => $lockVersion,
        'enabled' => '1',
        'off_variant_id' => $false->id,
        'serve' => 'rollout',
        'weights' => [$true->id => $trueWeight, $false->id => 10000 - $trueWeight],
    ];
}

/**
 * @return array<string, mixed>
 */
function staleEditRulePayload(int $ruleId, int $lockVersion, string $plan): array
{
    $flag = Flag::where('key', 'checkout-redesign')->firstOrFail();

    return [
        'form_id' => 'rule-'.$ruleId,
        'lock_version' => $lockVersion,
        'description' => $plan,
        'clauses' => [['attribute' => 'plan', 'operator' => 'eq', 'values' => $plan]],
        'serve' => 'variant',
        'serve_variant_id' => $flag->variants->firstWhere('value', 'true')->id,
    ];
}

it('refuses a state save made from a page opened before another save', function () {
    $opened = staleEditState()->lock_version;

    // Operator A raises the rollout to 30%.
    $this->from($this->editUrl)->put($this->stateUrl, staleEditStatePayload($opened, 3000))
        ->assertSessionHas('status');
    $version = staleEditVersion();
    $audits = AuditLog::count();

    // Operator B, still looking at the page A started from, saves 10%.
    $this->from($this->editUrl)->put($this->stateUrl, staleEditStatePayload($opened, 1000))
        ->assertRedirect($this->editUrl)
        ->assertSessionHas('error', fn (string $message) => str_contains($message, 'Someone else saved a change'));

    $state = staleEditState();
    expect(array_column($state->fallthrough_rollout, 'weight'))->toBe([3000, 7000])
        ->and($state->lock_version)->toBe($opened + 1)
        ->and(staleEditVersion())->toBe($version)
        ->and(AuditLog::count())->toBe($audits);
});

it('accepts consecutive saves that each start from the latest page', function () {
    $this->put($this->stateUrl, staleEditStatePayload(staleEditState()->lock_version, 3000))->assertSessionHas('status');
    $this->put($this->stateUrl, staleEditStatePayload(staleEditState()->lock_version, 5000))->assertSessionHas('status');

    expect(array_column(staleEditState()->fallthrough_rollout, 'weight'))->toBe([5000, 5000])
        ->and(staleEditState()->lock_version)->toBe(2);
});

it('still bumps the version when a save carries no lock_version, so open forms notice it', function () {
    $opened = staleEditState()->lock_version;
    $payload = staleEditStatePayload($opened, 3000);
    unset($payload['lock_version']);

    $this->put($this->stateUrl, $payload)->assertSessionHas('status');

    expect(staleEditState()->lock_version)->toBe($opened + 1);

    $this->put($this->stateUrl, staleEditStatePayload($opened, 1000))->assertSessionHas('error');
    expect(array_column(staleEditState()->fallthrough_rollout, 'weight'))->toBe([3000, 7000]);
});

it('does not invalidate an open state form when the flag is killed', function () {
    $opened = staleEditState()->lock_version;

    $this->post('/flags/checkout-redesign/environments/production/kill')->assertSessionHas('status');
    $this->put($this->stateUrl, staleEditStatePayload($opened, 3000))->assertSessionHas('status');

    expect(staleEditState()->killed)->toBeTrue()
        ->and(array_column(staleEditState()->fallthrough_rollout, 'weight'))->toBe([3000, 7000]);
});

it('rejects a lock_version that is not a non-negative integer', function (mixed $value) {
    $this->put($this->stateUrl, ['lock_version' => $value] + staleEditStatePayload(0, 3000))
        ->assertSessionHasErrors('lock_version');
})->with([['abc'], [-1], [1.5]]);

it('refuses a rule save made from a page opened before another save', function () {
    $this->post('/flags/checkout-redesign/environments/production/rules', [
        'form_id' => 'new',
        'clauses' => [['attribute' => 'plan', 'operator' => 'eq', 'values' => 'pro']],
        'serve' => 'variant',
        'serve_variant_id' => $this->true->id,
    ]);
    $rule = Rule::sole();
    $opened = $rule->lock_version;

    $this->from($this->editUrl)->put("/rules/{$rule->id}", staleEditRulePayload($rule->id, $opened, 'enterprise'))
        ->assertSessionHas('status', 'Rule saved.');
    $this->from($this->editUrl)->put("/rules/{$rule->id}", staleEditRulePayload($rule->id, $opened, 'team'))
        ->assertRedirect($this->editUrl)
        ->assertSessionHas('error', fn (string $message) => str_contains($message, 'this rule'));

    $rule->refresh()->load('clauses');
    expect($rule->description)->toBe('enterprise')
        ->and($rule->clauses->sole()->values)->toBe(['enterprise'])
        ->and($rule->lock_version)->toBe($opened + 1);
});

it('refuses a flag details save made from a page opened before another save', function () {
    $opened = $this->flag->lock_version;

    $this->put('/flags/checkout-redesign', ['lock_version' => $opened, 'name' => 'Checkout v2'])->assertSessionHas('status');
    $this->put('/flags/checkout-redesign', ['lock_version' => $opened, 'name' => 'Checkout old tab'])
        ->assertSessionHas('error', fn (string $message) => str_contains($message, 'this flag'));

    expect($this->flag->fresh()->name)->toBe('Checkout v2');
});

it('keeps a checked save whose publish had to retry after a lost version race', function () {
    $opened = staleEditState()->lock_version;
    $lost = false;

    Ruleset::creating(function (Ruleset $ruleset) use (&$lost) {
        if ($lost) {
            return;
        }
        $lost = true;

        DB::table('rulesets')->insert([
            'environment_id' => $ruleset->environment_id,
            'version' => $ruleset->version,
            'schema_version' => 1,
            'body' => '{}',
            'etag' => '"rival"',
            'signature' => 'sha256=rival',
            'created_at' => now(),
        ]);
    });

    // The rolled back first attempt must not leave its version claim behind.
    $this->put($this->stateUrl, staleEditStatePayload($opened, 3000))->assertSessionHas('status');

    expect($lost)->toBeTrue()
        ->and(staleEditState()->lock_version)->toBe($opened + 1)
        ->and(array_column(staleEditState()->fallthrough_rollout, 'weight'))->toBe([3000, 7000]);
});

it('renders each edit form with the version it was rendered from', function () {
    $this->post('/flags/checkout-redesign/environments/production/rules', [
        'form_id' => 'new',
        'clauses' => [['attribute' => 'plan', 'operator' => 'eq', 'values' => 'pro']],
        'serve' => 'variant',
        'serve_variant_id' => $this->true->id,
    ]);
    $this->put($this->stateUrl, staleEditStatePayload(0, 3000));
    $this->put($this->stateUrl, staleEditStatePayload(1, 4000));

    $html = $this->get($this->editUrl)->assertOk()->getContent();

    // State form at 2, then the rule form and the details form at 0.
    preg_match_all('/name="lock_version"\s+value="(\d+)"/', $html, $matches);
    expect($matches[1])->toBe(['2', '0', '0']);
});

it('keeps the original version through a validation round trip', function () {
    $opened = staleEditState()->lock_version;

    // Someone else saves while this operator's invalid submit bounces back.
    $this->from($this->editUrl)
        ->put($this->stateUrl, ['weights' => [$this->true->id => 1, $this->false->id => 1]] + staleEditStatePayload($opened, 3000))
        ->assertSessionHasErrors('weights');
    $this->put($this->stateUrl, staleEditStatePayload($opened, 5000))->assertSessionHas('status');

    $html = $this->withSession(['_old_input' => ['form_id' => 'state', 'lock_version' => (string) $opened]])
        ->get($this->editUrl)->getContent();
    preg_match('/name="lock_version"\s+value="(\d+)"/', $html, $match);

    // The re-rendered form still carries the version the operator started from, so
    // resubmitting their edit is refused instead of overwriting the 50% save.
    expect($match[1])->toBe((string) $opened);
});
