<?php

namespace Tests\Feature\Modules;

use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Shipments\VoucherBlock;
use DateTimeImmutable;
use EasyCo\Order\Contracts\OrderRepository;
use EasyCo\Order\Enums\OrderStatus;
use EasyCo\Payment\Contracts\PaymentRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Livewire\Livewire;
use Tests\Concerns\BuildsRefundableOrders;
use Tests\Concerns\EnablesBoxNow;
use Tests\Concerns\InstallsFakeCourierModule;
use Tests\Concerns\MakesPickupPointOrders;
use Tests\Feature\Mail\ActsAsMailStaff;
use Tests\Fixtures\Modules\FakeModule\PointsProvider;
use Tests\Support\FakeModules;
use Tests\Support\MakesLicenceKeys;
use Tests\TestCase;

/**
 * SEC-5d: what a module's panel receives (an allow-list: ids, state and closed facts, never a person's data) and what of its HTML reaches the page (the panel profile
 * of the core's sanitiser). The panel is a fixture view that does everything a hostile one would.
 */
class ModulePanelOutputTest extends TestCase
{
    use ActsAsMailStaff;
    use BuildsRefundableOrders;
    use EnablesBoxNow;
    use FakeModules;
    use InstallsFakeCourierModule;
    use MakesLicenceKeys;
    use MakesPickupPointOrders;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareCourierShop();
        $this->installCourierModule();
        $this->actingAsAdministrator();
    }

    protected function tearDown(): void
    {
        $this->resetFakeModule();
        parent::tearDown();
    }

    /** @return array{html: string, data: array<string, mixed>} */
    private function drawEvilPanel(string $orderId): array
    {
        PointsProvider::$panelView = 'fake-module::evil_panel';
        $data = [];
        View::composer('fake-module::evil_panel', static function ($view) use (&$data): void {
            $data = $view->getData();
        });

        return ['html' => Livewire::test(ViewOrder::class, ['record' => $orderId])->assertOk()->html(), 'data' => $data];
    }

    public function test_scripts_handlers_styles_and_foreign_bindings_of_a_panel_are_not_in_the_page(): void
    {
        $html = $this->drawEvilPanel($this->lockerOrderId())['html'];

        $this->assertStringContainsString('data-voucher-panel="boxnow"', $html, 'the panel is drawn');
        $this->assertStringContainsString('data-fake-panel', $html, 'its harmless markup is kept');
        $this->assertStringNotContainsString('window.stolen', $html);
        $this->assertStringNotContainsString('steal(', $html, 'no inline handler, no script-URL');
        $this->assertStringNotContainsString('onclick', $html);
        $this->assertStringNotContainsString('onfocus', $html);
        $this->assertStringNotContainsString('position:fixed', $html, 'no style attribute');
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringNotContainsString('tracker.example.test', $html, 'no image, no outside request');
        $this->assertStringNotContainsString('wire:click="cancelVoucher"', $html, 'no action of the page can be bound by a module');
        $this->assertDoesNotMatchRegularExpression('/<button[^>]*>\s*now\s*<\/button>/', $html, 'the panel\'s own button is gone (the page\'s create button, which is the core\'s, stays)');
        $this->assertStringNotContainsString('wire:model="voucherSize"', $html, 'only the form input the page owns');
        $this->assertStringNotContainsString('x-data="{ a: 1 }"', $html);
    }

    public function test_the_form_input_a_panel_is_meant_to_fill_survives(): void
    {
        $html = $this->drawEvilPanel($this->lockerOrderId())['html'];

        $this->assertStringContainsString('wire:model="voucherInput.weight"', $html);
    }

    public function test_the_panel_view_gets_only_the_allow_listed_keys(): void
    {
        $orderId = $this->lockerOrderId();
        $seen = $this->drawEvilPanel($orderId)['data'];

        $this->assertSame(['block', 'courier'], array_keys($seen), 'the view data is the block and the courier code, nothing else (no page, no record, no staff)');
        $this->assertSame([], array_diff(array_keys($seen['block']), VoucherBlock::PANEL_KEYS), 'only the keys the contract lists');
        $this->assertEqualsCanonicalizing(
            ['orderId', 'courier', 'courierName', 'state', 'attempt', 'showForm', 'sizes', 'collect', 'destination', 'parcelWeightGrams'],
            VoucherBlock::PANEL_KEYS,
            'the pinned list of module-api.md §8.5: a new key is a change of the API',
        );
        $this->assertEqualsCanonicalizing(VoucherBlock::PANEL_KEYS, array_keys($seen['block']), 'the panel gets every listed key (a value may be null) and nothing else');
        $this->assertSame($orderId, $seen['block']['orderId']);
        foreach (['recipient', 'shipment', 'senderMissing', 'history', 'panel', 'why'] as $key) {
            $this->assertArrayNotHasKey($key, $seen['block'], $key.' stays in the core');
        }
    }

    /** VAL-2b: the weight is the order's own grams (no default added), null when the order has none. */
    public function test_the_panel_gets_the_orders_parcel_weight_or_null(): void
    {
        $weighed = $this->lockerOrderId();
        DB::table('orders')->where('id', $weighed)->update(['parcel_weight_grams' => 1730]);
        $seen = $this->drawEvilPanel($weighed)['data'];

        $this->assertSame(1730, $seen['block']['parcelWeightGrams'], 'an int, the order\'s grams');

        $none = $this->lockerOrderId();
        DB::table('orders')->where('id', $none)->update(['parcel_weight_grams' => null]);
        $seen = $this->drawEvilPanel($none)['data'];

        $this->assertArrayHasKey('parcelWeightGrams', $seen['block']);
        $this->assertNull($seen['block']['parcelWeightGrams'], 'no weight is null, not the core\'s 1000 g default');
    }

    public function test_no_value_of_a_person_is_anywhere_in_what_the_panel_gets(): void
    {
        $orderId = $this->lockerOrderId();
        $order = app(OrderRepository::class)->findById($orderId);
        $seen = json_encode($this->drawEvilPanel($orderId)['data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $this->assertIsString($seen);
        foreach ([$order->phone(), $order->email(), $order->recipientFullName(), $order->recipientFirstName(), $order->recipientLastName()] as $personal) {
            $this->assertNotSame('', trim((string) $personal), 'the fixture order has this value, so the check means something');
            $this->assertStringNotContainsString((string) $personal, $seen);
        }
        foreach (['sender_phone', 'sender_email', 'sender_name', '+359', '@example.test'] as $needle) {
            $this->assertStringNotContainsString($needle, $seen);
        }
    }

    public function test_a_street_address_order_gives_a_panel_only_the_kind_of_destination(): void
    {
        $orderId = $this->addressOrderId();
        $seen = $this->drawEvilPanel($orderId)['data'];

        $this->assertSame(['kind' => 'address', 'name' => null, 'code' => null, 'address' => null], $seen['block']['destination']);
        $this->assertStringNotContainsString('Test 5', (string) json_encode($seen));
        $this->assertStringNotContainsString('Plovdiv', (string) json_encode($seen));
    }

    /** VAL-2a: an order that may not get a waybill has no panel, and the module's view is not even run for it. */
    public function test_a_cancelled_order_gets_no_panel_and_the_module_view_is_not_run(): void
    {
        $orderId = $this->lockerOrderId();
        DB::table('orders')->where('id', $orderId)->update(['status' => OrderStatus::CANCELLED->value]);
        $drawn = false;
        PointsProvider::$panelView = 'fake-module::evil_panel';
        View::composer('fake-module::evil_panel', static function () use (&$drawn): void {
            $drawn = true;
        });

        $html = Livewire::test(ViewOrder::class, ['record' => $orderId])->assertOk()->html();

        $this->assertFalse($drawn, 'the panel view was not rendered');
        $this->assertStringNotContainsString('data-voucher-panel', $html);
        $this->assertStringNotContainsString('data-fake-panel', $html);
        $this->assertStringNotContainsString('data-voucher-create', $html, 'no create button');
        $this->assertStringContainsString('data-voucher-why="status_other"', $html);
    }

    /** VAL-2a.1: the same for an unpaid bank transfer (the service's payment rule); once the payment is settled the panel is drawn again. */
    public function test_an_unpaid_bank_transfer_gets_no_panel_and_a_settled_one_does(): void
    {
        $orderId = $this->lockerOrderId();
        DB::table('payments')->where('order_id', $orderId)->update(['method' => 'bank_transfer']);
        $drawn = false;
        PointsProvider::$panelView = 'fake-module::evil_panel';
        View::composer('fake-module::evil_panel', static function () use (&$drawn): void {
            $drawn = true;
        });

        $html = Livewire::test(ViewOrder::class, ['record' => $orderId])->assertOk()->html();

        $this->assertFalse($drawn, 'the panel view was not rendered');
        $this->assertStringNotContainsString('data-voucher-panel', $html);
        $this->assertStringNotContainsString('data-voucher-create', $html);
        $this->assertStringContainsString('data-voucher-why="bank_transfer_unpaid"', $html);

        $payments = app(PaymentRepository::class);

        foreach ($payments->findByOrderId($orderId) as $payment) {
            $payment->confirm(new DateTimeImmutable);
            $payments->save($payment);
        }

        $html = Livewire::test(ViewOrder::class, ['record' => $orderId])->assertOk()->html();

        $this->assertTrue($drawn, 'a settled bank transfer draws the panel');
        $this->assertStringContainsString('data-voucher-panel="boxnow"', $html);
    }

    public function test_the_page_itself_still_shows_the_recipient_to_staff(): void
    {
        $orderId = $this->lockerOrderId();
        $order = app(OrderRepository::class)->findById($orderId);
        PointsProvider::$panelView = 'fake-module::panel';

        $html = Livewire::test(ViewOrder::class, ['record' => $orderId])->assertOk()->html();

        $this->assertStringContainsString(e($order->recipientFullName()), $html, 'the core\'s own part of the block is unchanged for staff');
    }
}
