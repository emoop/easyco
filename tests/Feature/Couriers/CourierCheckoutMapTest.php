<?php

namespace Tests\Feature\Couriers;

use App\Settings\Contracts\SiteSettingsRepository;
use App\Storefront\Support\SecurityHeaders;
use App\Support\BgPostcodes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\EnablesBoxNow;
use Tests\TestCase;

/**
 * COUR-2b: the courier's own map in the checkout. What the page holds (a button, never a courier address or an iframe), the one-point lookup
 * the map's choice goes through, the map address asked on the button press, and the checkout-only headers. No courier is called.
 */
class CourierCheckoutMapTest extends TestCase
{
    use EnablesBoxNow;
    use RefreshDatabase;

    private const ORIGINS = ['https://map.boxnow.gr', 'https://officelocator.econt.com', 'https://services.speedy.bg'];

    private function allOn(): void
    {
        $this->enableBoxNow();
        $this->enableCourier('econt');
        $this->enableCourier('speedy');
    }

    private function set(string $key, string $value): void
    {
        app(SiteSettingsRepository::class)->set($key, $value);
    }

    private function settlement(string $name = 'Пловдив', string $postcode = '4000'): int
    {
        return (int) DB::table('shipping_settlements')->insertGetId([
            'country_code' => 'BG', 'name' => $name, 'name_key' => BgPostcodes::normalise($name), 'region_code' => 'PDV',
            'part' => '', 'postcodes' => json_encode([$postcode]), 'source' => 'postcodes', 'is_split' => false,
        ]);
    }

    /** @param array<string, mixed> $override */
    private function point(?int $settlementId, string $ref, array $override = []): int
    {
        return (int) DB::table('shipping_pickup_points')->insertGetId($override + [
            'carrier_code' => 'boxnow', 'external_ref' => $ref, 'kind' => 'locker', 'name' => 'Point '.$ref,
            'settlement_id' => $settlementId, 'settlement_name' => 'Пловдив', 'postcode' => '4000', 'address_line' => 'Street 1', 'is_active' => 1,
        ]);
    }

    private function checkout()
    {
        $this->app->forgetScopedInstances();

        return $this->get('/checkout')->assertOk();
    }

    // --- the page -------------------------------------------------------------------------------------------------

    public function test_the_page_has_the_button_and_nothing_of_a_courier(): void
    {
        $this->allOn();
        $html = $this->checkout()->getContent();

        $this->assertStringContainsString('data-sf-map-open', $html);
        $this->assertStringContainsString('<dialog class="sf-map-dialog" data-sf-map', $html);
        $this->assertStringNotContainsString('<iframe', $html);

        foreach (['map.boxnow.gr', 'officelocator.econt.com', 'services.speedy.bg'] as $host) {
            $this->assertStringNotContainsString($host, $html);
        }
    }

    public function test_no_button_when_every_courier_is_off_or_has_its_map_switched_off(): void
    {
        $this->assertStringNotContainsString('data-sf-map', $this->checkout()->getContent(), 'no courier is on');

        $this->allOn();

        foreach (['boxnow', 'econt', 'speedy'] as $code) {
            $this->set("couriers.{$code}.map_enabled", '0');
        }

        $response = $this->checkout();
        $this->assertStringNotContainsString('data-sf-map', $response->getContent());
        $this->assertSame(SecurityHeaders::PERMISSIONS_POLICY, $response->headers->get('Permissions-Policy'));
        $this->assertStringNotContainsString('frame-src', (string) $response->headers->get('Content-Security-Policy-Report-Only'));
    }

    public function test_the_checkout_alone_allows_the_enabled_maps_in_its_headers(): void
    {
        $this->allOn();
        $this->set('couriers.econt.map_enabled', '0');

        $headers = $this->checkout()->headers;
        $csp = (string) $headers->get('Content-Security-Policy-Report-Only');

        $this->assertStringContainsString("frame-src 'self' https://map.boxnow.gr https://services.speedy.bg;", $csp);
        $this->assertStringNotContainsString('officelocator', $csp);
        $this->assertStringContainsString('geolocation=(self "https://map.boxnow.gr" "https://services.speedy.bg")', (string) $headers->get('Permissions-Policy'));

        $this->app->forgetScopedInstances();
        $cart = $this->get('/cart')->assertOk()->headers;
        $this->assertSame(SecurityHeaders::PERMISSIONS_POLICY, $cart->get('Permissions-Policy'));
        $this->assertStringNotContainsString('frame-src', (string) $cart->get('Content-Security-Policy-Report-Only'));
    }

    public function test_the_maps_add_no_query_to_the_page(): void
    {
        $this->allOn();
        $this->app->forgetScopedInstances();
        Cache::forget(\App\Storefront\Appearance\StorefrontAppearance::CACHE_KEY);

        foreach (Route::getRoutes() as $route) {
            $route->flushController();
        }

        $sql = [];
        DB::listen(function ($query) use (&$sql): void {
            $sql[] = $query->sql;
        });

        $this->get('/checkout')->assertOk();

        // the same ceiling as StorefrontCheckoutPageTest::test_the_query_count_of_the_shell
        $this->assertLessThanOrEqual(9, count($sql), implode("\n", $sql));
    }

    // --- the one-point lookup ---------------------------------------------------------------------------------------

    private function lookup(string $carrier, string $ref, string $kind = 'locker')
    {
        $this->app->forgetScopedInstances();

        // a route keeps its controller (and so its settings memo) between the requests of one test; a real request does not
        foreach (Route::getRoutes() as $route) {
            $route->flushController();
        }

        return $this->getJson("/api/shipping/pickup-points/{$carrier}/".rawurlencode($ref).'?kind='.$kind);
    }

    public function test_a_known_active_point_comes_back_with_its_settlement(): void
    {
        $this->allOn();
        $settlement = $this->settlement();
        $id = $this->point($settlement, '8503');

        $this->lookup('boxnow', '8503')->assertOk()
            ->assertHeader('Cache-Control', 'max-age=300, public')
            ->assertJsonPath('data.point.id', $id)
            ->assertJsonPath('data.point.ref', '8503')
            ->assertJsonPath('data.settlement.id', (string) $settlement)
            ->assertJsonPath('data.settlement.name', 'Пловдив')
            ->assertJsonPath('data.settlement.postcode', '4000');
    }

    public function test_a_point_without_a_settlement_is_in_its_named_group(): void
    {
        $this->allOn();
        $this->point(null, 'LOOSE', ['settlement_name' => 'Няма Такова', 'postcode' => null]);

        $this->lookup('boxnow', 'LOOSE')->assertOk()
            ->assertJsonPath('data.settlement.id', 'n:'.BgPostcodes::normalise('Няма Такова'))
            ->assertJsonPath('data.settlement.name', 'Няма Такова');
    }

    public function test_what_is_not_offerable_is_refused(): void
    {
        $this->allOn();
        $settlement = $this->settlement();
        $this->point($settlement, 'OFF', ['is_active' => 0]);
        $this->point($settlement, 'LOCKER');
        $this->point($settlement, '4000@1', ['carrier_code' => 'econt', 'kind' => 'office', 'courier_type' => 'mps']);
        $this->point($settlement, 'MOBILE', ['carrier_code' => 'econt', 'kind' => 'office', 'courier_type' => 'mps']);

        $this->lookup('boxnow', 'NOPE')->assertNotFound();
        $this->lookup('boxnow', 'OFF')->assertNotFound();
        $this->lookup('boxnow', 'LOCKER', 'office')->assertNotFound();
        $this->lookup('speedy', 'LOCKER')->assertNotFound();
        $this->lookup('econt', '4000@1', 'office')->assertNotFound();
        $this->lookup('econt', 'MOBILE', 'office')->assertNotFound();
        $this->lookup('boxnow', 'LOCKER', 'address')->assertStatus(422);

        $this->set('couriers.boxnow.enabled', '0');
        $this->lookup('boxnow', 'LOCKER')->assertNotFound();
    }

    public function test_the_two_new_reads_are_throttled(): void
    {
        $this->allOn();
        config(['ratelimits.pickup-points' => 2]);

        $this->lookup('boxnow', 'NOPE')->assertNotFound();
        $this->getJson('/api/shipping/map?carrier=boxnow&kind=locker')->assertOk();
        $this->getJson('/api/shipping/map?carrier=boxnow&kind=locker')->assertStatus(429);
        $this->lookup('boxnow', 'NOPE')->assertStatus(429);
    }

    // --- the map address --------------------------------------------------------------------------------------------

    public function test_each_couriers_map_opens_at_the_chosen_place_and_kind(): void
    {
        $this->allOn();
        $this->set('couriers.boxnow.test.partner_id', '123');
        $settlement = $this->settlement();
        $this->point($settlement, 'B1');
        $this->point($settlement, 'E1', ['carrier_code' => 'econt', 'kind' => 'office']);
        $this->point($settlement, '9018', ['carrier_code' => 'speedy', 'courier_settlement_ref' => '56784']);

        $map = function (string $carrier, string $kind, bool $place = true) use ($settlement): array {
            $this->app->forgetScopedInstances();
            $data = $this->getJson("/api/shipping/map?carrier={$carrier}&kind={$kind}".($place ? "&settlement={$settlement}" : ''))->assertOk()->json('data');
            $this->assertStringStartsWith($data['origin'].'/', $data['url']);
            parse_str((string) parse_url($data['url'], PHP_URL_QUERY), $query);

            return [$data['origin'], $query];
        };

        [$origin, $query] = $map('boxnow', 'locker');
        $this->assertSame(self::ORIGINS[0], $origin);
        $this->assertSame(['countryCode' => 'bg', 'language' => 'bg', 'gps' => 'no', 'zip' => '4000', 'partnerId' => '123'], $query);
        $this->assertArrayNotHasKey('autoselect', $query, 'with autoselect=no the widget posts nothing');

        [$origin, $query] = $map('econt', 'office');
        $this->assertSame(self::ORIGINS[1], $origin);
        $this->assertSame('office', $query['officeType']);
        $this->assertSame('Пловдив', $query['city']);
        $this->assertNotSame('', $query['shopUrl']);

        [$origin, $query] = $map('speedy', 'locker');
        $this->assertSame(self::ORIGINS[2], $origin);
        $this->assertSame('APT', $query['officeType']);
        $this->assertSame('56784', $query['siteID']);

        [, $query] = $map('boxnow', 'locker', false);
        $this->assertSame('yes', $query['gps']);
        $this->assertArrayNotHasKey('zip', $query);
    }

    public function test_no_map_address_for_a_courier_that_shows_none(): void
    {
        $this->getJson('/api/shipping/map?carrier=boxnow&kind=locker')->assertNotFound();

        $this->allOn();
        $this->set('couriers.boxnow.map_enabled', '0');
        $this->app->forgetScopedInstances();

        $this->getJson('/api/shipping/map?carrier=boxnow&kind=locker')->assertNotFound();
        $this->getJson('/api/shipping/map?carrier=nobody&kind=locker')->assertNotFound();
        $this->getJson('/api/shipping/map?carrier=econt&kind=sea')->assertStatus(422);
    }
}
