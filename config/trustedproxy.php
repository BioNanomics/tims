<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Trusted Proxies
    |--------------------------------------------------------------------------
    |
    | The proxies (load balancers, reverse proxies) whose X-Forwarded-* headers
    | the app believes: a comma-separated list of IPs or CIDR ranges, or "*" to
    | trust whatever connects. Empty means no proxy is trusted, so a client
    | can't spoof its host, scheme or IP. Read by Laravel's TrustProxies
    | middleware.
    |
    */

    'proxies' => env('TRUSTED_PROXIES'),

];
