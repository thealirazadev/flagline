<?php

use App\Models\Environment;
use App\Models\Flag;
use App\Models\Rule;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Flagline\EvaluationDetail;
use Flagline\Evaluator;
use Flagline\Fetcher;
use Flagline\Http\Response;
use Flagline\Http\Transport;

/*
 * The server and the SDKs only meet in the published document. These tests configure flags
 * through the dashboard, read the document the way an SDK does (GET /api/v1/ruleset, then
 * the PHP SDK's signature check, decode and evaluation), and check that every context gets
 * what the operator configured. The TypeScript SDK evaluates identically by the shared
 * vectors in sdks/test-vectors.
 */

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
    $this->actingAs(User::factory()->create());
    $this->production = Environment::where('name', 'production')->firstOrFail();

    $this->post('/flags', [
        'key' => 'pricing-page-copy',
        'name' => 'Pricing copy',
        'type' => 'string',
        'variants' => ['control', 'value-first', 'social-proof'],
    ])->assertRedirect();

    $this->flag = Flag::where('key', 'pricing-page-copy')->firstOrFail();
    $this->variant = fn (string $value): int => $this->flag->variants->firstWhere('value', $value)->id;
});

/** The PHP SDK's view of the environment's served document, after verifying it. */
function sdkDocument(Environment $environment): array
{
    $response = test()->get('/api/v1/ruleset', ['Authorization' => 'Bearer '.$environment->sdk_key])->assertOk();

    $errors = [];
    $fetcher = new Fetcher('http://flagline.test', $environment->sdk_key, $environment->signing_secret, 1.0, new class implements Transport
    {
        public function get(string $url, array $headers, float $timeoutSeconds): Response
        {
            throw new LogicException('the test hands the response to the fetcher itself');
        }
    }, function (string $reason, string $detail) use (&$errors): void {
        $errors[] = "{$reason}: {$detail}";
    });

    $accepted = $fetcher->accept(
        $response->getContent(),
        $response->headers->get('X-Flagline-Signature'),
        $response->headers->get('ETag'),
    );

    expect($errors)->toBe([])->and($accepted)->toBeTrue();

    return $fetcher->document();
}

function sdkEvaluate(Environment $environment, string $flagKey, array $context, string|bool $default): EvaluationDetail
{
    return Evaluator::evaluate(sdkDocument($environment), $flagKey, $context, $default);
}

it('serves the configured rollout to each user as the SDK buckets them', function () {
    $this->put('/flags/pricing-page-copy/environments/production', [
        'enabled' => '1',
        'off_variant_id' => ($this->variant)('control'),
        'serve' => 'rollout',
        'weights' => [
            ($this->variant)('control') => 3400,
            ($this->variant)('value-first') => 3300,
            ($this->variant)('social-proof') => 3300,
        ],
    ])->assertSessionHasNoErrors();

    // Buckets from sdks/test-vectors/bucketing.json: 2404, 3420, 6563 and 9830.
    $served = collect(['user-7', 'alice', 'user-2', 'user-43'])
        ->mapWithKeys(fn (string $user) => [$user => sdkEvaluate($this->production, 'pricing-page-copy', ['key' => $user], 'unset')->value])
        ->all();

    expect($served)->toBe([
        'user-7' => 'control',
        'alice' => 'value-first',
        'user-2' => 'value-first',
        'user-43' => 'social-proof',
    ]);
});

it('evaluates rules in the order the operator left them after a move', function () {
    $this->put('/flags/pricing-page-copy/environments/production', [
        'enabled' => '1',
        'off_variant_id' => ($this->variant)('control'),
        'serve' => 'variant',
        'serve_variant_id' => ($this->variant)('control'),
    ])->assertSessionHasNoErrors();

    $url = '/flags/pricing-page-copy/environments/production/rules';
    $this->post($url, [
        'description' => 'Beta app versions',
        'clauses' => [['attribute' => 'app_version', 'operator' => 'semver_gte', 'values' => '2.0.0-beta.1']],
        'serve' => 'variant',
        'serve_variant_id' => ($this->variant)('value-first'),
    ])->assertSessionHasNoErrors();
    $this->post($url, [
        'description' => 'Pro plans',
        'clauses' => [['attribute' => 'plan', 'operator' => 'in', 'values' => "pro\nenterprise"]],
        'serve' => 'variant',
        'serve_variant_id' => ($this->variant)('social-proof'),
    ])->assertSessionHasNoErrors();

    $context = ['key' => 'user-42', 'attributes' => ['plan' => 'pro', 'app_version' => '2.1.0']];
    $first = sdkEvaluate($this->production, 'pricing-page-copy', $context, 'unset');

    $pro = Rule::where('description', 'Pro plans')->firstOrFail();
    $this->post("/rules/{$pro->id}/move", ['direction' => 'up'])->assertSessionHas('status', 'Rule moved.');
    $moved = sdkEvaluate($this->production, 'pricing-page-copy', $context, 'unset');

    expect([$first->value, $first->reason, $first->ruleIndex])->toBe(['value-first', 'rule_match', 0])
        ->and([$moved->value, $moved->reason, $moved->ruleIndex])->toBe(['social-proof', 'rule_match', 0])
        ->and(sdkEvaluate($this->production, 'pricing-page-copy', ['key' => 'user-42', 'attributes' => ['app_version' => '1.9.9']], 'unset')->value)
        ->toBe('control');
});

it('turns a boolean flag off for every SDK the moment it is killed', function () {
    $this->post('/flags', ['key' => 'checkout-redesign', 'name' => 'Checkout', 'type' => 'boolean'])->assertRedirect();
    $true = Flag::where('key', 'checkout-redesign')->firstOrFail()->variants->firstWhere('value', 'true');
    $false = Flag::where('key', 'checkout-redesign')->firstOrFail()->variants->firstWhere('value', 'false');

    $this->put('/flags/checkout-redesign/environments/production', [
        'enabled' => '1',
        'off_variant_id' => $false->id,
        'serve' => 'variant',
        'serve_variant_id' => $true->id,
    ])->assertSessionHasNoErrors();

    $on = sdkEvaluate($this->production, 'checkout-redesign', ['key' => 'user-42'], false);
    $this->post('/flags/checkout-redesign/environments/production/kill')->assertSessionHasNoErrors();
    $killed = sdkEvaluate($this->production, 'checkout-redesign', ['key' => 'user-42'], true);
    $staging = sdkEvaluate(Environment::where('name', 'staging')->firstOrFail(), 'checkout-redesign', ['key' => 'user-42'], true);

    expect([$on->value, $on->reason])->toBe([true, 'fallthrough'])
        ->and([$killed->value, $killed->reason])->toBe([false, 'killed'])
        ->and([$staging->value, $staging->reason])->toBe([false, 'off']);
});

it('drops an archived flag from what the SDK can evaluate', function () {
    $this->post('/flags/pricing-page-copy/archive')->assertRedirect();

    $detail = sdkEvaluate($this->production, 'pricing-page-copy', ['key' => 'user-42'], 'fallback');

    expect([$detail->value, $detail->reason])->toBe(['fallback', 'flag_not_found']);
});
