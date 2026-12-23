<?php

namespace App\Services\Connectors;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * HTTP client for Google (OAuth token, YouTube API). A connection that cannot be made (cURL 28 timeout on some
 * shared hosts whose IPv6 route to Google is broken) is tried again over IPv4, up to three times in all.
 */
class GoogleHttp
{
    public static function client(): PendingRequest
    {
        return Http::retry(3, 1500, function (?Throwable $exception, PendingRequest $request): bool {
            if (! $exception instanceof ConnectionException) {
                return false;
            }
            $request->withOptions(['force_ip_resolve' => 'v4']);

            return true;
        }, throw: false);
    }
}
