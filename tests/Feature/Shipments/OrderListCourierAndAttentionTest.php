<?php

namespace Tests\Feature\Shipments;

use App\Filament\Resources\OrderResource\Pages\ListOrders;
use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Orders\CourierFilter;
use App\Orders\OrderAttention;
use App\Shipments\ShipmentService;
use DateTimeImmutable;
use EasyCo\Order\Enums\OrderStatus;
use EasyCo\Order\Persistence\Eloquent\OrderModel;
use EasyCo\Shipments\Contracts\ShipmentRepository;
use EasyCo\Shipments\CreatedParcel;
use EasyCo\Shipments\Enums\DestinationKind;
use EasyCo\Shipments\Shipment;
use EasyCo\Shipments\ShipmentParcelSpec;
use EasyCo\Shipments\ShipmentSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsRefundableOrders;
use Tests\Concerns\EnablesBoxNow;
use Tests\Concerns\MakesPickupPointOrders;
use Tests\Feature\Mail\ActsAsMailStaff;
use Tests\TestCase;

/**
 * COUR-3a.6, parts F and G: the «Куриер» column and filter of the orders list (matched through CourierDirectory::canonicalCode(), never by equality) and the
 * attention reasons (one query for the whole page, no N+1).
 */
class OrderListCourierAndAttentionTest extends TestCase
{
    use ActsAsMailStaff;
    use BuildsRefundableOrders;
    use EnablesBoxNow;
    use MakesPickupPointOrders;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->enableBoxNow();
        $this->actAsPanelAdministrator();
    }

    private function order(?string $carrier = null, OrderStatus $status = OrderStatus::CONFIRMED): string
    {
        $orderId = $this->refundableOrder([['quantity' => 1, 'unit' => 1000]], status: $status, settle: false)['orderId'];
        DB::table('orders')->where('id', $orderId)->update(['carrier_code' => $carrier]);

        return $orderId;
    }

    private function shipment(string $orderId, string $state, int $attempt = 1, ?DateTimeImmutable $at = null): void
    {
        $spec = new ShipmentSpec(
            destinationKind: DestinationKind::LOCKER, currency: 'EUR', parcels: [new ShipmentParcelSpec(1000, 2)], destinationRef: '5365', originRef: '2',
            serviceCode: 'locker', requestSnapshot: ['courier' => 'boxnow', 'order_number_prefix' => '', 'order_number' => $orderId.'-'.$attempt],
        );
        $shipment = Shipment::request($orderId, $attempt, 'boxnow', $spec, 7, new DateTimeImmutable);
        $repo = app(ShipmentRepository::class);
        $repo->save($shipment);
        $now = new DateTimeImmutable;
        $number = '99900'.$orderId.$attempt;

        match ($state) {
            'created', 'cancel_requested', 'cancelled' => $shipment->markCreated('REQ-'.$orderId.$attempt, $number, [new CreatedParcel(1, $number, $number)], $now),
            'failed' => $shipment->markFailed('phone_invalid', $now),
            'unknown' => $shipment->markUnknown('unknown_outcome', $now),
            default => null,
        };

        if ($state === 'cancel_requested' || $state === 'cancelled') {
            $shipment->requestCancel($now, 7);
        }

        if ($state === 'cancelled') {
            $shipment->markCancelled($now, 7);
        }

        $repo->save($shipment);

        if ($at !== null) {
            DB::table('shipments')->where('id', $shipment->id())->update(['created_at' => $at->format('Y-m-d H:i:s'), 'updated_at' => $at->format('Y-m-d H:i:s')]);
        }
    }

    /** @return list<string> the ids the filter keeps, sorted */
    private function filtered(array $choices): array
    {
        $query = OrderModel::query();
        app(CourierFilter::class)->apply($query, $choices);

        return $query->pluck('id')->map(fn ($id): string => (string) $id)->sort()->values()->all();
    }

    /** @param list<string> $ids @return list<string> */
    private function sorted(array $ids): array
    {
        sort($ids);

        return $ids;
    }

    // ---- G: the courier filter and column ------------------------------------------------------------------------------------------------------

    public function test_the_filter_matches_every_spelling_of_a_courier_through_the_canonical_code(): void
    {
        $o = [];

        foreach (['speedy', 'Speedy', 'Спиди', 'econt', 'Еконт', 'boxnow', 'BOX NOW', 'DHL Express'] as $stored) {
            $o[$stored] = $this->order($stored);
        }

        $o['null'] = $this->order(null);
        $o['empty'] = $this->order('');

        $this->assertSame($this->sorted([$o['speedy'], $o['Speedy'], $o['Спиди']]), $this->filtered(['speedy']));
        $this->assertSame($this->sorted([$o['econt'], $o['Еконт']]), $this->filtered(['econt']));
        $this->assertSame($this->sorted([$o['boxnow'], $o['BOX NOW']]), $this->filtered(['boxnow']));
        $this->assertSame([$o['DHL Express']], $this->filtered([CourierFilter::OTHER]), 'a non-empty text that matches no installed courier');
        $this->assertSame($this->sorted([$o['null'], $o['empty']]), $this->filtered([CourierFilter::NONE]));
        $this->assertSame($this->sorted([$o['speedy'], $o['Speedy'], $o['Спиди'], $o['null'], $o['empty']]), $this->filtered(['speedy', CourierFilter::NONE]), 'several choices are OR-ed');
        $this->assertCount(10, $this->filtered([]), 'no choice: no restriction');
    }

    public function test_the_options_are_the_installed_couriers_other_and_none(): void
    {
        $options = app(CourierFilter::class)->options();

        $keys = array_keys($options);
        $this->assertSame([CourierFilter::OTHER, CourierFilter::NONE], array_slice($keys, -2), 'the two extra choices come last');
        $this->assertSame(['boxnow', 'econt', 'speedy'], $this->sorted(array_slice($keys, 0, -2)), 'every installed courier');
        $this->assertSame(__('orders.filters.courier_other'), $options[CourierFilter::OTHER]);
        $this->assertSame(__('orders.filters.courier_none'), $options[CourierFilter::NONE]);
        $this->assertSame('Speedy', $options['speedy']);
    }

    public function test_the_column_shows_the_display_name_and_a_dash_for_none_and_the_list_filters_through_the_page(): void
    {
        $speedy = $this->order('Спиди');
        $free = $this->order('DHL Express');
        $none = $this->order(null);

        $display = app(CourierFilter::class);
        $this->assertSame('Speedy', $display->display('speedy'));
        $this->assertSame('Speedy', $display->display('Спиди'));
        $this->assertSame('DHL Express', $display->display('DHL Express'));
        $this->assertSame('—', $display->display(null));
        $this->assertSame('—', $display->display(''));

        $page = Livewire::test(ListOrders::class)->assertTableColumnExists('carrier_code');
        $page->assertCanSeeTableRecords([OrderModel::find($speedy), OrderModel::find($free), OrderModel::find($none)]);
        $page->filterTable('courier', ['speedy'])
            ->assertCanSeeTableRecords([OrderModel::find($speedy)])
            ->assertCanNotSeeTableRecords([OrderModel::find($free), OrderModel::find($none)]);
        $this->assertFalse(Livewire::test(ListOrders::class)->instance()->getTable()->getColumn('carrier_code')->isSortable(), 'not sortable');
    }

    // ---- F: the reasons --------------------------------------------------------------------------------------------------------------------------

    /** @return array<string, array{0: string, 1: ?string, 2: list<string>}> status, latest shipment state, reasons */
    public static function reasonMatrix(): array
    {
        $rows = [];
        $voucher = [
            'failed' => [OrderAttention::VOUCHER_FAILED, ['confirmed']],
            'unknown' => [OrderAttention::VOUCHER_UNKNOWN, ['confirmed', 'shipped']],
            'cancel_requested' => [OrderAttention::VOUCHER_CANCEL_UNCONFIRMED, ['confirmed', 'shipped']],
        ];

        foreach (['placed', 'confirmed', 'shipped', 'delivered', 'cancelled', 'refunded'] as $status) {
            foreach ([null, 'created', 'cancelled', ...array_keys($voucher)] as $state) {
                $reasons = [];

                if ($state !== null && isset($voucher[$state]) && in_array($status, $voucher[$state][1], true)) {
                    $reasons = [$voucher[$state][0]];
                }

                $rows[$status.' / '.($state ?? 'no shipment')] = [$status, $state, $reasons];
            }
        }

        return $rows;
    }

    #[DataProvider('reasonMatrix')]
    public function test_the_reasons_by_status_and_latest_voucher(string $status, ?string $state, array $expected): void
    {
        $orderId = $this->order('boxnow', OrderStatus::from($status));

        if ($state !== null) {
            $this->shipment($orderId, $state);
        }

        $this->assertSame($expected, app(OrderAttention::class)->forOrder($orderId));
    }

    public function test_a_requesting_voucher_is_a_reason_only_after_the_stale_limit_and_only_the_latest_attempt_counts(): void
    {
        $fresh = $this->order('boxnow');
        $this->shipment($fresh, 'requesting');
        $stale = $this->order('boxnow');
        $this->shipment($stale, 'requesting', 1, (new DateTimeImmutable)->modify('-'.(ShipmentService::REQUESTING_STALE_AFTER_SECONDS + 60).' seconds'));
        $recovered = $this->order('boxnow');
        $this->shipment($recovered, 'failed', 1);
        $this->shipment($recovered, 'created', 2);
        $retried = $this->order('boxnow');
        $this->shipment($retried, 'cancelled', 1);
        $this->shipment($retried, 'failed', 2);

        $attention = app(OrderAttention::class);
        $this->assertSame([], $attention->forOrder($fresh), 'a young request is not a problem yet');
        $this->assertSame([OrderAttention::VOUCHER_REQUESTING_STALE], $attention->forOrder($stale));
        $this->assertSame([], $attention->forOrder($recovered), 'the latest attempt is created: the old failure is history');
        $this->assertSame([OrderAttention::VOUCHER_FAILED], $attention->forOrder($retried), 'the latest attempt failed');
    }

    public function test_a_closed_office_is_a_reason_only_before_shipping(): void
    {
        DB::table('shipping_pickup_points')->insert([
            ['carrier_code' => 'boxnow', 'external_ref' => '5365', 'kind' => 'locker', 'name' => 'Closed', 'settlement_name' => 'Sofia', 'address_line' => 'x', 'is_active' => 0],
            ['carrier_code' => 'boxnow', 'external_ref' => '7777', 'kind' => 'locker', 'name' => 'Open', 'settlement_name' => 'Sofia', 'address_line' => 'x', 'is_active' => 1],
        ]);
        $ids = [];

        foreach (['placed' => '5365', 'confirmed' => '5365', 'shipped' => '5365', 'delivered' => '5365', 'cancelled' => '5365', 'open' => '7777'] as $status => $ref) {
            $ids[$status] = $this->order('boxnow', OrderStatus::tryFrom($status) ?? OrderStatus::CONFIRMED);
            $this->deliverToPickupPoint($ids[$status], reference: $ref);
            DB::table('order_pickup_points')->insert([
                'order_id' => $ids[$status], 'point_id' => null, 'carrier_code' => 'boxnow', 'external_ref' => $ref, 'kind' => 'locker',
                'name' => 'n', 'address_line' => 'a', 'settlement_name' => 'Sofia', 'postcode' => '1000', 'created_at' => now(),
            ]);
        }

        $attention = app(OrderAttention::class);
        $this->assertSame([OrderAttention::OFFICE_CLOSED], $attention->forOrder($ids['placed']));
        $this->assertSame([OrderAttention::OFFICE_CLOSED], $attention->forOrder($ids['confirmed']));
        foreach (['shipped', 'delivered', 'cancelled', 'open'] as $key) {
            $this->assertSame([], $attention->forOrder($ids[$key]), $key);
        }
    }

    public function test_every_reason_has_a_text_in_both_languages(): void
    {
        foreach (OrderAttention::REASONS as $reason) {
            foreach (['bg', 'en'] as $locale) {
                $text = (string) __('orders.attention.'.$reason, [], $locale);
                $this->assertNotSame('orders.attention.'.$reason, $text, "$reason [$locale]");
                $this->assertDoesNotMatchRegularExpression('/\.$/', $text, 'no final period');
            }
        }
    }

    public function test_the_attention_filter_keeps_only_orders_with_a_reason_and_the_list_costs_no_extra_query_per_row(): void
    {
        $bad = $this->order('boxnow');
        $this->shipment($bad, 'failed');
        $good = $this->order('boxnow');
        $this->shipment($good, 'created');

        $page = Livewire::test(ListOrders::class)->filterTable('attention', true);
        $page->assertCanSeeTableRecords([OrderModel::find($bad)])->assertCanNotSeeTableRecords([OrderModel::find($good)]);

        $count = function (int $extra): int {
            for ($i = 0; $i < $extra; $i++) {
                $id = $this->order('boxnow');
                $this->shipment($id, 'unknown');
            }

            $queries = 0;
            $separate = 0;
            DB::listen(function ($query) use (&$queries, &$separate): void {
                $queries++;
                $sql = strtolower($query->sql);
                $separate += str_contains($sql, 'shipments') && ! str_contains($sql, 'from `orders`') && ! str_contains($sql, 'from "orders"') && ! str_contains($sql, 'orders.') ? 1 : 0;
            });
            Livewire::test(ListOrders::class);
            $this->assertSame(0, $separate, 'no separate query reads shipments for the page: the reasons ride in the list query');

            return $queries;
        };

        $small = $count(1);
        $large = $count(6);

        $this->assertSame($small, $large, 'the number of queries does not grow with the number of rows (no N+1)');
    }

    public function test_the_order_page_shows_the_reasons_as_one_line_and_nothing_for_an_order_without_one(): void
    {
        $bad = $this->order('boxnow');
        $this->shipment($bad, 'unknown');
        $fine = $this->order('boxnow');

        Livewire::test(ViewOrder::class, ['record' => $bad])->assertSee(__('orders.attention.voucher_unknown'));
        Livewire::test(ViewOrder::class, ['record' => $fine])->assertDontSee(__('orders.attention.voucher_unknown'))->assertDontSee('data-order-attention', false);
    }
}
