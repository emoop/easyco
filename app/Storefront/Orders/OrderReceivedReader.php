<?php

namespace App\Storefront\Orders;

use App\Mail\BankTransferDetails;
use App\Mail\Iban;
use App\Orders\AmountDue;
use App\Orders\OrderPayments;
use App\Orders\PaymentMethodRules;
use App\Services\OrderCurrentLinesResolver;
use App\Services\PriceDisplayFormatter;
use App\Settings\Contracts\SiteSettingsRepository;
use App\Settings\CountryNames;
use App\Settings\StoreLocale;
use App\Settings\StoreTimezone;
use EasyCo\Order\Contracts\OrderRepository;
use EasyCo\Order\Enums\OrderDeliveryType;
use EasyCo\Order\Enums\OrderStatus;
use EasyCo\Order\Order;
use EasyCo\Payment\Contracts\PaymentRepository;
use EasyCo\Pricing\Money;
use Illuminate\Support\Facades\DB;

/**
 * What the order-received page shows, read through the repositories and the shared formatters; it writes nothing and changes
 * no domain. The order number IS the order id (the confirmation email calls it that too). Every text is RAW plain text (the
 * view escapes), every amount is already formatted by PriceDisplayFormatter, and the dates are in the store's time zone.
 *
 * Returns null for anything that is not an order id of an existing order: the controller turns that into the storefront 404.
 *
 * SEC-4b (owner decision): the signed link lives 30 days, but the page shows the order's PERSONAL data (name, e-mail, phone,
 * address or point, note, lines, amounts) only within FULL_DETAILS_SECONDS (one hour) of placement — the time the buyer is
 * looking at it. After that the same link answers only the number (forPage(): `full` false, `order` = ['number' => …]), so
 * a link found later on a shared device, in a history or a forwarded mail tells nothing about the buyer.
 * SEC-4b.1 (owner decision 2026-12-10): the limited answer keeps the BANK-TRANSFER block (`bank`), so a buyer who comes
 * back later can still pay — only while it is still owed: the order's current payment (OrderPayments) is a bank transfer
 * with an amount due (AmountDue), bank settings filled in. The block is bank() itself (the full page's own rows: holder,
 * bank, IBAN, BIC, the reference = the order number, the amount due), nothing else of the order. The owner of an
 * account still sees everything in the account (AccountOrderReader); the confirmation mail carries the details too.
 *
 * The bank block comes from `payment.bank_transfer.*` through BankTransferDetails: the SAME source and wording as the order
 * confirmation email (mail-design.md §6.1.1), omitted while those settings are empty and while nothing is due (AmountDue:
 * received, cancelled, refunded, failed, or never answered).
 *
 * THE LINES are the order's current ones (OrderCurrentLinesResolver): what an edit replaced is not listed, a returned line
 * stays with the quantity it was sold with.
 *
 * Query cost: the order, its current lines (the resolver's reads), its payments, the store settings read once (locale, time
 * zone, currency position, bank block) - fixed, independent of the number of lines.
 */
final class OrderReceivedReader
{
    public function __construct(
        private readonly OrderRepository $orders,
        private readonly OrderCurrentLinesResolver $currentLines,
        private readonly PaymentRepository $payments,
        private readonly PriceDisplayFormatter $prices,
        private readonly StoreTimezone $timezone,
        private readonly StoreLocale $locale,
        private readonly SiteSettingsRepository $settings,
    ) {
    }

    /** SEC-4b: how long after placement the page shows the whole order (inclusive): one hour. */
    public const FULL_DETAILS_SECONDS = 3600;

    /**
     * What the page shows NOW: the whole order (find()'s answer) within FULL_DETAILS_SECONDS of placement, otherwise the
     * number only plus, while it is still owed, the bank-transfer block (limitedBank()). Null exactly when find() is null.
     * One order read either way; the limited answer reads the payment once, the same read find() makes.
     *
     * @return array{full: true, order: array<string, mixed>}|array{full: false, order: array{number: string}, bank: ?array{rows: list<array{0: string, 1: string}>, deadline_days: ?int, instructions: ?string}}|null
     */
    public function forPage(string $orderNumber, \DateTimeInterface $now): ?array
    {
        $order = $this->order($orderNumber);

        if ($order === null) {
            return null;
        }

        if ($now->getTimestamp() - $order->placedAt()->getTimestamp() > self::FULL_DETAILS_SECONDS) {
            return ['full' => false, 'order' => ['number' => (string) $order->id()], 'bank' => $this->limitedBank($order)];
        }

        return ['full' => true, 'order' => $this->details($order)];
    }

    /**
     * @return array{
     *   number: string, email: string, first_name: string, placed_at: string,
     *   lines: list<array{name: string, label: string, quantity: int, total: string, unit: ?string}>,
     *   shipping: ?array{name: string, courier: ?string, price: string, free: bool},
     *   subtotal: string, discount: ?array{code: ?string, amount: string}, total: string,
     *   destination: array{kind: string, pickup_kind: ?string, lines: list<string>},
     *   note: ?string,
     *   delivery_notice_email: ?string,
     *   payment: array{method: string, bank: ?array{rows: list<array{0: string, 1: string}>, deadline_days: ?int, instructions: ?string}, cash_on_delivery_due: ?string}
     * }|null
     */
    public function find(string $orderNumber): ?array
    {
        $order = $this->order($orderNumber);

        return $order === null ? null : $this->details($order);
    }

    private function order(string $orderNumber): ?Order
    {
        if (preg_match('/^[1-9][0-9]{0,18}$/D', $orderNumber) !== 1) {
            return null;
        }

        return $this->orders->findById($orderNumber);
    }

    /** @return array<string, mixed> find()'s answer for an order already read */
    private function details(Order $order): array
    {
        $locale = $this->locale->current();
        $payments = $this->payments->findByOrderId((string) $order->id());
        $current = OrderPayments::current($payments);
        $due = AmountDue::of($order->status(), $current);
        $method = OrderPayments::named($payments)?->method() ?? '';

        return [
            'number' => (string) $order->id(),
            'email' => $order->email(),
            'first_name' => $order->recipientFirstName(),
            'placed_at' => $order->placedAt()->setTimezone($this->timezone->zone())->format($locale === 'bg' ? 'd.m.Y H:i' : 'Y-m-d H:i'),
            'lines' => $this->lines($order),
            'shipping' => $order->shippingMethodName() === null ? null : [
                'name' => $order->shippingMethodName(),
                'courier' => $order->shippingCourier() === '' ? null : $order->shippingCourier(),
                'price' => $this->money($order->shipping()),
                'free' => $order->shipping()->isZero(),
            ],
            'subtotal' => $this->money($order->subtotal()),
            'discount' => $order->discount()->isPositive() ? ['code' => $order->appliedPromotionCode(), 'amount' => $this->money($order->discount())] : null,
            'total' => $this->money($order->total()),
            'destination' => $this->destination($order, $locale),
            'note' => $this->customerNote($order),
            // ACC-3c: where the delivery mails ALSO go (the buyer always gets them); NULL when none. The page is personal and private, never cacheable.
            'delivery_notice_email' => $order->recipientEmail(),
            'payment' => [
                'method' => $method,
                'bank' => $due !== null && app(PaymentMethodRules::class)->recordsBankReceipts($method) ? $this->bank($order, $due) : null,
                'cash_on_delivery_due' => $due !== null && app(PaymentMethodRules::class)->collectedOnDelivery($method) ? $this->money($due) : null,
            ],
        ];
    }

    private function money(Money $money): string
    {
        return $this->prices->format($money->decimalValue(), $money->currency());
    }

    /**
     * The customer's own note (checkout RN-1) as one text, one line per line they typed (each line trimmed, blank ones dropped), for the
     * page's own note block; null when there is none. RAW text: the page escapes it and keeps the line breaks with CSS, never markup.
     */
    private function customerNote(Order $order): ?string
    {
        if ($order->customerNote() === null) {
            return null;
        }

        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', $order->customerNote()) ?: []), static fn (string $line): bool => $line !== ''));

        return $lines === [] ? null : implode("\n", $lines);
    }

    /** @return list<array{name: string, label: string, quantity: int, total: string, unit: ?string}> */
    private function lines(Order $order): array
    {
        $lines = [];

        foreach ($this->currentLines->resolveRows($order) as ['row' => $row]) {
            $quantity = (int) $row->quantity;
            $unit = $row->final_unit_price_minor === null ? null : Money::fromMinorUnits((int) $row->final_unit_price_minor, $row->final_unit_price_currency);

            $lines[] = [
                'name' => (string) $row->product_name,
                'label' => $this->label($row->sold_attributes),
                'quantity' => $quantity,
                'total' => $this->money($unit === null ? Money::fromMinorUnits((int) $row->amount_minor, $row->amount_currency) : $unit->multiply($quantity)),
                'unit' => $unit === null ? null : $this->money($unit),
            ];
        }

        return $lines;
    }

    /** @param ?string $soldAttributes the line's snapshot as the database holds it (JSON) */
    private function label(?string $soldAttributes): string
    {
        $values = [];

        foreach (json_decode($soldAttributes ?? '[]', true) ?: [] as $attribute) {
            $values[] = $attribute['value'];
        }

        return implode(' / ', $values);
    }

    /** @return array{kind: string, pickup_kind: ?string, lines: list<string>} */
    private function destination(Order $order, string $locale): array
    {
        if ($order->deliveryType() === OrderDeliveryType::PICKUP_POINT) {
            // The kind the customer chose (office | locker; null for an order placed before it was asked, and for any address).
            return ['kind' => 'pickup_point', 'pickup_kind' => $order->pickupPointKind(), 'lines' => array_values(array_filter([
                // WHO receives it: the full name (the greeting above the page uses the first name only).
                $order->recipientFullName(),
                $order->pickupPointName(),
                $order->pickupPointAddress(),
                // COUR-2a: «settlement postcode» from the snapshot of a point chosen from the courier's list (none for a typed one)
                trim(($order->settlement() ?? '').' '.((string) DB::table('order_pickup_points')->where('order_id', $order->id())->value('postcode'))),
            ], static fn (?string $part): bool => $part !== null && trim($part) !== ''))];
        }

        $country = $order->country();
        $countryName = $country === null ? null : (CountryNames::forLocale($locale)[$country] ?? $country);

        return ['kind' => 'address', 'pickup_kind' => null, 'lines' => array_values(array_filter([
            $order->recipientFullName(),
            $order->addressLine1(),
            $order->addressLine2(),
            // ORD-PC: «city postcode» (the postcode tells apart the settlements that share a name)
            trim(($order->city() ?? '').' '.($order->postalCode() ?? '')),
            // The region (checkout RN-1), after the postal code and city; nothing at all when the order has none.
            $order->region(),
            $countryName,
        ], static fn (?string $part): bool => $part !== null && trim($part) !== ''))];
    }

    /**
     * SEC-4b.1: the bank block of the limited page, or null. Only money still owed by bank transfer: the current payment's
     * method is bank_transfer and something is due (AmountDue), the order not cancelled; bank() then returns null for empty
     * bank settings, as on the full page.
     */
    private function limitedBank(Order $order): ?array
    {
        if ($order->status() === OrderStatus::CANCELLED) {
            return null;
        }

        $current = OrderPayments::current($this->payments->findByOrderId((string) $order->id()));
        $due = AmountDue::of($order->status(), $current);

        return $due !== null && app(PaymentMethodRules::class)->recordsBankReceipts($current->method()) ? $this->bank($order, $due) : null;
    }

    /** @return array{rows: list<array{0: string, 1: string}>, deadline_days: ?int, instructions: ?string}|null */
    private function bank(Order $order, Money $due): ?array
    {
        $bank = BankTransferDetails::fromSettings($this->settings);

        if ($bank->isEmpty()) {
            return null;
        }

        $locale = $this->locale->current();
        $t = static fn (string $key, array $replace = []): string => (string) __('mail.bank_transfer.'.$key, $replace, $locale);
        $rows = [];

        foreach ([['holder', $bank->accountHolder], ['bank', $bank->bankName], ['iban', $bank->iban === null ? null : Iban::format($bank->iban)], ['bic', $bank->bic]] as [$label, $value]) {
            if ($value !== null) {
                $rows[] = [$t($label), $value];
            }
        }

        $rows[] = [$t('reason'), $t('reason_value', ['number' => (string) $order->id()])];
        $rows[] = [$t('amount'), $this->money($due)];

        return ['rows' => $rows, 'deadline_days' => $bank->deadlineDays, 'instructions' => $bank->instructions];
    }
}
