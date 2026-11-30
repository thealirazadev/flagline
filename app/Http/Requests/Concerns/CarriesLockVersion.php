<?php

namespace App\Http\Requests\Concerns;

/**
 * The lock_version an edit form was rendered with (App\Models\Concerns\HasLockVersion).
 * Optional: the dashboard always sends it, and a request without it saves unchecked.
 */
trait CarriesLockVersion
{
    /**
     * @return array<string, mixed>
     */
    protected function lockVersionRules(): array
    {
        return ['lock_version' => ['nullable', 'integer', 'min:0']];
    }

    public function lockVersion(): ?int
    {
        return $this->filled('lock_version') ? $this->integer('lock_version') : null;
    }
}
