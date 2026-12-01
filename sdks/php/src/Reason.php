<?php

declare(strict_types=1);

namespace Flagline;

/** Why an evaluation produced its value. The list is exhaustive and shared with every SDK. */
final class Reason
{
    public const NOT_READY = 'not_ready';

    public const FLAG_NOT_FOUND = 'flag_not_found';

    public const KILLED = 'killed';

    public const OFF = 'off';

    public const RULE_MATCH = 'rule_match';

    public const FALLTHROUGH = 'fallthrough';

    public const NO_USER_KEY = 'no_user_key';

    public const WRONG_TYPE = 'wrong_type';

    private function __construct() {}
}
