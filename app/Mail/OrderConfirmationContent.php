<?php

namespace App\Mail;

use App\Orders\AmountDue;
use App\Orders\OrderPayments;
use App\Orders\PaymentMethodRules;
use App\Services\OrderCurrentLinesResolver;
use App\Services\PriceDisplayFormatter;
use App\Settings\Contracts\SiteSettingsRepository;
use App\Settings\CountryNames;
use App\Settings\StoreTimezone;
use EasyCo\Order\Contracts\OrderRepository;
use EasyCo\Order\Enums\OrderDeliveryType;
use EasyCo\Order\Order;
use EasyCo\Payment\Contracts\PaymentRepository;
use EasyCo\Payment\Payment;
use EasyCo\Pricing\Money;
use stdClass;

/**
 * Builds the order-confirmation mail (mail-design.md §6.1) from the ORDER and its sale-line snapshot —
 * the same sources the checkout response is built from (CheckoutController::orderToArray(), shippingToArray()
 * and saleLinesToArray()) — never from live product data, so a product renamed after the sale does not
 * change what the customer is told. Nothing is re-priced: every amount is read from the order or a sale line.
 * Cost and profit columns are never read.
 *
 * Returns null when the order no longer exists (the caller marks the mail skipped).
 */
final class OrderConfirmationContent
{
    public function __construct(
        private readonly OrderRepository $orders,
        private readonly OrderCurrentLinesResolver $currentLines,
        private readonly PaymentRepository $payments,
        private readonly PriceDisplayFormatter $prices,
        private readonly StoreTimezone $timezone,
        private readonly SiteSettingsRepository $settings,
        private readonly MailTemplates $templates,
        private readonly TemplateRenderer $renderer,
        private readonly MailThumbnails $thumbnails,
    ) {
    }

    public function build(stdClass $logRow): ?RenderedMail
    {
        $order = $this->orders->findById((string) $logRow->related_id);

        if ($order === null) {
            return null;
        }

        $locale = (string) $logRow->locale;
        $payments = $this->payments->findByOrderId((string) $order->id());

        $scalars = [
            'shop_name' => $this->shopName(),
            // `customer_name` keeps its meaning: the recipient's FULL name (merchants use it in their own texts, e.g. as the payer's name).
            // The default greeting is by FIRST name (checkout form v2, D2: "Здравейте, Емил") through its own scalar.
            'customer_name' => MailHeader::clean($order->recipientFullName(), 120),
            'customer_first_name' => MailHeader::clean($order->recipientFirstName(), 120),
            'order_number' => (string) $order->id(),
            'order_date' => $order->placedAt()->setTimezone($this->timezone->zone())->format($locale === 'bg' ? 'd.m.Y H:i' : 'Y-m-d H:i'),
            'order_total' => $this->money($order->total()),
            'payment_method_label' => $this->paymentLabel(OrderPayments::named($payments), $locale),
            'support_email' => $this->supportEmail(),
        ];

        [$lines, $headCell, $inline] = $this->withPictures($this->lines($order));

        $blocks = [
            'order_lines' => MailBlocks::orderLines($lines, $locale, $headCell),
            'order_totals' => $this->totals($order, $locale),
            'delivery_summary' => $this->delivery($order, $locale),
            'payment_instructions' => $this->paymentBlock($order, OrderPayments::current($payments), $locale),
        ];

        return $this->renderer->render($this->templates->get(MailTemplates::ORDER_CONFIRMATION), $locale, $scalars, $blocks, $inline);
    }

    /**
     * MAIL-2: the product pictures of the lines (MailThumbnails: JPEG, made now if not yet, never throws). When at least one line has a picture the items table gets a picture column: a MARKER in each
     * cell now, the finished cell (an empty one of the same width for a line without a picture) put in after the sanitiser. With no picture at all there is no column and the table is what it always was.
     * The markers carry a random part, so no customer text can ever equal one.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return array{0: list<array<string, mixed>>, 1: ?string, 2: array<string, string>} the lines with their `cell` marker, the heading marker, marker => finished cell
     */
    private function withPictures(array $lines): array
    {
        $thumbs = $this->thumbnails->forVariations(array_values(array_filter(array_map(static fn (array $line): ?string => $line['variation_id'], $lines), static fn (?string $id): bool => $id !== null && $id !== '')));

        if ($thumbs === []) {
            return [$lines, null, []];
        }

        $nonce = bin2hex(random_bytes(8));
        $head = 'mt'.$nonce.'h';
        $inline = [$head => MailBlocks::thumbCell(null, '', 'th')];

        foreach ($lines as $i => $line) {
            $marker = 'mt'.$nonce.'r'.$i;
            $lines[$i]['cell'] = $marker;
            $inline[$marker] = MailBlocks::thumbCell($thumbs[(string) $line['variation_id']] ?? null, (string) $line['name']);
        }

        return [$lines, $head, $inline];
    }

    private function shopName(): string
    {
        return MailHeader::clean((string) \App\Settings\ShopName::current(), 80);
    }

    private function supportEmail(): string
    {
        $configured = MailHeader::address((string) $this->settings->get('mail.reply_to'));

        return $configured ?? (string) config('mail.from.address');
    }

    private function money(Money $money): string
    {
        return $this->prices->format($money->decimalValue(), $money->currency());
    }

    /**
     * The order's current lines (OrderCurrentLinesResolver): what an edit replaced is not listed, a returned line stays.
     *
     * @return list<array{name: string, sku: ?string, attributes: string, quantity: int, unit: ?string, total: string, variation_id: ?string}>
     */
    private function lines(Order $order): array
    {
        $lines = [];

        foreach ($this->currentLines->resolveRows($order) as ['row' => $row]) {
            $quantity = (int) $row->quantity;
            $unit = $row->final_unit_price_minor === null ? null : Money::fromMinorUnits((int) $row->final_unit_price_minor, $row->final_unit_price_currency);

            $lines[] = [
                'variation_id' => $row->priceable_id === null ? null : (string) $row->priceable_id,
                'name' => MailHeader::clean((string) $row->product_name, 255),
                'sku' => $row->sku === null ? null : MailHeader::clean($row->sku, 80),
                'attributes' => $this->attributes($row->sold_attributes),
                'quantity' => $quantity,
                'unit' => $unit === null ? null : $this->money($unit),
                'total' => $this->money($unit === null ? Money::fromMinorUnits((int) $row->amount_minor, $row->amount_currency) : $unit->multiply($quantity)),
            ];
        }

        return $lines;
    }

    /** @param ?string $soldAttributes the line's snapshot as the database holds it (JSON) */
    private function attributes(?string $soldAttributes): string
    {
        $parts = [];

        foreach (json_decode($soldAttributes ?? '[]', true) ?: [] as $attribute) {
            $parts[] = MailHeader::clean($attribute['definitionName'], 60).': '.MailHeader::clean($attribute['value'], 60);
        }

        return implode(', ', $parts);
    }

    private function totals(Order $order, string $locale): string
    {
        $rows = [[(string) __('mail.order.totals.subtotal', [], $locale), $this->money($order->subtotal())]];

        if ($order->discount()->isPositive()) {
            $label = $order->appliedPromotionCode() === null
                ? (string) __('mail.order.totals.discount', [], $locale)
                : (string) __('mail.order.totals.discount_with_code', ['code' => MailHeader::clean($order->appliedPromotionCode(), 40)], $locale);
            $rows[] = [$label, '-'.$this->money($order->discount())];
        }

        if ($order->shippingMethodName() !== null) {
            $rows[] = [
                (string) __('mail.order.totals.shipping_named', ['method' => MailHeader::clean($order->shippingMethodName(), 80)], $locale),
                $order->shipping()->isZero() ? (string) __('mail.order.totals.shipping_free', [], $locale) : $this->money($order->shipping()),
            ];
        }

        $rows[] = [(string) __('mail.order.totals.total', [], $locale), $this->money($order->total())];

        return MailBlocks::pairs($rows);
    }

    /** Delivery facts exactly as the order stored them at placement (4e/4f): street fields, or the pickup point's display snapshot. */
    private function delivery(Order $order, string $locale): string
    {
        $t = static fn (string $key): string => (string) __('mail.order.delivery.'.$key, [], $locale);
        $rows = [];

        $directory = app(\App\Couriers\CourierDirectory::class);
        $methodName = (string) $order->shippingMethodName();

        if ($order->shippingMethodName() !== null) {
            $method = MailHeader::clean($order->shippingMethodName(), 80);
            $courier = $order->shippingCourier();
            // COUR-2a.6.1: the courier is not said twice: a method that already names it («Speedy до офис») gets no «/ Спиди»
            $rows[] = [$t('method'), $courier === null || $courier === '' || $directory->mentions($methodName, $courier) ? $method : $method.' / '.MailHeader::clean((string) $directory->displayName($courier, $locale), 40)];
        }

        $rows[] = [$t('recipient'), MailHeader::clean($order->recipientFullName(), 120)];

        if ($order->deliveryType() === OrderDeliveryType::PICKUP_POINT) {
            $point = array_filter([
                $order->pickupPointName(),
                $order->pickupPointAddress(),
                $order->settlement(),
            ], static fn (?string $part): bool => $part !== null && $part !== '');
            $rows[] = [$t('pickup_point'), implode("\n", array_map(static fn (string $part): string => MailHeader::clean($part, 200), $point))];

            // COUR-2a.6.1: the courier's NAME in the mail's language (an order placed through the list stores its code), and only when the method row above
            // does not already name the same courier (in its name, or in its «/ courier» suffix)
            $carrier = $order->carrierCode();
            $shownAbove = $carrier !== null && $carrier !== '' && ($directory->mentions($methodName, $carrier)
                || ($order->shippingCourier() !== null && $order->shippingCourier() !== '' && \App\Couriers\CourierDirectory::nameKey((string) $directory->canonicalCode($order->shippingCourier())) === \App\Couriers\CourierDirectory::nameKey((string) $directory->canonicalCode($carrier))));

            if ($carrier !== null && $carrier !== '' && ! $shownAbove) {
                $rows[] = [$t('courier'), MailHeader::clean((string) $directory->displayName($carrier, $locale), 40)];
            }

            if ($order->pickupPointReference() !== null && $order->pickupPointReference() !== '') {
                $rows[] = [$t('reference'), MailHeader::clean($order->pickupPointReference(), 80)];
            }
        } else {
            $country = $order->country();
            $countryName = $country === null ? null : (CountryNames::forLocale($locale)[$country] ?? $country);
            $address = array_filter([
                $order->addressLine1(),
                $order->addressLine2(),
                // ORD-PC: «city postcode»
                trim(($order->city() ?? '').' '.($order->postalCode() ?? '')),
                // The region (checkout RN-1), after the postal code and city; nothing at all when the order has none.
                $order->region(),
                $countryName,
            ], static fn (?string $part): bool => $part !== null && trim($part) !== '');
            $rows[] = [$t('address'), implode("\n", array_map(static fn (string $part): string => MailHeader::clean($part, 200), $address))];
        }

        // The customer's own note (RN-1): customer input, so every line is cleaned like the other customer strings here (control and bidi
        // characters out, header-safe) and the block escapes it; the line breaks the customer typed are kept.
        if ($order->customerNote() !== null) {
            $lines = array_map(static fn (string $line): string => MailHeader::clean($line, 1000), preg_split('/\r\n|\r|\n/', $order->customerNote()) ?: []);
            $rows[] = [$t('note'), implode("\n", $lines)];
        }

        return MailBlocks::pairs($rows, $t('heading'));
    }

    private function paymentLabel(?Payment $payment, string $locale): string
    {
        if ($payment === null) {
            return (string) __('mail.payment.unknown', [], $locale);
        }

        $key = 'mail.payment.methods.'.$payment->method();
        $label = (string) __($key, [], $locale);

        return $label === $key ? MailHeader::clean($payment->method(), 60) : $label;
    }

    /**
     * Bank transfer: the instructions block from `payment.bank_transfer.*`, omitted while those settings are empty.
     * Cash on delivery: the amount to collect. With nothing due (AmountDue: received, cancelled, refunded, failed, or
     * never answered) there is neither — the confirmation then makes no payment claim.
     *
     * @param  ?Payment  $payment  OrderPayments::current()
     */
    private function paymentBlock(Order $order, ?Payment $payment, string $locale): string
    {
        $due = AmountDue::of($order->status(), $payment);

        if ($due === null) {
            return '';
        }

        if (app(PaymentMethodRules::class)->collectedOnDelivery($payment->method())) {
            return MailBlocks::paragraphs((string) __('mail.payment.cash_on_delivery_due', ['amount' => $this->money($due)], $locale));
        }

        if (! app(PaymentMethodRules::class)->recordsBankReceipts($payment->method())) {
            return '';
        }

        $bank = BankTransferDetails::fromSettings($this->settings);

        if ($bank->isEmpty()) {
            return '';
        }

        $t = static fn (string $key, array $replace = []): string => (string) __('mail.bank_transfer.'.$key, $replace, $locale);
        $rows = [];

        foreach ([['holder', $bank->accountHolder], ['bank', $bank->bankName], ['iban', $bank->iban === null ? null : Iban::format($bank->iban)], ['bic', $bank->bic]] as [$label, $value]) {
            if ($value !== null) {
                $rows[] = [$t($label), $value];
            }
        }

        $rows[] = [$t('reason'), $t('reason_value', ['number' => (string) $order->id()])];
        $rows[] = [$t('amount'), $this->money($due)];

        $html = MailBlocks::pairs($rows, $t('heading'));

        if ($bank->deadlineDays !== null) {
            $html .= MailBlocks::paragraphs($t('deadline', ['days' => (string) $bank->deadlineDays]));
        }

        if ($bank->instructions !== null) {
            $html .= MailBlocks::paragraphs($bank->instructions);
        }

        return $html;
    }
}
