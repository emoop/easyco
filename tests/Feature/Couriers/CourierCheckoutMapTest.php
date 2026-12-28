<?php

namespace Tests\Feature\Couriers;

use App\Couriers\CheckoutMaps;
use App\Settings\Contracts\SiteSettingsRepository;
use App\Storefront\Appearance\StorefrontAppearance;
use App\Storefront\Support\SecurityHeaders;
use App\Support\BgPostcodes;
use EasyCo\Shipping\Carrier\CarrierRegistration;
use EasyCo\Shipping\Contracts\CheckoutMap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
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

    public function test_the_dialog_gives_the_script_the_courier_codes_from_the_directory(): void
    {
        $this->allOn();
        $html = $this->checkout()->getContent();

        $this->assertSame(1, preg_match('/data-couriers="([^"]*)"/', $html, $found), 'the map dialog carries the codes');
        $this->assertSame(\App\Couriers\CourierDirectory::mapShapes(), json_decode(html_entity_decode($found[1]), true), 'code -> the shape of that courier\'s map message (the script keys by shape, it holds no code)');
    }

    public function test_the_map_shapes_have_exactly_one_entry_per_integrated_courier_code(): void
    {
        $shapes = \App\Couriers\CourierDirectory::mapShapes();

        $this->assertEqualsCanonicalizing([\App\Couriers\CourierDirectory::BOXNOW, \App\Couriers\CourierDirectory::ECONT, \App\Couriers\CourierDirectory::SPEEDY], array_keys($shapes), 'one entry per integrated courier code');
        $this->assertSame(array_values(array_unique($shapes)), array_values($shapes), 'two couriers never share a shape');
        $this->assertSame([], array_diff($shapes, ['locker', 'office', 'point']), 'only the shapes the script knows');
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
        Cache::forget(StorefrontAppearance::CACHE_KEY);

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

    // --- VAL-2c: a map that answers badly is no map for that courier, never a failed checkout ---------------------------------------------

    private function mapOf(string $code, string|\Closure $origin, string|\Closure|null $url = null): void
    {
        $this->app->instance(CarrierRegistration::mapKey($code), new class($origin, $url) implements CheckoutMap
        {
            public function __construct(private readonly string|\Closure $origin, private readonly string|\Closure|null $url) {}

            public function origin(): string
            {
                return $this->origin instanceof \Closure ? ($this->origin)() : $this->origin;
            }

            public function url(array $context): string
            {
                $url = $this->url ?? $this->origin().'/map';

                return $url instanceof \Closure ? $url() : $url;
            }
        });
    }

    /** @return array<string, array{string|\Closure}> */
    public static function badOrigins(): array
    {
        return [
            'not https' => ['http://map.econt.example'],
            'a path' => ['https://map.econt.example/path'],
            'a space' => ['https://map econt.example'],
            'a quote that would end the header value' => ['https://map.econt.example" "https://evil.example'],
            'a semicolon that would add a directive' => ['https://map.econt.example; script-src *'],
            'a wildcard' => ['https://*.econt.example'],
            'a user' => ['https://user@map.econt.example'],
            'empty' => [''],
            'a javascript url' => ['javascript:alert(1)'],
            'an exception' => [fn () => throw new \RuntimeException('map down')],
        ];
    }

    #[DataProvider('badOrigins')]
    public function test_a_map_with_a_bad_origin_is_no_map_and_the_checkout_still_answers(string|\Closure $origin): void
    {
        $this->allOn();
        $this->mapOf('econt', $origin);
        Log::spy();

        $response = $this->checkout();
        $csp = (string) $response->headers->get('Content-Security-Policy-Report-Only');

        $this->assertStringContainsString("frame-src 'self' https://map.boxnow.gr https://services.speedy.bg;", $csp, 'the other couriers keep their maps');
        $this->assertStringNotContainsString('econt', $csp.$response->headers->get('Permissions-Policy'));
        $this->assertStringContainsString('data-sf-map-open', $response->getContent(), 'the page still has the button for the others');
        $this->assertNull(app(CheckoutMaps::class)->for('econt'));
        $this->assertArrayNotHasKey('econt', app(CheckoutMaps::class)->origins());
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'Courier checkout map refused.' && $context['carrier'] === 'econt' && in_array($context['reason'], ['origin_invalid', 'origin_threw'], true))->atLeast()->once();
    }

    public function test_every_map_bad_means_no_button_and_a_plain_checkout(): void
    {
        $this->allOn();

        foreach (['boxnow', 'econt', 'speedy'] as $code) {
            $this->mapOf($code, 'ftp://nope');
        }

        $response = $this->checkout();

        $this->assertStringNotContainsString('data-sf-map', $response->getContent());
        $this->assertSame(SecurityHeaders::PERMISSIONS_POLICY, $response->headers->get('Permissions-Policy'));
        $this->assertStringNotContainsString('frame-src', (string) $response->headers->get('Content-Security-Policy-Report-Only'));
        $this->getJson('/api/shipping/map?carrier=econt&kind=office')->assertNotFound();
    }

    /** @return array<string, array{string|\Closure}> */
    public static function badUrls(): array
    {
        return [
            'another host' => ['https://evil.example/map'],
            'a look-alike host' => ['https://officelocator.econt.com.evil.example/map'],
            'not https' => ['http://officelocator.econt.com/map'],
            'a javascript url' => ['javascript:alert(1)'],
            'a protocol-relative url' => ['//officelocator.econt.com/map'],
            'another port' => ['https://officelocator.econt.com:8443/map'],
            'a user' => ['https://officelocator.econt.com@evil.example/map'],
            'a space' => ['https://officelocator.econt.com/map x'],
            'an exception' => [fn () => throw new \RuntimeException('no url')],
        ];
    }

    #[DataProvider('badUrls')]
    public function test_a_map_url_off_its_own_origin_gives_no_map_for_that_courier(string|\Closure $url): void
    {
        $this->allOn();
        $this->mapOf('econt', 'https://officelocator.econt.com', $url);

        $this->getJson('/api/shipping/map?carrier=econt&kind=office')->assertNotFound();
        $this->getJson('/api/shipping/map?carrier=boxnow&kind=locker')->assertOk()->assertJsonPath('data.origin', 'https://map.boxnow.gr');
    }

    public function test_a_map_url_on_its_own_origin_is_given_with_that_origin(): void
    {
        $this->allOn();
        $this->mapOf('econt', 'https://officelocator.econt.com', 'https://OfficeLocator.econt.com:443/map?x=1');

        $this->getJson('/api/shipping/map?carrier=econt&kind=office')->assertOk()
            ->assertJsonPath('data.url', 'https://OfficeLocator.econt.com:443/map?x=1')
            ->assertJsonPath('data.origin', 'https://officelocator.econt.com');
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
