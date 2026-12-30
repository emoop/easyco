<?php

namespace Tests\Unit\Architecture;

use App\Orders\AmountDue;
use App\Orders\OrderPayments;
use Tests\TestCase;

/**
 * validation-architecture.md §3: which of an order's payment rows is current is App\Orders\OrderPayments' answer, what the
 * customer is shown as owed is App\Orders\AmountDue's. A file that reads the rows is listed here with why it may; a new one
 * has to use a door, or say why not.
 */
class OrderPaymentsDoorTest extends TestCase
{
    use ValueDoorSources;

    /** Every file that calls findByOrderId() on a payment repository. */
    private const READS_THE_ROWS = [
        'app/Filament/Resources/OrderResource/DeliveryChangeDialog.php' => 'the preview: OrderPayments::open()/current() and OrderDeliveryBalance::settledPayment()',
        'app/Mail/OrderConfirmationContent.php' => 'OrderPayments::named()/current() and AmountDue',
        'app/Orders/OrderDeliveryBalance.php' => 'OrderPayments::settled()',
        'app/Services/CheckoutOrchestrator.php' => 'OrderPayments::current()',
        'app/Services/DeliveryChange/OrderDeliveryChanger.php' => 'all rows for the receipt reconciliation; the settled and the pending one through the doors',
        'app/Services/OrderAdminReader.php' => 'all rows for the order page; the current one is OrderPayments::current()',
        'app/Services/OrderEditor.php' => 'whether ANY row is settled: a gate on money, not a choice of a row',
        'app/Services/OrderPaymentConfirmer.php' => 'refuses a second settlement: looks at every row',
        'app/Services/OrderRefunder.php' => 'OrderPayments::open() and its own settled lookup over all rows',
        'app/Services/OrderRefundsReader.php' => 'sums what was settled over all rows',
        'app/Services/OrderStatusChanger.php' => 'receipt reconciliation and the shipping rule over all rows; delivery uses OrderPayments::open()',
        'app/Services/ProviderPaymentRecorder.php' => "the payment a session was opened for, by its id; whether ANY row is settled",
        'app/Services/RefundFormReader.php' => "the refunder's own filters",
        'app/Shipments/ShipmentRequestAssembler.php' => 'what a waybill collects: its own refusals (more or fewer than one open row is refused, never chosen)',
        'app/Storefront/Orders/OrderReceivedReader.php' => 'OrderPayments and AmountDue',
    ];

    /** Every file in app/ that names the payments table in a query. */
    private const QUERIES_THE_TABLE = [
        'app/NeedsAttention/PaymentStepUnfinishedSource.php' => 'a list of rows that need attention, not «the order\'s payment»',
        'app/NeedsAttention/ReceiptMismatchSource.php' => 'a list of rows that need attention, not «the order\'s payment»',
        'app/Privacy/OrderAnonymiser.php' => 'erases personal text on every row of an order',
        'app/Services/OrderAdminReader.php' => "the SQL twin of OrderPayments, the only one",
    ];

    /** The one file that may take an element out of a filtered copy of the rows. */
    private const TAKES_AN_ELEMENT = ['app/Shipments/ShipmentRequestAssembler.php'];

    /** A call on anything that is not one of the other repositories with a method of the same name. */
    private const CALLS = '/(?<!promotionRedemptions)(?<!shipments)->\s*findByOrderId\s*\(/';

    private const TABLE = '/(?:\btable|\bfrom|[jJ]oin)\s*\(\s*[\'"]payments(?:\s+as\s+\w+)?[\'"]/';

    private const BY_ATTEMPT_TIME = '/orderBy(?:Desc|Raw)?\s*\(\s*[\'"][^\'"]*attempted_at|ORDER\s+BY\s+[^\'";]*attempted_at|->(?:sortBy|sortByDesc|latest|oldest)\s*\(\s*[\'"]attempted_at/i';

    public function test_the_doors_exist(): void
    {
        $this->assertTrue(class_exists(OrderPayments::class));
        $this->assertTrue(class_exists(AmountDue::class));
    }

    public function test_the_files_that_read_an_orders_payment_rows_are_listed(): void
    {
        $this->assertSame(array_keys(self::READS_THE_ROWS), array_keys($this->doorHits(fn (string $source): array => $this->hits(self::CALLS, $source))));
    }

    public function test_the_files_in_app_that_query_the_payments_table_are_listed(): void
    {
        $found = array_keys($this->doorHits(fn (string $source): array => $this->hits(self::TABLE, $source)));
        $found = array_values(array_filter($found, static fn (string $path): bool => str_starts_with($path, 'app/')));

        $this->assertSame(array_keys(self::QUERIES_THE_TABLE), $found);
    }

    public function test_nobody_takes_a_payment_by_its_place_in_the_list(): void
    {
        $this->assertSame(self::TAKES_AN_ELEMENT, array_keys($this->doorHits(fn (string $source): array => $this->indexed($source))));
    }

    public function test_nobody_orders_payments_by_the_attempt_time(): void
    {
        $this->assertSame([], array_keys($this->doorHits(fn (string $source): array => $this->hits(self::BY_ATTEMPT_TIME, $source))));
    }

    public function test_the_scanner_finds_what_it_refuses_and_nothing_else(): void
    {
        $this->assertCount(2, $this->hits(self::CALLS, '$this->payments->findByOrderId($id); app(PaymentRepository::class)->findByOrderId($id);'));
        $this->assertSame([], $this->hits(self::CALLS, '$this->shipments->findByOrderId($id); $this->promotionRedemptions->findByOrderId($id); function findByOrderId(string $id);'));

        $this->assertCount(3, $this->hits(self::TABLE, "DB::table('payments'); ->join('payments as payment', \$on); ->from('payments')"));
        $this->assertSame([], $this->hits(self::TABLE, "DB::table('payment_refunds'); __('orders.sections.payments')"));

        $this->assertCount(1, $this->indexed('$x = $this->payments->findByOrderId($id)[0] ?? null;'));
        $this->assertSame([], $this->indexed('$all = $this->shipments->findByOrderId($id); $all[0];'));
        $this->assertCount(1, $this->indexed('$all = $this->payments->findByOrderId((string) $order->id()); return $all[0];'));
        $this->assertCount(1, $this->indexed('$all = $r->findByOrderId($id); $open = array_values(array_filter($all, $f)); $open[0]->method();'));
        $this->assertCount(1, $this->indexed('$all = $r->findByOrderId($id); $one = reset($all);'));
        $this->assertSame([], $this->indexed('$all = $r->findByOrderId($id); $open = OrderPayments::open($all); $open[0]; OrderPayments::current($all); foreach ($all as $p) {} $rows[0];'));

        $this->assertCount(3, $this->hits(self::BY_ATTEMPT_TIME, "->orderByDesc('payments.attempted_at') ->orderByRaw('attempted_at desc') 'SELECT 1 ORDER BY attempted_at'"));
        $this->assertSame([], $this->hits(self::BY_ATTEMPT_TIME, "->orderByDesc('payments.id') ->whereNull('attempted_at')"));
    }

    /**
     * An element of the list taken by its place: straight off the call, or out of a variable that holds the list (or a
     * filtered, reversed or cut copy of it). What a door answers is not such a copy.
     *
     * @return list<array{line: int, what: string}>
     */
    private function indexed(string $source): array
    {
        // the other repositories with a method of this name are not payments
        $source = (string) preg_replace('/(promotionRedemptions|shipments)->findByOrderId/', '$1->theirs', $source);
        $call = 'findByOrderId\s*\((?:[^()]|\((?:[^()]|\([^()]*\))*\))*\)';
        $hits = $this->hits('/'.$call.'\s*\)*\s*\[/', $source);
        preg_match_all('/\$(\w+)\s*=\s*(?:array_\w+\(\s*)*(?:\$[\w>-]+|app\([^()]*\))->'.$call.'/', $source, $assigned);
        $lists = $assigned[1];

        for ($i = 0; $i < count($lists); $i++) {
            preg_match_all('/\$(\w+)\s*=\s*(?:array_\w+\(\s*)+\$'.$lists[$i].'\b/', $source, $copies);
            $lists = [...$lists, ...array_diff($copies[1], $lists)];
        }

        foreach (array_unique($lists) as $list) {
            array_push($hits, ...$this->hits('/\$'.$list.'\s*\[|(?<![:>\w])(?:reset|end|current|array_shift|array_pop)\s*\(\s*\$'.$list.'\b/', $source));
        }

        return $hits;
    }

    /** @return list<array{line: int, what: string}> */
    private function hits(string $pattern, string $source): array
    {
        preg_match_all($pattern, $source, $matches, PREG_OFFSET_CAPTURE);

        return array_map(static fn (array $m): array => ['line' => substr_count(substr($source, 0, $m[1]), "\n") + 1, 'what' => $m[0]], $matches[0]);
    }
}
