<?php

namespace App\Models;

use Database\Factories\AuditLogFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use LogicException;

/**
 * Immutable trail. Rows are inserted and never updated or deleted.
 */
class AuditLog extends Model
{
    /** @use HasFactory<AuditLogFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    public const ACTIONS = [
        'flag.created',
        'flag.updated',
        'flag.archived',
        'flag.killed',
        'flag.restored',
        'rule.created',
        'rule.updated',
        'rule.deleted',
        'environment.state_changed',
    ];

    protected $fillable = [
        'user_id',
        'flag_id',
        'environment_id',
        'action',
        'before',
        'after',
        'ruleset_version',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'before' => 'array',
            'after' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * Write one trail row. Callers run this inside the same transaction as the
     * mutation it describes, so config never changes without an audit row.
     *
     * A change scoped to one environment must pass the ruleset version it is
     * publishing there (the publisher hands it to the mutation), so the trail can
     * be matched to what SDKs were served. Flag-level changes publish a version in
     * every environment and record none.
     *
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     *
     * @throws LogicException when an environment is given without its ruleset version
     */
    public static function record(
        string $action,
        ?array $before = null,
        ?array $after = null,
        ?Flag $flag = null,
        ?Environment $environment = null,
        ?int $rulesetVersion = null,
    ): self {
        if ($environment !== null && $rulesetVersion === null) {
            throw new LogicException("The {$action} audit row for {$environment->name} needs the ruleset version it published.");
        }

        $entry = self::create([
            'user_id' => Auth::id(),
            'flag_id' => $flag?->id,
            'environment_id' => $environment?->id,
            'action' => $action,
            'before' => $before,
            'after' => $after,
            'ruleset_version' => $rulesetVersion,
        ]);

        Log::info('audit.recorded', [
            'audit_log_id' => $entry->id,
            'action' => $action,
            'user_id' => $entry->user_id,
            'flag_id' => $entry->flag_id,
            'environment_id' => $entry->environment_id,
        ]);

        return $entry;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Flag, $this>
     */
    public function flag(): BelongsTo
    {
        return $this->belongsTo(Flag::class);
    }

    /**
     * @return BelongsTo<Environment, $this>
     */
    public function environment(): BelongsTo
    {
        return $this->belongsTo(Environment::class);
    }
}
