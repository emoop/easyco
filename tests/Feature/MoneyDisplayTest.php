<?php

namespace Tests\Feature;

use App\Filament\Resources\OrderResource\PaymentReceiptDialog;
use App\Filament\Resources\OrderResource\RefundDialog;
use App\Mail\OrderConfirmationContent;
use App\Services\PriceDisplayFormatter;
use EasyCo\Pricing\Currency;
use EasyCo\Pricing\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Js;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

/**
 * VAL-4e: money is shown by ONE formatter (App\Services\PriceDisplayFormatter, on Money::decimalValue()); the currency's own decimal places decide how many digits follow the point.
 *
 * Characterisation: a EUR amount reads exactly as before on every view that changed (the voucher block, the dialogs' amounts) and on the ones that did not (the storefront price, the confirmation mail); only a currency with 0 or 3
 * decimals changes — JPY 1500 was «15.00», KWD 1500 was «15.00», and are now «1500» and «1.500».
 */
class MoneyDisplayTest extends TestCase
{
    use RefreshDatabase;

    // ---- the voucher block (admin) ----

    /** @param array<string, mixed> $block */
    private function voucherBlock(array $block, bool $manage): string
    {
        return view('filament.orders.voucher-block', ['block' => $block, 'manage' => $manage, 'size' => null, 'page' => null])->render();
    }

    private function noneBlock(int $codMinor, string $currency): array
    {
        return [
            'state' => 'none', 'shipment' => null, 'courier' => 'boxnow', 'attempt' => 0, 'recipient' => null, 'showForm' => true, 'why' => null, 'unavailable' => null, 'manualLocked' => false,
            'collect' => ['kind' => 'cod', 'minor' => $codMinor, 'currency' => $currency], 'sizes' => [], 'history' => [],
        ];
    }

    private function createdBlock(int $codMinor, string $currency): array
    {
        return [
            'state' => 'created', 'courier' => 'boxnow', 'attempt' => 1, 'recipient' => null, 'showForm' => false, 'why' => null, 'unavailable' => null, 'manualLocked' => false, 'collect' => null, 'sizes' => [], 'history' => [],
            'shipment' => ['tracking' => 'T-1', 'parcels' => [], 'size' => null, 'codMinor' => $codMinor, 'currency' => $currency, 'errorCode' => null],
        ];
    }

    /** @return array<string, array{0: int}> */
    public static function eurAmounts(): array
    {
        return ['zero' => [0], 'five cents' => [5], 'ninety nine' => [99], 'one euro' => [100], 'the voucher tests\' 25.50' => [2550], 'just under a thousand' => [99999]];
    }

    #[DataProvider('eurAmounts')]
    public function test_a_eur_amount_in_the_voucher_block_reads_exactly_as_before(int $minor): void
    {
        $before = number_format($minor / 100, 2, '.', ' ').' EUR'; // the hand-made line the view held until VAL-4e

        $this->assertStringContainsString('data-voucher-cod>'.$before.'</dd>', $this->voucherBlock($this->createdBlock($minor, 'EUR'), false));
        $this->assertStringContainsString(e(__('shipments.block.collect_cod', ['amount' => $before])), $this->voucherBlock($this->noneBlock($minor, 'EUR'), true));
    }

    public function test_the_one_difference_for_eur_is_the_thousands_space_of_the_old_hand_made_line(): void
    {
        $this->assertSame('1 234.56 EUR', number_format(123456 / 100, 2, '.', ' ').' EUR', 'what the view wrote before');
        $this->assertStringContainsString('data-voucher-cod>1234.56 EUR</dd>', $this->voucherBlock($this->createdBlock(123456, 'EUR'), false), 'the rest of the panel writes no thousands separator');
    }

    public function test_a_currency_with_no_decimals_is_shown_without_any(): void
    {
        $this->assertStringContainsString('data-voucher-cod>1500 JPY</dd>', $this->voucherBlock($this->createdBlock(1500, 'JPY'), false));
        $this->assertStringContainsString(e(__('shipments.block.collect_cod', ['amount' => '1500 JPY'])), $this->voucherBlock($this->noneBlock(1500, 'JPY'), true));
        $this->assertStringNotContainsString('15.00', $this->voucherBlock($this->createdBlock(1500, 'JPY'), false));
    }

    public function test_a_currency_with_three_decimals_is_shown_with_all_three(): void
    {
        foreach (['KWD', 'BHD'] as $code) {
            $this->assertStringContainsString("data-voucher-cod>1.500 {$code}</dd>", $this->voucherBlock($this->createdBlock(1500, $code), false));
            $this->assertStringContainsString(e(__('shipments.block.collect_cod', ['amount' => "1.500 {$code}"])), $this->voucherBlock($this->noneBlock(1500, $code), true));
        }
    }

    // ---- the formatter and the dialogs that write «amount CODE» ----

    public function test_the_amount_with_its_code_follows_the_currencys_places(): void
    {
        $formatter = app(PriceDisplayFormatter::class);

        $this->assertSame('15.00 EUR', $formatter->withCode(Money::fromMinorUnits(1500, 'EUR')));
        $this->assertSame('1500 JPY', $formatter->withCode(Money::fromMinorUnits(1500, 'JPY')));
        $this->assertSame('1.500 KWD', $formatter->withCode(Money::fromMinorUnits(1500, 'KWD')));
        $this->assertSame('-0.05 EUR', $formatter->withCode(Money::fromMinorUnits(-5, 'EUR')));
    }

    public function test_the_refund_and_receipt_dialogs_write_amounts_through_it_and_eur_is_unchanged(): void
    {
        foreach ([RefundDialog::class, PaymentReceiptDialog::class] as $dialog) {
            $format = new ReflectionMethod($dialog, 'format');

            $this->assertSame('10.00 EUR', $format->invoke(null, Money::fromMinorUnits(1000, 'EUR')), $dialog);
            $this->assertSame('1000 JPY', $format->invoke(null, Money::fromMinorUnits(1000, 'JPY')), $dialog);
            $this->assertSame('1.000 KWD', $format->invoke(null, Money::fromMinorUnits(1000, 'KWD')), $dialog);
        }
    }

    // ---- the storefront (no change: already on the formatter) ----

    private function price(int $from, int $to, string $currency, ?int $regularFrom = null): string
    {
        return view('storefront.partials.price', ['price' => (object) ['regularFromMinor' => $regularFrom, 'fromMinor' => $from, 'toMinor' => $to, 'currency' => $currency]])->render();
    }

    public function test_the_storefront_price_reads_as_before_in_eur_and_follows_the_places_in_other_currencies(): void
    {
        $eur = $this->price(1999, 1999, 'EUR', 2999);
        $this->assertStringContainsString('<s class="sf-price-regular">29.99 €</s>', $eur);
        $this->assertStringContainsString('19.99 €', $eur);

        $this->assertStringContainsString('1500 ¥', $this->price(1500, 1500, 'JPY'));
        $this->assertStringContainsString('1.500 KWD', $this->price(1500, 1500, 'KWD'));
        $this->assertStringContainsString('1.500 BHD', $this->price(1500, 1500, 'BHD'));
    }

    // ---- the confirmation mail (no change: already on the formatter) ----

    public function test_the_mails_amounts_read_as_before_in_eur_and_follow_the_places_in_other_currencies(): void
    {
        $money = new ReflectionMethod(OrderConfirmationContent::class, 'money');
        $content = app(OrderConfirmationContent::class);

        $this->assertSame('20.00 €', $money->invoke($content, Money::fromMinorUnits(2000, 'EUR')));
        $this->assertSame('1500 ¥', $money->invoke($content, Money::fromMinorUnits(1500, 'JPY')));
        $this->assertSame('1.500 KWD', $money->invoke($content, Money::fromMinorUnits(1500, 'KWD')));
    }

    // ---- the developer sandbox's script ----

    public function test_the_sandbox_script_gets_the_decimal_places_from_the_server_and_assumes_none(): void
    {
        $script = view('sandbox.partials.api')->render();

        $this->assertSame(0, Currency::decimalPlacesByCode()['JPY']);
        $this->assertSame(3, Currency::decimalPlacesByCode()['KWD']);
        $this->assertStringContainsString((string) Js::from(Currency::decimalPlacesByCode()), $script, 'the whole table the Currency class holds, as the script reads it');

        $this->assertStringNotContainsString('/ 100', $script);
        $this->assertStringNotContainsString('toFixed', $script);
    }

    public function test_the_sandbox_cart_page_writes_its_discount_through_the_same_script_function(): void
    {
        $source = (string) file_get_contents(resource_path('views/sandbox/cart.blade.php'));

        $this->assertStringContainsString('api.money({ minor: discount, currency: cart.total.currency })', $source);
        $this->assertStringNotContainsString('toFixed', $source);
    }
}
