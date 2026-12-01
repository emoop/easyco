<?php

namespace App\Couriers;

use EasyCo\Shipping\Contracts\CourierCache;
use Illuminate\Support\Facades\Cache;

/** The small cache for NON-secret courier reads (BOX NOW's warehouse list, 1 h). Never used for a token: that is EncryptedTokenStore. */
final class LaravelCourierCache implements CourierCache
{
    private const PREFIX = 'courier.cache.';

    public function get(string $key): ?string
    {
        $value = Cache::get(self::PREFIX.$key);

        return is_string($value) ? $value : null;
    }

    public function put(string $key, string $value, int $ttlSeconds): void
    {
        if ($ttlSeconds > 0) {
            Cache::put(self::PREFIX.$key, $value, $ttlSeconds);
        }
    }
}
