<?php

namespace App\Couriers;

use EasyCo\Shipping\Contracts\TokenStore;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

/**
 * A courier's access token between requests (courier-integration-design.md §15.8). The cache store is the DATABASE, so the token is
 * ENCRYPTED with the app key before it is cached and never sits in the `cache` table in clear text. The key the adapter hands over is
 * already a hash of the client id and the environment. A value that cannot be decrypted (a rotated app key) is a miss and is dropped.
 */
final class EncryptedTokenStore implements TokenStore
{
    private const PREFIX = 'courier.token.';

    public function get(string $key): ?string
    {
        $stored = Cache::get(self::PREFIX.$key);

        if (! is_string($stored) || $stored === '') {
            return null;
        }

        try {
            return Crypt::decryptString($stored);
        } catch (DecryptException) {
            $this->forget($key);

            return null;
        }
    }

    public function put(string $key, string $token, int $ttlSeconds): void
    {
        if ($ttlSeconds > 0) {
            Cache::put(self::PREFIX.$key, Crypt::encryptString($token), $ttlSeconds);
        }
    }

    public function forget(string $key): void
    {
        Cache::forget(self::PREFIX.$key);
    }
}
