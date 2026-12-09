<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Ruleset retention
    |--------------------------------------------------------------------------
    |
    | How many published ruleset versions to keep per environment. Only the
    | latest is ever served; older rows are kept for debugging and pruned on a
    | schedule.
    |
    */

    'ruleset_keep' => (int) env('FLAGLINE_RULESET_KEEP', 50),

    /*
    |--------------------------------------------------------------------------
    | Ruleset document schema version
    |--------------------------------------------------------------------------
    |
    | Describes the shape of the published document. SDKs hard-code the schema
    | versions they understand and discard anything else.
    |
    */

    'schema_version' => 1,

    /*
    |--------------------------------------------------------------------------
    | SDK polling limit
    |--------------------------------------------------------------------------
    |
    | Requests per minute per SDK key and client address on GET /api/v1/ruleset.
    | SDK instances that reach the server from the same address (a NAT gateway,
    | or a reverse proxy missing from TRUSTED_PROXIES) share one budget.
    |
    */

    'sdk_rate_limit' => (int) env('FLAGLINE_SDK_RATE_LIMIT', 120),

    /*
    |--------------------------------------------------------------------------
    | Unknown SDK key limit
    |--------------------------------------------------------------------------
    |
    | Distinct unrecognized SDK keys one client address may present per minute.
    | Past it, further unrecognized keys from that address get 429 instead of
    | 401 until the minute ends; requests with a valid key are never counted or
    | refused. A repeated stale key counts once. 0 turns the check off. Behind a
    | reverse proxy, set TRUSTED_PROXIES (config/trustedproxy.php) or every
    | client shares the proxy's address and budget.
    |
    */

    'sdk_key_guess_limit' => (int) env('FLAGLINE_SDK_KEY_GUESS_LIMIT', 20),

];
