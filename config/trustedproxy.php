<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Trusted proxies
    |--------------------------------------------------------------------------
    |
    | Read by Laravel's TrustProxies middleware. Behind a reverse proxy or load
    | balancer, list its addresses or CIDR ranges (comma separated) so that
    | $request->ip() is the client from X-Forwarded-For, not the proxy. The
    | unknown SDK key limit and the auth failure logs are per address, so
    | without this every client shares one budget and shows as the proxy.
    | '*' trusts whichever address connects: use it only when the app cannot
    | be reached except through the proxy, or clients can forge their address.
    | Unset (the default) trusts no proxy.
    |
    */

    'proxies' => env('TRUSTED_PROXIES') ?: null,

];
