<?php

namespace App\Orders;

use App\Couriers\PickupPointMatch;
use App\Shipments\ShipmentService;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * COUR-3a.6 part F (courier-integration-design.md §15.16): why an ORDER «Изисква внимание». A closed list of reason codes, computed in SQL so that the
 * orders list gets them in the SAME query that loads the page (no extra query, no N+1), the «Изисква внимание» filter uses the same conditions, and the order
 * page asks the same rules for one order.
 *
 * THIS IS NOT App\NeedsAttention (the page of money that waits for someone: owed refunds, receipt mismatches, unfinished payment steps). That page is a list
 * of sources per kind of fact; this is a per-order flag on the orders list. They share a name, not a mechanism.
 *
 * THE REASONS (each reads the order's LATEST shipment, the one with the highest attempt, and the order's status):
 *   voucher_failed            the latest voucher is `failed` and the order is still `confirmed` (nobody has made a new one);
 *   voucher_unknown           the latest voucher is `unknown` (we do not know whether the courier made it); order `confirmed` or `shipped`;
 *   voucher_requesting_stale  the latest voucher is still `requesting` after ShipmentService::REQUESTING_STALE_AFTER_SECONDS; `confirmed` or `shipped`;
 *   voucher_cancel_unconfirmed the latest voucher is `cancel_requested` (the courier's answer to a cancel never came); `confirmed` or `shipped`;
 *   office_closed             the pickup point the customer chose is now inactive in the point data the office sync keeps
 *                             (`shipping_pickup_points.is_active`, matched by courier + the courier's own reference); only for an order not yet shipped
 *                             (`placed` or `confirmed`) and only while the order's point row still matches its delivery (App\Couriers\PickupPointMatch).
 * An order that is delivered, cancelled or refunded never carries a reason (its voucher stays `created` until webhooks exist, and that is expected).
 */
final class OrderAttention
{
    public const VOUCHER_FAILED = 'voucher_failed';

    public const VOUCHER_UNKNOWN = 'voucher_unknown';

    public const VOUCHER_REQUESTING_STALE = 'voucher_requesting_stale';

    public const VOUCHER_CANCEL_UNCONFIRMED = 'voucher_cancel_unconfirmed';

    public const OFFICE_CLOSED = 'office_closed';

    public const REASONS = [
        self::VOUCHER_FAILED,
        self::VOUCHER_UNKNOWN,
        self::VOUCHER_REQUESTING_STALE,
        self::VOUCHER_CANCEL_UNCONFIRMED,
        self::OFFICE_CLOSED,
    ];

    /** The column alias a reason has in a list query. */
    public static function alias(string $reason): string
    {
        return 'attention_'.$reason;
    }

    /** The text of a reason, bg or en by the admin's locale. */
    public static function label(string $reason): string
    {
        return (string) __('orders.attention.'.$reason);
    }

    /**
     * The SQL boolean expression of each reason, over the `orders` table of the query it is added to. Only constants and a formatted timestamp are in it.
     *
     * @return array<string, string>
     */
    public static function conditions(): array
    {
        $stale = now()->subSeconds(ShipmentService::REQUESTING_STALE_AFTER_SECONDS)->format('Y-m-d H:i:s');
        $latest = static fn (string $states): string => "EXISTS (SELECT 1 FROM shipments att_s WHERE att_s.order_id = orders.id AND att_s.state IN ({$states}) "
            .'AND att_s.attempt = (SELECT MAX(att_m.attempt) FROM shipments att_m WHERE att_m.order_id = orders.id)';
        $sent = "orders.status IN ('confirmed', 'shipped')";

        return [
            self::VOUCHER_FAILED => "(orders.status = 'confirmed' AND ".$latest("'failed'").'))',
            self::VOUCHER_UNKNOWN => "({$sent} AND ".$latest("'unknown'").'))',
            self::VOUCHER_REQUESTING_STALE => "({$sent} AND ".$latest("'requesting'")." AND COALESCE(att_s.updated_at, att_s.created_at) < '{$stale}'))",
            self::VOUCHER_CANCEL_UNCONFIRMED => "({$sent} AND ".$latest("'cancel_requested'").'))',
            self::OFFICE_CLOSED => "(orders.status IN ('placed', 'confirmed') AND EXISTS (SELECT 1 FROM order_pickup_points att_o JOIN shipping_pickup_points att_p "
                .'ON att_p.carrier_code = att_o.carrier_code AND att_p.external_ref = att_o.external_ref WHERE att_o.order_id = orders.id AND att_p.is_active = 0 '
                .'AND '.PickupPointMatch::sql('orders', 'att_o').'))',
        ];
    }

    /** Adds one 0/1 column per reason to a list query, so the page's reasons arrive with its rows. */
    public static function addSelects(EloquentBuilder|QueryBuilder $query): void
    {
        $query->addSelect('orders.*');

        foreach (self::conditions() as $reason => $sql) {
            $query->selectRaw("CASE WHEN {$sql} THEN 1 ELSE 0 END AS ".self::alias($reason));
        }
    }

    /** Keeps only the orders that have at least one reason. */
    public static function applyFilter(EloquentBuilder|QueryBuilder $query): void
    {
        $query->whereRaw('('.implode(' OR ', self::conditions()).')');
    }

    /**
     * The reasons found on a row that was loaded with addSelects(), in the fixed order of REASONS.
     *
     * @return list<string>
     */
    public static function fromRow(object $row): array
    {
        $found = [];

        foreach (self::REASONS as $reason) {
            if ((int) ($row->{self::alias($reason)} ?? 0) === 1) {
                $found[] = $reason;
            }
        }

        return $found;
    }

    /**
     * The reasons of ONE order (the order page's line): the same conditions, one small query.
     *
     * @return list<string>
     */
    public function forOrder(string $orderId): array
    {
        $query = DB::table('orders')->where('orders.id', $orderId);
        self::addSelects($query);
        $row = $query->first();

        return $row === null ? [] : self::fromRow($row);
    }
}
