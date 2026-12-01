<?php

namespace App\Models\Concerns;

use App\Exceptions\StaleEditException;

/**
 * Optimistic concurrency for rows edited through a full dashboard form. The form
 * carries the lock_version it was rendered with; the save claims the next version
 * with a compare-and-swap UPDATE, so of two saves made from the same page state
 * exactly one wins, on SQLite and on PostgreSQL alike.
 *
 * @property int $lock_version
 */
trait HasLockVersion
{
    /**
     * Bump lock_version, refusing the save when the row has moved past the version
     * the form was rendered with. Call it inside the publish transaction: a refusal
     * throws, which rolls the whole publish back.
     *
     * A null $expected (a request without the form field) skips the check but still
     * bumps the version, so every form already open on this row sees the change.
     *
     * @throws StaleEditException
     */
    public function claimLockVersion(?int $expected, string $what): void
    {
        $query = static::query()->whereKey($this->getKey());

        if ($expected !== null) {
            $query->where('lock_version', $expected);
        }

        if ($query->increment('lock_version') === 0 && $expected !== null) {
            throw new StaleEditException($what);
        }

        $this->forceFill(['lock_version' => (int) static::query()->whereKey($this->getKey())->value('lock_version')])
            ->syncOriginalAttribute('lock_version');
    }
}
