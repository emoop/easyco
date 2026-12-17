<?php

namespace Tests\Feature\Couriers;

use App\Couriers\TrackingLinks;
use EasyCo\Shipping\Carrier\CarrierRegistration;
use EasyCo\Shipping\Contracts\TrackingLink;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * COUR-3a.1 (courier-integration-design.md §15.7): TrackingLinks turns an order's stored courier and its number into the courier's public page. the
 * three couriers' public pages are confirmed (by the owner, 2026-11-30), so no real courier answers null; the mechanism tests override the container
 * binding of ONE courier (BOX NOW) with a fake page, and so do not depend on the real patterns.
 */
class TrackingLinksTest extends TestCase
{
    private function fakePage(?string $url): void
    {
        $this->app->bind(CarrierRegistration::trackingKey('boxnow'), static fn (): TrackingLink => new class($url) implements TrackingLink
        {
            public function __construct(private readonly ?string $url) {}

            public function trackingUrl(string $number): ?string
            {
                return $this->url === null ? null : str_replace('{n}', rawurlencode($number), $this->url);
            }
        });
    }

    /** @return array<string, array{string, string}> */
    public static function confirmedPages(): array
    {
        return [
            'Speedy' => ['speedy', 'https://www.speedy.bg/public/index.php/bg/track-shipment?shipmentNumber='],
            'Econt' => ['econt', 'https://www.econt.com/services/track-shipment/'],
            'BOX NOW' => ['boxnow', 'https://boxnow.bg/?track='],
        ];
    }

    #[DataProvider('confirmedPages')]
    public function test_each_courier_gives_its_exact_confirmed_address_for_a_number(string $code, string $prefix): void
    {
        $this->assertSame($prefix.'ABC-123', app(TrackingLinks::class)->url($code, 'ABC-123'));
    }

    #[DataProvider('confirmedPages')]
    public function test_a_number_with_a_space_a_slash_or_an_ampersand_is_percent_encoded(string $code, string $prefix): void
    {
        $this->assertSame($prefix.'AB%20C%2F12%263', app(TrackingLinks::class)->url($code, 'AB C/12&3'));
    }

    public function test_the_courier_is_also_found_by_its_display_name(): void
    {
        $links = app(TrackingLinks::class);

        $this->assertSame('https://www.speedy.bg/public/index.php/bg/track-shipment?shipmentNumber=ABC-123', $links->url('Спиди', 'ABC-123'));
        $this->assertSame('https://www.econt.com/services/track-shipment/ABC-123', $links->url('Еконт', 'ABC-123'));
        $this->assertSame('https://boxnow.bg/?track=ABC-123', $links->url('BOX NOW', 'ABC-123'));
    }

    public function test_a_page_that_answers_null_gives_no_link(): void
    {
        $this->fakePage(null);

        $this->assertNull(app(TrackingLinks::class)->url('boxnow', 'ABC-123'));
    }

    public function test_the_courier_is_found_by_its_code_or_by_either_display_name_and_anything_else_has_no_link(): void
    {
        $this->fakePage('https://boxnow.bg/{n}');
        $links = app(TrackingLinks::class);

        foreach (['boxnow', 'BOX NOW', ' BOXNOW '] as $stored) {
            $this->assertSame('https://boxnow.bg/ABC-1234', $links->url($stored, 'ABC-1234'), $stored);
        }

        $this->assertNull($links->url('Some Local Courier', 'ABC-1234'), 'not an integrated courier');
        $this->assertNull($links->url(null, 'ABC-1234'));
        $this->assertNull($links->url('boxnow', null));
        $this->assertNull($links->url('boxnow', '   '));
    }

    public function test_the_number_is_percent_encoded_by_the_courier_and_only_an_https_address_is_trusted(): void
    {
        $this->fakePage('https://boxnow.bg/?n={n}');
        $this->assertSame('https://boxnow.bg/?n=A%20B%2F1', app(TrackingLinks::class)->url('boxnow', 'A B/1'));

        foreach (['http://boxnow.bg/{n}', 'javascript:alert(1)', '//boxnow.bg/{n}', 'https://boxnow.bg/{n} onmouseover=x', 'https://boxnow.bg/"x'] as $bad) {
            $this->fakePage($bad);
            $this->assertNull(app(TrackingLinks::class)->url('boxnow', 'ABC-1234'), $bad);
        }
    }

    /** VAL-2c: a tracking page is printed only on a host the courier itself declares (its hosts() and the front of that site). */
    public function test_a_page_on_a_host_the_courier_does_not_declare_gives_no_link(): void
    {
        foreach ([
            'https://track.example.test/{n}' => 'a foreign host',
            'https://boxnow.bg.evil.test/{n}' => 'a look-alike',
            'https://evil-boxnow.bg/{n}' => 'a look-alike prefix',
            'https://sub.boxnow.bg/{n}' => 'a subdomain nobody declared',
            'https://user@boxnow.bg/{n}' => 'a user in the address',
            'https://boxnow.bg:8443/{n}' => 'another port',
            'https://www.speedy.bg/{n}' => 'another courier\'s host',
        ] as $url => $why) {
            $this->fakePage($url);
            $this->assertNull(app(TrackingLinks::class)->url('boxnow', 'ABC-1234'), $why);
        }

        $this->fakePage('https://BoxNow.bg:443/x/{n}');
        $this->assertSame('https://BoxNow.bg:443/x/ABC-1234', app(TrackingLinks::class)->url('boxnow', 'ABC-1234'), 'the declared host, in any case, on the https port');
    }
}
