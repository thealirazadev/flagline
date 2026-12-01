<?php

namespace App\Models;

use App\Support\KeyGenerator;
use Database\Factories\EnvironmentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Environment extends Model
{
    /** @use HasFactory<EnvironmentFactory> */
    use HasFactory;

    protected $fillable = [
        'name',
        'sdk_key',
        'signing_secret',
    ];

    protected $hidden = [
        'sdk_key',
        'previous_sdk_key',
        'signing_secret',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'signing_secret' => 'encrypted',
            'previous_sdk_key_expires_at' => 'datetime',
        ];
    }

    /**
     * The environment a presented SDK key belongs to: its current key, or the key it
     * had before its last rotation while that key's grace window is open.
     *
     * @return array{0: self, 1: bool}|null the environment and whether the previous key matched
     */
    public static function forSdkKey(string $key): ?array
    {
        if (! str_starts_with($key, KeyGenerator::SDK_KEY_PREFIX)) {
            return null;
        }

        $current = self::where('sdk_key', $key)->first();
        if ($current !== null && hash_equals($current->sdk_key, $key)) {
            return [$current, false];
        }

        $previous = self::where('previous_sdk_key', $key)
            ->where('previous_sdk_key_expires_at', '>', now())
            ->first();

        return $previous !== null && hash_equals((string) $previous->previous_sdk_key, $key)
            ? [$previous, true]
            : null;
    }

    /**
     * Issue a new SDK key. The current one keeps working for $graceMinutes so SDKs can
     * be redeployed without a gap; 0 revokes it at once. Only one previous key is
     * kept, so a key still inside an earlier grace window stops working now.
     *
     * @return string the new key; the caller shows it once, it is never logged
     */
    public function rotateSdkKey(int $graceMinutes): string
    {
        $newKey = KeyGenerator::sdkKey();

        $this->forceFill([
            'previous_sdk_key' => $graceMinutes > 0 ? $this->sdk_key : null,
            'previous_sdk_key_expires_at' => $graceMinutes > 0 ? now()->addMinutes($graceMinutes) : null,
            'sdk_key' => $newKey,
        ])->save();

        return $newKey;
    }

    public function previousSdkKeyIsActive(): bool
    {
        return $this->previous_sdk_key !== null
            && $this->previous_sdk_key_expires_at !== null
            && $this->previous_sdk_key_expires_at->isFuture();
    }

    /**
     * @return HasMany<FlagEnvironment, $this>
     */
    public function flagEnvironments(): HasMany
    {
        return $this->hasMany(FlagEnvironment::class);
    }

    public function getRouteKeyName(): string
    {
        return 'name';
    }

    /**
     * Leading identifier safe to put in logs; the full key never is.
     */
    public function sdkKeyPrefix(): string
    {
        return substr($this->sdk_key, 0, strlen(KeyGenerator::SDK_KEY_PREFIX) + 2).'...';
    }
}
