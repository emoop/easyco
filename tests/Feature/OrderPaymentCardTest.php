<?php

namespace Tests\Feature;

use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use DateTimeImmutable;
use EasyCo\Payment\Contracts\PaymentRepository;
use EasyCo\Payment\Enums\PaymentStatus;
use EasyCo\Payment\Payment;
use EasyCo\Payment\Registry\PaymentFlow;
use EasyCo\Payment\Registry\PaymentMethodDescriptor;
use EasyCo\Payment\Registry\PaymentMethodRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\BuildsRefundableOrders;
use Tests\Feature\Mail\ActsAsMailStaff;
use Tests\TestCase;

/** ORD-UI-2: the one «Payment and shipping» card. What a method with a real gateway shows is decided by its descriptor's flow, never by its name. */
class OrderPaymentCardTest extends TestCase
{
    use ActsAsMailStaff;
    use BuildsRefundableOrders;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actAsPanelAdministrator();
    }

    private function html(string $orderId): string
    {
        $this->app->forgetScopedInstances();

        return Livewire::test(ViewOrder::class, ['record' => $orderId])->html();
    }

    private function headingCount(string $html, string $heading): int
    {
        return preg_match_all('/fi-section-header-heading[^>]*>\s*'.preg_quote(e($heading), '/').'\s*</', $html);
    }

    private function assertOneMergedCard(string $html): void
    {
        $this->assertSame(0, $this->headingCount($html, __('orders.sections.payment')), 'no «Payment» card heading remains');
        $this->assertSame(1, $this->headingCount($html, __('orders.sections.payment_shipping')));
    }

    public function test_a_cash_on_delivery_order_renders_without_the_method_status_and_attempt_time(): void
    {
        $order = $this->refundableOrder([['quantity' => 1, 'unit' => 1000]], method: 'cash_on_delivery');
        $html = $this->html($order['orderId']);

        $this->assertOneMergedCard($html);
        $this->assertStringContainsString(__('orders.payment_settled_yes'), $html);
        $this->assertStringNotContainsString(__('orders.fields.payment_method_status'), $html);
        $this->assertStringNotContainsString(__('orders.fields.attempted_at'), $html);
    }

    public function test_a_bank_transfer_order_with_a_receipt_keeps_the_receipt_block_and_its_actions(): void
    {
        $order = $this->refundableOrder([['quantity' => 5, 'unit' => 2000]], method: 'bank_transfer', settle: false);
        $payment = Payment::create($order['orderId'], 'bank_transfer', $this->eur(10000), PaymentStatus::PENDING);
        $payment->recordAttemptResult(PaymentStatus::PENDING, null, null, new DateTimeImmutable('2026-09-28 09:00:00'));
        app(PaymentRepository::class)->save($payment);

        $page = Livewire::test(ViewOrder::class, ['record' => $order['orderId']]);
        $page->assertActionVisible('mark_as_received');
        $page->callAction('mark_as_received', data: ['amount' => '40.00', 'received_on' => '2026-10-01', 'bank_reference' => 'REF-40']);
        $html = $this->html($order['orderId']);

        $this->assertOneMergedCard($html);
        $this->assertSame(1, $this->headingCount($html, __('orders.receipt.section.heading')), 'the receipts block is still there');
        $this->assertStringContainsString('REF-40', $html);
        $this->assertStringContainsString(__('orders.payment_state.partial', ['received' => '40.00', 'expected' => '100.00 EUR']), $html, 'the partial wording is kept');
        $this->assertStringNotContainsString(__('orders.fields.payment_method_status'), $html);
        Livewire::test(ViewOrder::class, ['record' => $order['orderId']])->assertActionVisible('mark_as_received')->assertActionVisible('correct_receipt');
    }

    public function test_a_method_with_a_real_gateway_shows_its_status_and_attempt_time(): void
    {
        app(PaymentMethodRegistry::class)->register(new PaymentMethodDescriptor(code: 'fake_card', label: static fn (string $locale): string => 'Fake card', flow: PaymentFlow::REDIRECT));
        $order = $this->refundableOrder([['quantity' => 1, 'unit' => 1000]], method: 'fake_card');
        $html = $this->html($order['orderId']);

        $this->assertStringContainsString(__('orders.fields.payment_method_status'), $html);
        $this->assertStringContainsString(__('orders.fields.attempted_at'), $html);
    }

    /** ORD-UI-2b: both layouts of the history are in the page (CSS shows one); every value of the narrow entry says what it is. */
    public function test_the_history_has_a_table_and_a_labelled_compact_entry_and_is_collapsed(): void
    {
        $order = $this->refundableOrder([['quantity' => 1, 'unit' => 1000]], method: 'cash_on_delivery', settle: false);
        $old = Payment::create($order['orderId'], 'cash_on_delivery', $this->eur(1000), PaymentStatus::PENDING);
        $old->recordAttemptResult(PaymentStatus::PENDING, null, null, new DateTimeImmutable('2026-12-01 15:25:00'));
        $old->void(new DateTimeImmutable('2026-12-01 16:00:00'));
        app(PaymentRepository::class)->save($old);
        \Filament\Support\Facades\FilamentTimezone::set('Europe/Sofia');

        $html = $this->html($order['orderId']);

        $this->assertMatchesRegularExpression('/<div class="eo-ph-wide"><table>.*?<td class="eo-nowrap">01\.12\.2026 17:25<\/td>/s', $html, 'store time, one format');
        $this->assertStringContainsString('<div class="eo-ph-sub">01.12.2026 17:25 · '.e(__('orders.payment_history.why')).': '.e(__('orders.payment_history.voided_without_replacement')).'</div>', $html);
        $this->assertMatchesRegularExpression('/<section[^>]*isCollapsed: true[^>]*>|isCollapsed: true.{0,2000}?fi-section-not-contained.{0,2000}?'.preg_quote(e(__('orders.payment_history.heading')), '/').'/s', $html);
    }

    public function test_a_date_like_terms_version_is_shown_in_the_page_format_and_other_text_as_stored(): void
    {
        $this->assertSame('24.11.2026', \App\Filament\Support\OrderPageDate::fromText('2026-11-24'));
        $this->assertSame('24.11.2026 15:01', \App\Filament\Support\OrderPageDate::fromText('2026-11-24 15:01'));

        foreach (['p3r2', 'v2', 'unversioned', '2026-13-40', ''] as $text) {
            $this->assertSame($text, \App\Filament\Support\OrderPageDate::fromText($text));
        }
    }

    // ---- ORD-UI-2c: voided attempts -----------------------------------------------------------------------------------------------

    private function emptyOrder(): string
    {
        return $this->refundableOrder([['quantity' => 1, 'unit' => 1000]], settle: false)['orderId'];
    }

    private function attempt(string $orderId, string $at, string $method = 'cash_on_delivery', PaymentStatus $status = PaymentStatus::PENDING, bool $void = false): void
    {
        $payment = Payment::create($orderId, $method, $this->eur(1000), PaymentStatus::PENDING);
        $payment->recordAttemptResult($status, null, $status === PaymentStatus::FAILED ? 'declined' : null, new DateTimeImmutable($at));

        if ($void) {
            $payment->void(new DateTimeImmutable($at));
        }

        app(PaymentRepository::class)->save($payment);
    }

    /** The value printed in the card for a labelled entry (the first one after the label element). */
    private function entry(string $html, string $label): ?string
    {
        $card = preg_match('/fi-section-header-heading[^>]*>\s*'.preg_quote(e(__('orders.sections.payment_shipping')), '/').'\s*</', $html, $m, PREG_OFFSET_CAPTURE) === 1 ? substr($html, $m[0][1]) : '';
        $parts = preg_split('/>\s*'.preg_quote(e($label), '/').'\s*</', $card, 2);

        if (count($parts) < 2) {
            return null;
        }

        return preg_match('/fi-in-text-item.*?>(.*?)<\/div>/s', $parts[1], $value) === 1 ? trim(html_entity_decode(strip_tags($value[1]))) : null;
    }

    /** @return list<string> the «why» of each history row, newest first */
    private function reasons(string $html): array
    {
        preg_match_all('/<div class="eo-ph-sub">[^<]*?: ([^<]*)<\/div>/', $html, $m);

        return array_map('html_entity_decode', $m[1]);
    }

    private function headerHasPaymentStatus(string $html): bool
    {
        return preg_match('/>\s*'.preg_quote(e(__('orders.fields.payment_status')), '/').'\s*</', strstr($html, e(__('orders.sections.delivery')), true) ?: $html) === 1;
    }

    public function test_voided_without_replacement_keeps_the_method_and_says_there_is_no_current_attempt(): void
    {
        $orderId = $this->emptyOrder();
        $this->attempt($orderId, '2026-12-01 13:00:00', void: true);
        $html = $this->html($orderId);

        $this->assertSame(__('orders.payment_method_options.cash_on_delivery'), $this->entry($html, __('orders.fields.payment_method')));
        $this->assertSame(__('orders.no_current_payment'), $this->entry($html, __('orders.fields.payment_row')));
        $this->assertSame([__('orders.payment_history.voided_without_replacement')], $this->reasons($html), 'listed exactly once');
        $this->assertStringNotContainsString(__('orders.no_payment'), $html);
        $this->assertStringNotContainsString(__('orders.payment_history.superseded'), $html);
        $this->assertFalse($this->headerHasPaymentStatus($html));
    }

    public function test_only_the_newest_voided_attempt_is_without_replacement_and_its_method_is_shown(): void
    {
        $orderId = $this->emptyOrder();
        $this->attempt($orderId, '2026-12-01 10:00:00', 'cash_on_delivery', void: true);
        $this->attempt($orderId, '2026-12-01 11:00:00', 'bank_transfer', void: true);
        $html = $this->html($orderId);

        $this->assertSame(__('orders.payment_method_options.bank_transfer'), $this->entry($html, __('orders.fields.payment_method')));
        $this->assertSame([__('orders.payment_history.voided_without_replacement'), __('orders.payment_history.superseded')], $this->reasons($html));
    }

    public function test_voided_with_a_newer_attempt_is_replaced(): void
    {
        $orderId = $this->emptyOrder();
        $this->attempt($orderId, '2026-12-01 10:00:00', void: true);
        $this->attempt($orderId, '2026-12-01 11:00:00');
        $html = $this->html($orderId);

        $this->assertSame(__('orders.payment_settled_no'), $this->entry($html, __('orders.fields.payment_row')));
        $this->assertSame([__('orders.payment_history.superseded')], $this->reasons($html));
        $this->assertTrue($this->headerHasPaymentStatus($html));
    }

    public function test_a_failed_attempt_then_a_pending_current_one(): void
    {
        $orderId = $this->emptyOrder();
        $this->attempt($orderId, '2026-12-01 10:00:00', status: PaymentStatus::FAILED);
        $this->attempt($orderId, '2026-12-01 11:00:00');
        $html = $this->html($orderId);

        $this->assertSame(__('orders.payment_settled_no'), $this->entry($html, __('orders.fields.payment_row')));
        $this->assertSame([__('orders.payment_history.failed')], $this->reasons($html));
    }

    public function test_no_payment_rows_at_all_is_the_only_case_that_says_no_record(): void
    {
        $orderId = $this->emptyOrder();
        $html = $this->html($orderId);

        $this->assertSame(__('orders.no_payment'), $this->entry($html, __('orders.fields.payment_method')));
        $this->assertNull($this->entry($html, __('orders.fields.payment_row')));
        $this->assertStringNotContainsString(__('orders.no_current_payment'), $html);
        $this->assertStringNotContainsString('eo-ph-sub', $html);
        $this->assertFalse($this->headerHasPaymentStatus($html));
    }

    public function test_a_gateway_order_with_every_attempt_voided_shows_no_gateway_status(): void
    {
        app(PaymentMethodRegistry::class)->register(new PaymentMethodDescriptor(code: 'fake_card', label: static fn (string $locale): string => 'Fake card', flow: PaymentFlow::REDIRECT));
        $orderId = $this->emptyOrder();
        $this->attempt($orderId, '2026-12-01 10:00:00', 'fake_card', void: true);
        $html = $this->html($orderId);

        $this->assertSame(__('orders.no_current_payment'), $this->entry($html, __('orders.fields.payment_row')));
        $this->assertNull($this->entry($html, __('orders.fields.payment_method_status')), 'there is no current attempt to report a status of');
        $this->assertSame([__('orders.payment_history.voided_without_replacement')], $this->reasons($html));
    }
}
