<?php

namespace App\Storefront\Home;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/** DES-CONT.1: a stored container that is left out of a page is logged at most once a day per zone and content (the cache remembers it), never on every page view. */
final class ContainerLog
{
    /** @param array<string, mixed> $context */
    public static function once(string $zone, mixed $container, string $message, array $context = []): void
    {
        $key = 'storefront:invalid-container:'.$zone.':'.sha1((string) json_encode($container, JSON_PARTIAL_OUTPUT_ON_ERROR));

        Cache::add($key, true, now()->addDay()) && Log::warning($message, $context);
    }
}
