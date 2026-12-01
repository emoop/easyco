<?php

namespace Tests\Feature\Couriers;

use App\Couriers\EncryptedTokenStore;
use App\Couriers\LaravelCourierCache;
use EasyCo\Shipping\Contracts\CourierCache;
use EasyCo\Shipping\Contracts\TokenStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** courier-integration-design.md §15.8: the token sits in the (database) cache ENCRYPTED, never in clear text. */
class EncryptedTokenStoreTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_ports_are_bound_to_the_app_implementations(): void
    {
        $this->assertInstanceOf(EncryptedTokenStore::class, app(TokenStore::class));
        $this->assertInstanceOf(LaravelCourierCache::class, app(CourierCache::class));
    }

    public function test_a_token_round_trips_but_the_cached_value_is_not_the_token(): void
    {
        $store = new EncryptedTokenStore;
        $store->put('abc', 'fake-token-for-tests-only', 3540);

        $this->assertSame('fake-token-for-tests-only', $store->get('abc'));

        $raw = Cache::get('courier.token.abc');
        $this->assertIsString($raw);
        $this->assertStringNotContainsString('fake-token-for-tests-only', $raw);
        $this->assertStringNotContainsString('fake-token-for-tests-only', (string) json_encode(DB::table('cache')->pluck('value')->all()), 'not in the cache table either');
    }

    public function test_forget_a_missing_key_and_an_undecryptable_value_are_misses(): void
    {
        $store = new EncryptedTokenStore;
        $store->put('abc', 'fake-token-for-tests-only', 3540);
        $store->forget('abc');
        $this->assertNull($store->get('abc'));
        $this->assertNull($store->get('never-set'));

        Cache::put('courier.token.bad', 'not-an-encrypted-payload', 60);
        $this->assertNull($store->get('bad'));
        $this->assertNull(Cache::get('courier.token.bad'), 'a value that cannot be decrypted is dropped');
    }

    public function test_a_zero_ttl_stores_nothing_and_the_plain_cache_round_trips(): void
    {
        $store = new EncryptedTokenStore;
        $store->put('zero', 'fake-token-for-tests-only', 0);
        $this->assertNull($store->get('zero'));

        $cache = new LaravelCourierCache;
        $cache->put('k', '{"a":1}', 60);
        $this->assertSame('{"a":1}', $cache->get('k'));
        $this->assertNull($cache->get('missing'));
    }
}
