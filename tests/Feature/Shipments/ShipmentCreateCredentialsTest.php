<?php

namespace Tests\Feature\Shipments;

use App\Couriers\CourierSettings;
use App\Settings\Contracts\SiteSettingsRepository;
use App\Shipments\ShipmentResult;
use App\Shipments\ShipmentService;
use App\Shipments\VoucherMessages;
use DateTimeImmutable;
use EasyCo\Order\Enums\OrderStatus;
use EasyCo\Payment\Contracts\PaymentRepository;
use EasyCo\Payment\Enums\PaymentStatus;
use EasyCo\Payment\Payment;
use EasyCo\Pricing\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Concerns\BuildsRefundableOrders;
use Tests\Concerns\EnablesBoxNow;
use Tests\Concerns\MakesPickupPointOrders;
use Tests\TestCase;

/**
 * COUR-fix-1: the courier's ENVIRONMENT as the admin form saves it is what a create reads. Test and production credentials are separate keys: while the
 * environment is test the production ones are not needed, and the other way round; the credentials of the OTHER environment are never used. A refusal
 * writes one log line (carrier, order id, closed reason), never a credential. The real BOX NOW gateway runs behind the service with Http faked (the
 * environment handling is the same code for every courier: ShipmentService::courier() -> CourierSettings::credentials()).
 */
class ShipmentCreateCredentialsTest extends TestCase
{
    use BuildsRefundableOrders;
    use EnablesBoxNow;
    use MakesPickupPointOrders;
    use RefreshDatabase;

    private const SENDER = ['sender_name' => 'Shop Test Ltd', 'sender_phone' => '+359 2 123 4567', 'sender_email' => 'shop@example.test'];

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    private function order(): string
    {
        $orderId = $this->refundableOrder([['quantity' => 1, 'unit' => 2550]], status: OrderStatus::CONFIRMED, settle: false)['orderId'];
        $this->deliverToPickupPoint($orderId);
        DB::table('order_pickup_points')->insert([
            'order_id' => $orderId, 'point_id' => null, 'carrier_code' => 'boxnow', 'external_ref' => '5365', 'kind' => 'locker',
            'name' => 'Test Locker 1', 'address_line' => 'Test street 1', 'settlement_name' => 'Sofia', 'postcode' => '1000', 'created_at' => now(),
        ]);
        $payment = Payment::create($orderId, 'cash_on_delivery', Money::fromMinorUnits(2550, 'EUR'), PaymentStatus::PENDING);
        $payment->recordAttemptResult(PaymentStatus::PENDING, null, null, new DateTimeImmutable('2026-09-28 09:00:00'));
        app(PaymentRepository::class)->save($payment);

        return $orderId;
    }

    /** Credentials of ONE environment, written the way the admin form stores them (the secret encrypted). */
    private function credentialsOf(string $environment, string $clientId): void
    {
        $settings = app(SiteSettingsRepository::class);
        $settings->set("couriers.boxnow.{$environment}.client_id", $clientId);
        $settings->set("couriers.boxnow.{$environment}.client_secret", Crypt::encryptString('fake-client-secret-for-tests-only'));
    }

    private function select(string $environment): void
    {
        $settings = app(SiteSettingsRepository::class);
        $settings->set('couriers.boxnow.enabled', '1');
        $settings->set('couriers.boxnow.environment', $environment);
    }

    private function fakeBoxNow(): void
    {
        Http::fake([
            '*/api/v1/auth-sessions' => Http::response(['access_token' => 'fake-token-for-tests-only', 'token_type' => 'Bearer', 'expires_in' => 3600]),
            '*/api/v1/delivery-requests' => Http::response(['id' => 'REQ-1', 'parcels' => [['id' => '1234567890']]]),
        ]);
    }

    private function create(string $orderId): ShipmentResult
    {
        return app(ShipmentService::class)->create($orderId, 'boxnow', '2', '2', self::SENDER, 7);
    }

    public function test_the_environment_the_form_saved_decides_which_credentials_a_create_reads(): void
    {
        $this->select('test');
        $this->credentialsOf('test', 'test-client-id');
        $this->fakeBoxNow();

        $this->assertSame('test', app(CourierSettings::class)->environment('boxnow')->value);
        $this->assertSame(ShipmentResult::CREATED, $this->create($this->order())->kind);

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'api-stage.boxnow.bg') && str_ends_with($request->url(), '/api/v1/auth-sessions') && ($request->data()['client_id'] ?? null) === 'test-client-id');
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'api-production.boxnow.bg'));
    }

    public function test_production_credentials_are_not_needed_while_the_environment_is_test(): void
    {
        $this->select('test');
        $this->credentialsOf('test', 'test-client-id');
        $this->fakeBoxNow();

        $this->assertNull(app(SiteSettingsRepository::class)->get('couriers.boxnow.production.client_id'), 'nothing is stored for production');
        $this->assertSame(ShipmentResult::CREATED, $this->create($this->order())->kind);
    }

    public function test_test_credentials_are_not_needed_while_the_environment_is_production(): void
    {
        $this->select('production');
        $this->credentialsOf('production', 'live-client-id');
        $this->fakeBoxNow();

        $this->assertNull(app(SiteSettingsRepository::class)->get('couriers.boxnow.test.client_id'), 'nothing is stored for test');
        $this->assertSame(ShipmentResult::CREATED, $this->create($this->order())->kind);

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'api-production.boxnow.bg') && ($request->data()['client_id'] ?? null) === 'live-client-id');
    }

    public function test_the_credentials_of_the_other_environment_are_never_used(): void
    {
        // production credentials only, the environment is test: nothing goes out, and it is the credentials that are reported
        $this->select('test');
        $this->credentialsOf('production', 'live-client-id');
        $this->fakeBoxNow();

        $result = $this->create($this->order());

        $this->assertNotSame(ShipmentResult::CREATED, $result->kind);
        $this->assertSame('not_configured', $result->code);
        Http::assertNothingSent();

        // and the other way round
        $this->select('production');
        $this->app->forgetInstance(SiteSettingsRepository::class);
        DB::table('site_settings')->where('key', 'like', 'couriers.boxnow.production.%')->delete();
        $this->credentialsOf('test', 'test-client-id');
        $this->app->forgetInstance(SiteSettingsRepository::class);

        $second = $this->create($this->order());

        $this->assertNotSame(ShipmentResult::CREATED, $second->kind);
        $this->assertSame('not_configured', $second->code);
        Http::assertNothingSent();
    }

    public function test_a_refused_create_writes_one_line_with_the_carrier_the_order_and_the_reason_and_no_credential(): void
    {
        $this->select('test');
        $this->credentialsOf('test', 'client-id-that-must-not-be-logged');
        Log::spy();

        // an order that is not confirmed is refused before the courier is called
        $orderId = $this->refundableOrder([['quantity' => 1, 'unit' => 2550]], status: OrderStatus::PLACED, settle: false)['orderId'];

        $result = $this->create($orderId);

        $this->assertTrue($result->isRefused());
        Log::shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context) use ($orderId, $result): bool {
            $line = $message.' '.json_encode($context);

            return $message === 'Shipment create refused.'
                && $context === ['carrier' => 'boxnow', 'order_id' => $orderId, 'reason' => $result->code]
                && ! str_contains($line, 'client-id-that-must-not-be-logged') && ! str_contains($line, 'fake-client-secret');
        });
    }

    public function test_a_successful_create_writes_no_refusal_line(): void
    {
        $this->select('test');
        $this->credentialsOf('test', 'test-client-id');
        $this->fakeBoxNow();
        Log::spy();

        $this->assertSame(ShipmentResult::CREATED, $this->create($this->order())->kind);

        Log::shouldNotHaveReceived('warning', ['Shipment create refused.']);
    }

    public function test_the_sender_missing_text_names_the_sender_and_not_the_access_data(): void
    {
        foreach (['bg', 'en'] as $locale) {
            app()->setLocale($locale);

            $sender = VoucherMessages::reason('sender_missing', 'econt');
            $access = VoucherMessages::reason('not_configured', 'econt');

            $this->assertNotSame($access, $sender, "{$locale}: the two are different sentences");
            $this->assertStringNotContainsString('Куриери → ', $sender, "{$locale}: Econt's sender is not in Couriers → Econt");
        }
    }
}
