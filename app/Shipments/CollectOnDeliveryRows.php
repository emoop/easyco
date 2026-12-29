<?php

namespace App\Shipments;

use App\Services\OrderCurrentLinesResolver;
use EasyCo\OperationalSales\Enums\SaleLineType;
use EasyCo\Order\Order;
use EasyCo\Pricing\Money;
use Illuminate\Support\Facades\DB;

/**
 * module_api 1.11: the rows behind the amount to collect on delivery, for a courier that lists what the money is for. Read only.
 *
 * The amount is CollectOnDelivery's; the rows only explain it, and their sum IS that amount or there are no rows. Nothing is priced, discounted or split again:
 *
 * - goods: the order's current lines (OrderCurrentLinesResolver, so an edit's replacement lines), each with the net paid amount stored on it. A line returned in
 *   full is left out; a partly returned one has the units left and its net paid amount less the shares the return recorded (`default_refund_amount`).
 * - delivery: Order::shipping(), when above zero.
 *
 * COST: a constant number of queries whatever the number of lines (one more when the order has returned units).
 */
final class CollectOnDeliveryRows
{
    public function __construct(
        private readonly CollectOnDelivery $collect,
        private readonly OrderCurrentLinesResolver $currentLines,
    ) {}

    /**
     * @return list<CollectOnDeliveryRow>|null null for a prepaid order
     *
     * @throws ShipmentRefusedException `cod_state_unclear` (CollectOnDelivery's); `cod_rows_mismatch`: the rows do not add up to the amount, or a line cannot be
     *                                  stated (no stored name or net paid amount, another currency, partly edited away)
     */
    public function forOrder(Order $order): ?array
    {
        $amount = $this->collect->minor((string) $order->id());

        if ($amount === null) {
            return null;
        }

        $rows = $this->goods($order);
        $shipping = $order->shipping();

        if ($shipping->isPositive()) {
            $rows[] = new CollectOnDeliveryRow(CollectOnDeliveryRowKind::DELIVERY, null, 1, $shipping->minorValue());
        }

        $sum = Money::zero($order->currency());

        foreach ($rows as $row) {
            $sum = $sum->add(Money::fromMinorUnits($row->totalMinor, $order->currency()->code()));
        }

        if ($sum->minorValue() !== $amount) {
            throw $this->mismatch();
        }

        return $rows;
    }

    /** @return list<CollectOnDeliveryRow> */
    private function goods(Order $order): array
    {
        $lines = $this->currentLines->resolveRows($order);
        $returnedShares = $this->returnedShares($lines);
        $rows = [];

        foreach ($lines as ['row' => $line, 'returned' => $returned, 'editedAway' => $editedAway]) {
            $quantity = (int) $line->quantity - $returned;

            if ($quantity <= 0) {
                continue;
            }

            $name = trim((string) $line->product_name);

            // an edit reverses a line in full: a part of one is an anomaly, and no amount of it is stored
            if ($editedAway > 0 || $name === '' || $line->net_paid_amount_minor === null || $line->net_paid_amount_currency !== $order->currency()->code()) {
                throw $this->mismatch();
            }

            $rows[] = new CollectOnDeliveryRow(CollectOnDeliveryRowKind::GOODS, $name, $quantity, (int) $line->net_paid_amount_minor - ($returnedShares[(string) $line->id] ?? 0));
        }

        return $rows;
    }

    /**
     * The shares of each line's net paid amount that its returns recorded, in one read; none is asked while nothing is returned.
     *
     * @param  array<int, array{row: object, returned: int, editedAway: int}>  $lines
     * @return array<string, int> line id => minor units
     */
    private function returnedShares(array $lines): array
    {
        $ids = [];

        foreach ($lines as $line) {
            if ($line['returned'] > 0) {
                $ids[] = $line['row']->id;
            }
        }

        if ($ids === []) {
            return [];
        }

        return DB::table('operational_sales_sale_lines')
            ->whereIn('originating_sale_line_id', $ids)
            ->where('type', SaleLineType::REFUND->value)
            ->whereNull('deleted_at')
            ->groupBy('originating_sale_line_id')
            ->selectRaw('originating_sale_line_id, SUM(default_refund_amount_minor) AS share')
            ->pluck('share', 'originating_sale_line_id')
            ->mapWithKeys(static fn (mixed $share, mixed $id): array => [(string) $id => (int) $share])
            ->all();
    }

    private function mismatch(): ShipmentRefusedException
    {
        return new ShipmentRefusedException(ShipmentResult::REFUSAL_COD_ROWS_MISMATCH);
    }
}
