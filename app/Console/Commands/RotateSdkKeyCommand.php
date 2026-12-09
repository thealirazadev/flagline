<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Environment;
use App\Models\Ruleset;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class RotateSdkKeyCommand extends Command
{
    /** One week: long enough for any rollout, short enough that a leaked key does not linger. */
    public const MAX_GRACE_MINUTES = 10080;

    protected $signature = 'app:rotate-sdk-key
        {environment : The environment name}
        {--grace=60 : Minutes the current key keeps working; 0 revokes it immediately}';

    protected $description = 'Issue a new SDK key for an environment and print it once';

    public function handle(): int
    {
        $grace = $this->option('grace');
        if (! is_string($grace) || ! ctype_digit($grace) || (int) $grace > self::MAX_GRACE_MINUTES) {
            $this->error('--grace must be a whole number of minutes from 0 to '.self::MAX_GRACE_MINUTES.'.');

            return self::FAILURE;
        }
        $grace = (int) $grace;

        $name = (string) $this->argument('environment');

        try {
            [$environment, $newKey, $droppedEarlierKey] = DB::transaction(function () use ($name, $grace) {
                $environment = Environment::where('name', $name)->lockForUpdate()->first();
                if ($environment === null) {
                    return [null, null, false];
                }

                $droppedEarlierKey = $environment->previousSdkKeyIsActive();
                $before = [
                    'sdk_key_prefix' => $environment->sdkKeyPrefix(),
                    'previous_key_expires_at' => $droppedEarlierKey ? $environment->previous_sdk_key_expires_at->toIso8601String() : null,
                ];

                $newKey = $environment->rotateSdkKey($grace);

                // Key prefixes only; neither key is ever written to the trail. Nothing is
                // published, so the row carries the version SDKs are being served (0 before
                // the first publish).
                AuditLog::record(
                    'environment.sdk_key_rotated',
                    $before,
                    [
                        'sdk_key_prefix' => $environment->sdkKeyPrefix(),
                        'previous_key_expires_at' => $environment->previous_sdk_key_expires_at?->toIso8601String(),
                        'grace_minutes' => $grace,
                    ],
                    environment: $environment,
                    rulesetVersion: (int) Ruleset::where('environment_id', $environment->id)->max('version'),
                    actor: AuditLog::ACTOR_CLI,
                );

                return [$environment, $newKey, $droppedEarlierKey];
            });
        } catch (Throwable $e) {
            $this->error('Could not rotate the SDK key. Check the logs for details.');
            report($e);

            return self::FAILURE;
        }

        if ($environment === null) {
            $this->error("There is no environment named {$name}.");

            return self::FAILURE;
        }

        Log::warning('environment.sdk_key_rotated', [
            'environment' => $environment->name,
            'new_key_prefix' => $environment->sdkKeyPrefix(),
            'grace_minutes' => $grace,
        ]);

        $this->info("New SDK key issued for {$environment->name}.");
        $this->line($grace > 0
            ? "The previous key keeps working until {$environment->previous_sdk_key_expires_at->toIso8601String()} ({$grace} minutes)."
            : 'The previous key stopped working immediately.');

        if ($droppedEarlierKey) {
            $this->warn('A key from an earlier rotation was still inside its grace window; it stopped working now.');
        }

        $this->newLine();
        $this->line('This is shown once. Deploy it to every SDK for this environment before the grace window ends.');
        $this->line("  SDK key: {$newKey}");

        return self::SUCCESS;
    }
}
