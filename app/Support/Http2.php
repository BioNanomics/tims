<?php

namespace App\Support;

class Http2
{
    /**
     * Whether requests can ask for HTTP/2. Guzzle refuses to send them when libcurl is built
     * without it.
     */
    public static function supported(): bool
    {
        return extension_loaded('curl') && (curl_version()['features'] & CURL_VERSION_HTTP2) !== 0;
    }
}
