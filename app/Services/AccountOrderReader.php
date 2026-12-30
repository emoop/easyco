<?php

namespace App\Services;

use App\Couriers\TrackingLinks;
use App\Settings\StoreLocale;
use App\Storefront\Orders\OrderReceivedReader;
use EasyCo\Account\Persistence\Eloquent\AccountModel;
use EasyCo\Order\Persistence\Eloquent\OrderModel;
use EasyCo\Pricing\Money;

/**
 * ACC-2: what a customer sees of HER OWN orders. The list is read from `orders` (one page query + one count + the current lines of the whole page, read at once: constant in
 * the number of orders). The detail is built on the SAME reader as the order-received page and the confirmation mail (OrderReceivedReader: lines, totals,
 * discount, shipping, destination, payment instructions, the customer's note), plus the few facts that page does not carry (status, unit prices, the tracking number).
 *
 * NEVER in an answer: staff notes, the history / audit trail, block / fraud flags, IP, user agent, cost prices or profit, internal ids other than the order `number`.
 * Every query filters by the account: another account's order, a guest order and a number that does not exist are the same «not found» (null).
 */
final class AccountOrderReader
{
    public const PER_PAGE = 20;

    public function __construct(
        private readonly OrderReceivedReader $received,
        private readonly OrderCurrentLinesResolver $currentLines,
        private readonly PriceDisplayFormatter $prices,
        private readonly StoreLocale $locale,
        private readonly TrackingLinks $trackingLinks,
    ) {
    }

    /** @return array{data: list<array<string, mixed>>, meta: array<string, int>} */
    public function list(AccountModel $account, int $page): array
    {
        $paginator = OrderModel::query()
            ->where('account_id', $account->getKey())
            ->orderByDesc('placed_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['id', 'status', 'placed_at', 'currency', 'total_minor', 'transaction_id'], 'page', max(1, $page));

        $lines = $this->currentLines->resolveRowsForOrders($paginator->getCollection()->pluck('transaction_id', 'id')->all());

        $data = $paginator->getCollection()->map(fn (OrderModel $order): array => [
            'number' => (string) $order->id,
            'placed_at' => $order->placed_at->toIso8601String(),
            'status' => (string) $order->status,
            'status_label' => $this->statusLabel((string) $order->status),
            'total' => $this->money((int) $order->total_minor, (string) $order->currency),
            'total_minor' => (int) $order->total_minor,
            'currency' => (string) $order->currency,
            'items_count' => array_sum(array_map(static fn (array $entry): int => (int) $entry['row']->quantity, $lines[$order->id])),
        ])->values()->all();

        return ['data' => $data, 'meta' => [
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
        ]];
    }

    /** @return array<string, mixed>|null null = not found (not hers, a guest order, unknown) */
    public function detail(AccountModel $account, string $number): ?array
    {
        if (preg_match('/^[1-9][0-9]{0,18}$/D', $number) !== 1) {
            return null;
        }

        $row = OrderModel::query()
            ->where('account_id', $account->getKey())
            ->whereKey($number)
            ->first(['id', 'status', 'placed_at', 'currency', 'total_minor', 'tracking_number', 'shipping_courier', 'carrier_code']);

        $shown = $row === null ? null : $this->received->find($number);

        if ($row === null || $shown === null) {
            return null;
        }

        $lines = [];

        foreach ($shown['lines'] as $line) {
            $lines[] = [
                'name' => $line['name'],
                'attributes' => $line['label'],
                'quantity' => $line['quantity'],
                'unit_price' => $line['unit'],
                'line_total' => $line['total'],
            ];
        }

        $method = $shown['payment']['method'];
        $methodLabel = (string) __('storefront.payment_methods.'.$method, [], $this->locale->current());

        return [
            'number' => $shown['number'],
            'placed_at' => $row->placed_at->toIso8601String(),
            'status' => (string) $row->status,
            'status_label' => $this->statusLabel((string) $row->status),
            'currency' => (string) $row->currency,
            'total_minor' => (int) $row->total_minor,
            'lines' => $lines,
            'totals' => [
                'subtotal' => $shown['subtotal'],
                'discount' => $shown['discount'],
                'shipping' => $shown['shipping'],
                'total' => $shown['total'],
            ],
            'delivery' => ['method' => $shown['shipping']['name'] ?? null] + $shown['destination'],
            'payment' => [
                'method' => $method,
                'method_label' => $methodLabel === 'storefront.payment_methods.'.$method ? $method : $methodLabel,
                'bank' => $shown['payment']['bank'],
                'cash_on_delivery_due' => $shown['payment']['cash_on_delivery_due'],
            ],
            // COUR-3a.1: `url` only when the order's courier has a confirmed public tracking page (an https address); the key is absent otherwise
            'tracking' => filled($row->tracking_number) ? ['number' => (string) $row->tracking_number, 'courier' => filled($row->shipping_courier) ? (string) $row->shipping_courier : null] + $this->trackingUrl($row) : null,
            'note' => $shown['note'],
            'delivery_notice_email' => $shown['delivery_notice_email'],
        ];
    }

    /** @return array{url?: string} */
    private function trackingUrl(OrderModel $row): array
    {
        $url = $this->trackingLinks->url($row->carrier_code, (string) $row->tracking_number);

        return $url === null ? [] : ['url' => $url];
    }

    private function money(int $minor, string $currency): string
    {
        $money = Money::fromMinorUnits($minor, $currency);

        return $this->prices->format($money->decimalValue(), $money->currency());
    }

    private function statusLabel(string $status): string
    {
        $key = 'orders.status_options.'.$status;
        $label = (string) __($key, [], $this->locale->current());

        return $label === $key ? $status : $label;
    }
}
