<?php

namespace Tests\Feature\Shipments;

use App\Settings\Contracts\SiteSettingsRepository;
use App\Shipments\ShipmentResult;
use App\Shipments\ShipmentService;
use DateTimeImmutable;
use EasyCo\Order\Enums\OrderStatus;
use EasyCo\Shipments\Contracts\ShipmentRepository;
use EasyCo\Shipments\CreatedParcel;
use EasyCo\Shipments\Enums\DestinationKind;
use EasyCo\Shipments\Shipment;
use EasyCo\Shipments\ShipmentParcelSpec;
use EasyCo\Shipments\ShipmentSpec;
use EasyCo\Shipping\Carrier\CarrierRegistration;
use EasyCo\Shipping\Carrier\LabelDocument;
use EasyCo\Shipping\Carrier\ShipmentError;
use EasyCo\Shipping\Carrier\ShipmentOutcome;
use EasyCo\Shipping\Exceptions\InvalidCarrierDataException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsRefundableOrders;
use Tests\Concerns\EnablesBoxNow;
use Tests\Feature\Mail\ActsAsMailStaff;
use Tests\TestCase;

/** MOD-7a (module_api 1.3): a label as a LINK. The core checks the host, upgrades http for an allowed host only, and never stores or logs the link. */
class LabelLinkTest extends TestCase
{
    use ActsAsMailStaff;
    use BuildsRefundableOrders;
    use EnablesBoxNow;
    use RefreshDatabase;

    private FakeVoucherGateway $gateway;

    private string $shipmentId;

    private string $orderId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->enableBoxNow();
        $this->gateway = new FakeVoucherGateway;
        $this->app->instance(CarrierRegistration::vouchersKey('boxnow'), $this->gateway);
        app(SiteSettingsRepository::class)->set('couriers.boxnow.waybills', 'one_click');

        $this->orderId = $this->refundableOrder([['quantity' => 1, 'unit' => 2550]], status: OrderStatus::CONFIRMED, settle: false)['orderId'];
        DB::table('orders')->where('id', $this->orderId)->update(['carrier_code' => 'boxnow']);

        $spec = new ShipmentSpec(
            destinationKind: DestinationKind::LOCKER, currency: 'EUR', parcels: [new ShipmentParcelSpec(1000, 2)], destinationRef: '5365', originRef: '2',
            serviceCode: 'locker', requestSnapshot: ['courier' => 'boxnow', 'order_number_prefix' => '', 'order_number' => $this->orderId.'-1'],
        );
        $shipment = Shipment::request($this->orderId, 1, 'boxnow', $spec, 7, new DateTimeImmutable);
        $repo = app(ShipmentRepository::class);
        $repo->save($shipment);
        $shipment->markCreated('REQ-1', '1234567890', [new CreatedParcel(1, '1234567890', '1234567890')], new DateTimeImmutable);
        $repo->save($shipment);
        $this->shipmentId = (string) $shipment->id();
    }

    private function answerLink(string $url): void
    {
        $this->gateway->answerLabel(ShipmentOutcome::ok(200, null, [], LabelDocument::link($url)));
    }

    public function test_a_label_is_bytes_or_a_link_never_both_nor_neither(): void
    {
        $this->assertFalse((new LabelDocument('%PDF-1.4'))->isLink());
        $this->assertTrue(LabelDocument::link('https://example.test/x')->isLink());

        foreach ([fn () => new LabelDocument, fn () => new LabelDocument('%PDF', 'https://example.test/x'), fn () => LabelDocument::link('ftp://example.test/x'), fn () => LabelDocument::link('javascript:alert(1)')] as $make) {
            try {
                $make();
                $this->fail('an invalid label was accepted');
            } catch (InvalidCarrierDataException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_link_is_never_shown_in_a_dump(): void
    {
        $dump = print_r(LabelDocument::link('https://api-stage.boxnow.bg/secret-token'), true);

        $this->assertStringNotContainsString('secret-token', $dump);
    }

    public function test_a_link_on_an_allowed_host_passes_and_the_browser_is_sent_to_it(): void
    {
        $this->actAsPanelAdministrator();
        $this->answerLink('https://'.self::FAKE_API_HOST.'/labels/1?k=abc');

        $result = app(ShipmentService::class)->label($this->shipmentId);

        $this->assertSame(ShipmentResult::LABEL, $result->kind);
        $this->assertSame('https://'.self::FAKE_API_HOST.'/labels/1?k=abc', $result->label->url);

        $this->answerLink('https://'.self::FAKE_API_HOST.'/labels/1?k=abc');
        $response = $this->get(route('filament.admin.orders.voucher-label', ['order' => $this->orderId]));

        $response->assertStatus(302);
        $this->assertSame('https://'.self::FAKE_API_HOST.'/labels/1?k=abc', $response->headers->get('Location'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_an_http_link_is_upgraded_to_https_for_an_allowed_host_only(): void
    {
        $this->answerLink('http://'.strtoupper(self::FAKE_API_HOST).'/labels/1?k=abc');

        $this->assertSame('https://'.self::FAKE_API_HOST.'/labels/1?k=abc', app(ShipmentService::class)->label($this->shipmentId)->label->url);

        $this->answerLink('http://evil.example/labels/1');
        $this->assertSame(ShipmentResult::LABEL_UNAVAILABLE, app(ShipmentService::class)->label($this->shipmentId)->kind);
    }

    /** @return array<string, array{string}> */
    public static function refused(): array
    {
        return [
            'another host' => ['https://evil.example/labels/1'],
            'a look-alike suffix' => ['https://'.self::FAKE_API_HOST.'.evil.example/labels/1'],
            'a look-alike prefix' => ['https://evil-'.self::FAKE_API_HOST.'/labels/1'],
            'a subdomain' => ['https://x.'.self::FAKE_API_HOST.'/labels/1'],
            'user info that hides the real host' => ['https://'.self::FAKE_API_HOST.'@evil.example/labels/1'],
            'user info on the allowed host' => ['https://user:pass@'.self::FAKE_API_HOST.'/labels/1'],
            'another port' => ['https://'.self::FAKE_API_HOST.':8443/labels/1'],
        ];
    }

    #[DataProvider('refused')]
    public function test_any_other_link_is_refused_and_the_page_never_redirects(string $url): void
    {
        $this->actAsPanelAdministrator();
        $this->answerLink($url);

        $result = app(ShipmentService::class)->label($this->shipmentId);

        $this->assertSame(ShipmentResult::LABEL_UNAVAILABLE, $result->kind);
        $this->assertSame(ShipmentError::LABEL_UNAVAILABLE, $result->code);
        $this->assertNull($result->label);

        $response = $this->get(route('filament.admin.orders.voucher-label', ['order' => $this->orderId]));
        $this->assertNotSame(302, $response->getStatusCode());
        $this->assertNull($response->headers->get('Location'));
    }

    public function test_the_link_is_neither_stored_nor_logged(): void
    {
        $this->actAsPanelAdministrator();
        Log::spy();
        $this->answerLink('https://'.self::FAKE_API_HOST.'/labels/secret-label-token');
        $state = static fn (): string => json_encode([DB::table('shipments')->get(), DB::table('shipment_events')->count(), DB::table('order_events')->count()]);
        $before = $state();

        $this->get(route('filament.admin.orders.voucher-label', ['order' => $this->orderId]))->assertStatus(302);
        $this->answerLink('https://evil.example/labels/secret-label-token');
        $this->get(route('filament.admin.orders.voucher-label', ['order' => $this->orderId]));

        $this->assertSame($before, $state());
        foreach (['shipments', 'shipment_events', 'order_events', 'orders'] as $table) {
            $this->assertStringNotContainsString('secret-label-token', json_encode(DB::table($table)->get()));
        }
        Log::shouldNotHaveReceived('warning', fn ($m, $context = []) => str_contains($m.json_encode($context), 'secret-label-token'));
        Log::shouldNotHaveReceived('info', fn ($m, $context = []) => str_contains($m.json_encode($context), 'secret-label-token'));
        Log::shouldNotHaveReceived('error', fn ($m, $context = []) => str_contains($m.json_encode($context), 'secret-label-token'));
    }

    public function test_bytes_still_work_as_before(): void
    {
        $this->actAsPanelAdministrator();
        $this->gateway->answerLabel(ShipmentOutcome::ok(200, null, [], new LabelDocument("%PDF-1.4\nbody")));

        $response = $this->get(route('filament.admin.orders.voucher-label', ['order' => $this->orderId]))->assertOk();

        $this->assertSame("%PDF-1.4\nbody", $response->getContent());
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
    }
}
