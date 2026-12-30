<?php

namespace Tests\Feature\Storefront;

use App\Mail\OrderConfirmationContent;
use App\Mail\RenderedMail;
use App\Privacy\PrivacyExportBuilder;
use App\Services\AccountOrderReader;
use App\Services\CheckoutLinePricer;
use App\Services\OrderEditor;
use App\Services\OrderPaymentConfirmer;
use App\Services\OrderPromotionCodeChange;
use App\Services\OrderStatusChanger;
use App\Settings\Contracts\SiteSettingsRepository;
use App\Shipments\ShipmentRequestAssembler;
use EasyCo\Account\Persistence\Eloquent\AccountModel;
use EasyCo\OperationalSales\Contracts\TransactionRepository;
use EasyCo\Pricing\Money;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportAutoInjectedAssets\SupportAutoInjectedAssets;
use Tests\Feature\Account\Concerns\DrivesAccountApi;
use Tests\Feature\Mail\PlacesOrdersForMail;
use Tests\TestCase;

/**
 * PAY-1: what a customer is told about the money and the lines of an order AFTER the order changed - on the order-received
 * page, the account page, the account API, the confirmation mail and the personal-data export. Real flows only: checkout,
 * OrderPaymentConfirmer, OrderStatusChanger, OrderEditor.
 */
class OrderCurrentPaymentReadersTest extends TestCase
{
    use DrivesAccountApi;
    use PlacesOrdersForMail;
    use RefreshDatabase;

    private const IBAN_SHOWN = 'BG80 BNBG 9661 1020 3456 78';

    private const COD_NOTE = 'Amount to pay on delivery';

    /** @var array<string, string> key => variation id */
    private array $variations = [];

    private ?AccountModel $account = null;

    protected function setUp(): void
    {
        parent::setUp();

        SupportAutoInjectedAssets::$hasRenderedAComponentThisRequest = false;
        $this->driveAccountApi();
        $this->setUpPlacesOrders();
        config(['ratelimits.account-read' => 1000, 'ratelimits.checkout' => 1000, 'ratelimits.cart-write' => 1000, 'app.name' => 'Raf Shop']);

        $settings = app(SiteSettingsRepository::class);
        $settings->set('payment.bank_transfer.account_holder', 'Raf Ltd');
        $settings->set('payment.bank_transfer.iban', 'BG80BNBG96611020345678');
    }

    // ---- fixtures --------------------------------------------------------------------------------------------------------

    private function variationFor(string $key): string
    {
        $prices = ['Alpha' => '10.00', 'Beta' => '5.00', 'Gamma' => '8.00'];

        return $this->variations[$key] ??= $this->mailVariation("Product {$key}", $prices[$key], 50)['variationId'];
    }

    /**
     * A real guest order through the checkout, then given to an account (so the account page and API show it too).
     *
     * @param  array<string, int>  $lines  Alpha|Beta|Gamma => quantity
     * @return array{id: string, url: string}
     */
    private function place(string $method, array $lines = ['Alpha' => 2, 'Beta' => 3]): array
    {
        $cartId = '';

        foreach ($lines as $key => $quantity) {
            $cartId = (string) $this->postJson('/api/cart/lines', ['variation_id' => $this->variationFor($key), 'quantity' => $quantity])->assertStatus(201)->json('cart_id');
        }

        $response = $this->postJson('/api/checkout', [
            'cart_id' => $cartId,
            'email' => 'buyer@example.com',
            'recipient_first_name' => 'Ivan', 'recipient_last_name' => 'Ivanov',
            'phone' => '+359888000000',
            'payment_method' => $method,
            'delivery_type' => 'street_address',
            'country' => 'BG', 'city' => 'Sofia', 'postal_code' => '1000', 'address_line_1' => 'Vitosha Blvd 1',
            ...$this->shippingPayload(),
        ])->assertStatus(201);

        $id = (string) $response->json('order.id');
        $this->account ??= $this->verifiedAccount('buyer@example.com');
        DB::table('orders')->where('id', $id)->update(['account_id' => $this->account->getKey()]);

        return ['id' => $id, 'url' => (string) $response->json('confirmation_url')];
    }

    private function now2(): DateTimeImmutable
    {
        return new DateTimeImmutable;
    }

    private function changer(): OrderStatusChanger
    {
        return app(OrderStatusChanger::class);
    }

    private function receiveTransfer(string $orderId): void
    {
        app(OrderPaymentConfirmer::class)->confirm((string) DB::table('payments')->where('order_id', $orderId)->value('id'), $this->now2());
    }

    private function shipIt(string $orderId): void
    {
        $this->changer()->confirm($orderId, $this->now2());
        $this->changer()->ship($orderId, $this->now2());
    }

    /** @return array<string, object> product name => the order's CURRENT sale line row (test-side, from the raw tables) */
    private function currentRows(string $orderId): array
    {
        $transactions = [DB::table('orders')->where('id', $orderId)->value('transaction_id'), ...DB::table('order_events')
            ->where('order_id', $orderId)->where('type', 'edited')->whereNotNull('transaction_id')->pluck('transaction_id')->all()];
        $rows = [];

        foreach (DB::table('operational_sales_sale_lines')->whereIn('transaction_id', $transactions)->where('type', 'sale')->orderBy('id')->get() as $row) {
            $away = (int) DB::table('operational_sales_sale_lines')->where('type', 'edit_reversal')->where('originating_sale_line_id', $row->id)->sum('quantity_returned');

            if ($row->quantity - $away > 0) {
                $rows[$row->product_name] = $row;
            }
        }

        return $rows;
    }

    /** removes Beta, changes Alpha from 2 to 3, adds 1 Gamma: the order is then 3 x 10.00 + 1 x 8.00 = 38.00 */
    private function editIt(string $orderId): void
    {
        $gamma = $this->variationFor('Gamma');
        $lines = app(TransactionRepository::class)->findByIdWithSaleLines((string) DB::table('orders')->where('id', $orderId)->value('transaction_id'))->saleLines();
        $byName = [];

        foreach ($lines as $line) {
            $byName[$line->productName()] = $line;
        }

        $priced = app(CheckoutLinePricer::class)->priceLine($gamma, 1, 'EUR');
        $zero = Money::fromMinorUnits(0, 'EUR');

        app(OrderEditor::class)->apply(
            orderId: $orderId,
            expectedRevision: 0,
            lineChanges: [
                ['change' => 'remove', 'originatingLine' => $byName['Product Beta']],
                ['change' => 'change_quantity', 'originatingLine' => $byName['Product Alpha'], 'quantity' => 3],
                ['change' => 'add', 'pricedLine' => [
                    'variationId' => $priced->variationId(), 'quantity' => 1,
                    'regularUnitPrice' => $priced->regularUnitPrice(), 'finalUnitPrice' => $priced->unitPrice(), 'unitCost' => $priced->unitCost(),
                    'productName' => $priced->productName(), 'sku' => $priced->sku(),
                    'promotionDiscountShare' => $zero, 'discretionaryDiscount' => $zero,
                ]],
            ],
            promotionCode: OrderPromotionCodeChange::unchanged(),
            editedBy: null,
            editedByName: null,
            reason: null,
            occurredAt: $this->now2(),
        );
    }

    // ---- what a customer sees ----------------------------------------------------------------------------------------------

    private function page(array $order): string
    {
        SupportAutoInjectedAssets::$hasRenderedAComponentThisRequest = false;

        return $this->get($order['url'])->assertOk()->getContent();
    }

    private function accountPage(array $order): string
    {
        $this->actingAs($this->account, 'customer');

        return $this->get('/account/orders/'.$order['id'])->assertOk()->getContent();
    }

    /** @return array<string, mixed> */
    private function api(array $order): array
    {
        $this->actingAs($this->account, 'customer');

        return $this->getJson('/api/account/orders/'.$order['id'])->assertOk()->json('data');
    }

    private function mail(array $order): RenderedMail
    {
        return app(OrderConfirmationContent::class)->build((object) ['related_id' => $order['id'], 'locale' => 'en']);
    }

    /** @return array<string, mixed> */
    private function exported(array $order): array
    {
        $json = json_decode(app(PrivacyExportBuilder::class)->build('buyer@example.com')['json'], true, 512, JSON_THROW_ON_ERROR);

        foreach ($json['sections']['orders']['data'] ?? $json['orders']['data'] as $row) {
            if ($row['number'] === $order['id']) {
                return $row;
            }
        }

        $this->fail('The order is not in the export.');
    }

    private function assertAsksForNothing(array $order): void
    {
        foreach (['the page' => $this->page($order), 'the account page' => $this->accountPage($order)] as $where => $html) {
            $this->assertStringNotContainsString(self::IBAN_SHOWN, $html, "{$where} shows no bank details");
            $this->assertStringNotContainsString(self::COD_NOTE, $html, "{$where} asks for no cash");
        }

        $payment = $this->api($order)['payment'];
        $this->assertNull($payment['bank'], 'the account API has no bank block');
        $this->assertNull($payment['cash_on_delivery_due'], 'the account API asks for no cash');
    }

    public function test_the_waybill_collects_what_the_customer_is_shown_for_an_open_order_and_after_an_edit(): void
    {
        $order = $this->place('cash_on_delivery');
        $waybill = static fn (): ?int => app(ShipmentRequestAssembler::class)->codMinor($order['id']);

        $this->assertSame(3500, $waybill());
        $this->assertSame('35.00 €', $this->api($order)['payment']['cash_on_delivery_due']);

        $this->editIt($order['id']);

        $this->assertSame(3800, $waybill());
        $this->assertSame('38.00 €', $this->api($order)['payment']['cash_on_delivery_due']);
    }

    // ---- a. money is not asked for again --------------------------------------------------------------------------------------

    public function test_a_received_bank_transfer_is_not_asked_for_again(): void
    {
        $order = $this->place('bank_transfer');
        $this->receiveTransfer($order['id']);

        $this->assertAsksForNothing($order);
        $this->assertSame('bank_transfer', $this->api($order)['payment']['method'], 'the method is still named');
    }

    public function test_a_delivered_cash_on_delivery_order_is_not_asked_for_again(): void
    {
        $order = $this->place('cash_on_delivery');
        $this->shipIt($order['id']);
        $this->changer()->deliver($order['id'], $this->now2());

        $this->assertAsksForNothing($order);
        $this->assertSame('cash_on_delivery', $this->api($order)['payment']['method']);
    }

    public function test_a_cancelled_order_is_not_asked_for(): void
    {
        foreach (['cash_on_delivery', 'bank_transfer'] as $method) {
            $order = $this->place($method);
            $this->changer()->cancel($order['id'], $this->now2());

            $this->assertAsksForNothing($order);
            $this->assertSame($method, $this->api($order)['payment']['method']);
        }
    }

    // ---- b. an edited unpaid bank order keeps its bank details -------------------------------------------------------------

    public function test_b_an_edited_unpaid_bank_order_keeps_the_bank_details_with_the_new_amount_after_the_first_hour(): void
    {
        $order = $this->place('bank_transfer');
        $this->editIt($order['id']);
        $this->travel(2)->hours();

        $html = $this->page($order);

        $this->assertStringContainsString(self::IBAN_SHOWN, $html);
        $this->assertStringContainsString('38.00 €', $html, 'the new amount');
        $this->assertStringNotContainsString('35.00 €', $html, 'not the old one');
    }

    // ---- c. the current lines ----------------------------------------------------------------------------------------------

    public function test_c_an_edited_order_shows_the_same_current_lines_everywhere(): void
    {
        $order = $this->place('cash_on_delivery');
        $this->editIt($order['id']);

        $expected = [];
        $sum = 0;

        foreach ($this->currentRows($order['id']) as $name => $row) {
            $expected[$name] = (int) $row->quantity;
            $sum += (int) $row->quantity * (int) $row->final_unit_price_minor;
        }

        $this->assertSame(['Product Alpha' => 3, 'Product Gamma' => 1], $expected);
        $this->assertSame(3800, $sum);
        $this->assertSame(3800, (int) DB::table('orders')->where('id', $order['id'])->value('subtotal_minor'), 'the lines shown add up to the subtotal shown');

        foreach (['page' => $this->page($order), 'account page' => $this->accountPage($order)] as $where => $html) {
            $this->assertSame(2, substr_count($html, 'class="sf-received-line"'), "lines on the {$where}");
            $this->assertStringContainsString('Product Gamma', $html, $where);
            $this->assertStringNotContainsString('Product Beta', $html, $where);
        }

        $api = $this->api($order);
        $this->assertSame([['Product Alpha', 3, '10.00 €', '30.00 €'], ['Product Gamma', 1, '8.00 €', '8.00 €']], array_map(
            static fn (array $line): array => [$line['name'], $line['quantity'], $line['unit_price'], $line['line_total']],
            $api['lines'],
        ));
        $this->assertSame('38.00 €', $api['totals']['subtotal']);

        $this->assertSame(4, app(AccountOrderReader::class)->list($this->account, 1)['data'][0]['items_count'], '3 + 1 units');

        $mail = $this->mail($order);
        $this->assertStringContainsString('Product Gamma', $mail->html);
        $this->assertStringContainsString('30.00 €', $mail->html);
        $this->assertStringNotContainsString('Product Beta', $mail->html);

        $this->assertSame([['Product Alpha', 3, '30.00'], ['Product Gamma', 1, '8.00']], array_map(
            static fn (array $line): array => [$line['name'], $line['quantity'], $line['line_total']],
            $this->exported($order)['lines'],
        ));
    }

    // ---- d. a partial return of an unpaid order ----------------------------------------------------------------------------

    public function test_d_after_a_partial_return_the_page_and_the_waybill_show_the_same_amount(): void
    {
        $order = $this->place('cash_on_delivery');
        $this->shipIt($order['id']);
        $alpha = $this->currentRows($order['id'])['Product Alpha'];

        $this->changer()->recordReturn($order['id'], [['originatingSaleLineId' => (string) $alpha->id, 'quantityReturned' => 1, 'restock' => true]], $this->now2());

        $collected = app(ShipmentRequestAssembler::class)->codMinor($order['id']);
        $this->assertSame(2500, $collected, '35.00 less the returned 10.00');

        foreach (['page' => $this->page($order), 'account page' => $this->accountPage($order)] as $where => $html) {
            $this->assertStringContainsString(self::COD_NOTE.': 25.00 €', $html, $where);
            $this->assertSame(2, substr_count($html, 'class="sf-received-line"'), "a returned line stays on the {$where}");
        }

        $this->assertSame('25.00 €', $this->api($order)['payment']['cash_on_delivery_due']);
    }

    // ---- queries -----------------------------------------------------------------------------------------------------------

    /** a page of 20 orders costs what a page of 1 does, edited orders included */
    public function test_the_account_list_and_the_export_read_the_lines_of_many_orders_at_once(): void
    {
        $first = $this->place('cash_on_delivery');
        $this->editIt($first['id']);
        $count = function (\Closure $read): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $read();
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };
        $list = fn (): array => app(AccountOrderReader::class)->list($this->account, 1);
        $export = fn (): array => app(PrivacyExportBuilder::class)->build('buyer@example.com');
        $list();   // warm: settings
        $export();

        $one = [$count($list), $count($export)];

        for ($i = 0; $i < 19; $i++) {
            $this->place('cash_on_delivery', ['Alpha' => 1]);
        }

        $twenty = [$count($list), $count($export)];

        fwrite(STDERR, "\n[query-count] account list: 1 order {$one[0]}, 20 orders {$twenty[0]}; export: 1 order {$one[1]}, 20 orders {$twenty[1]}\n");
        $this->assertCount(20, $list()['data']);
        $this->assertSame($one, $twenty);
    }

    // ---- an order nothing happened to --------------------------------------------------------------------------------------

    public function test_an_order_nothing_happened_to_reads_as_before(): void
    {
        $cash = $this->place('cash_on_delivery');
        $bank = $this->place('bank_transfer');

        foreach ([$this->page($cash), $this->accountPage($cash)] as $html) {
            $this->assertStringContainsString(self::COD_NOTE.': 35.00 €', $html);
            $this->assertStringNotContainsString(self::IBAN_SHOWN, $html);
            $this->assertSame(2, substr_count($html, 'class="sf-received-line"'));
        }

        foreach ([$this->page($bank), $this->accountPage($bank)] as $html) {
            $this->assertStringContainsString(self::IBAN_SHOWN, $html);
            $this->assertStringContainsString('35.00 €', $html);
        }

        $this->assertStringContainsString(self::COD_NOTE, $this->mail($cash)->html);
        $this->assertStringContainsString(self::IBAN_SHOWN, $this->mail($bank)->html);
        $this->assertSame('cash_on_delivery', $this->exported($cash)['payment_method']);
        $this->assertSame([['Product Alpha', 2, '20.00'], ['Product Beta', 3, '15.00']], array_map(
            static fn (array $line): array => [$line['name'], $line['quantity'], $line['line_total']],
            $this->exported($cash)['lines'],
        ));
    }
}
