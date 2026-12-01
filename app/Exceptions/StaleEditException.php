<?php

namespace App\Exceptions;

use Illuminate\Http\RedirectResponse;
use RuntimeException;

/**
 * A save was made from a form rendered before another save to the same row. It is
 * thrown inside the publish transaction, so nothing of the stale save is kept: no
 * config change, no audit row, no ruleset version.
 */
class StaleEditException extends RuntimeException
{
    public function __construct(string $what)
    {
        parent::__construct("Someone else saved a change to this {$what} after you opened the page, so "
            .'your edit was not saved. The page now shows the latest values; make your change again if it still applies.');
    }

    /**
     * Back to the page the form came from, without the stale input, so the operator
     * sees the values that are live now rather than their own outdated copy.
     */
    public function render(): RedirectResponse
    {
        return back()->with('error', $this->getMessage());
    }
}
