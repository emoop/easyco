<?php

namespace Tests\Feature;

use App\Filament\Resources\OrderResource\Pages\ViewOrder;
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
        $payment = \EasyCo\Payment\Payment::create($order['orderId'], 'bank_transfer', $this->eur(10000), \EasyCo\Payment\Enums\PaymentStatus::PENDING);
        $payment->recordAttemptResult(\EasyCo\Payment\Enums\PaymentStatus::PENDING, null, null, new \DateTimeImmutable('2026-09-28 09:00:00'));
        app(\EasyCo\Payment\Contracts\PaymentRepository::class)->save($payment);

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
        $old = \EasyCo\Payment\Payment::create($order['orderId'], 'cash_on_delivery', $this->eur(1000), \EasyCo\Payment\Enums\PaymentStatus::PENDING);
        $old->recordAttemptResult(\EasyCo\Payment\Enums\PaymentStatus::PENDING, null, null, new \DateTimeImmutable('2026-12-01 15:25:00'));
        $old->void(new \DateTimeImmutable('2026-12-01 16:00:00'));
        app(\EasyCo\Payment\Contracts\PaymentRepository::class)->save($old);
        \Filament\Support\Facades\FilamentTimezone::set('Europe/Sofia');

        $html = $this->html($order['orderId']);

        $this->assertMatchesRegularExpression('/<div class="eo-ph-wide"><table>.*?<td class="eo-nowrap">01\.12\.2026 17:25<\/td>/s', $html, 'store time, one format');
        $this->assertStringContainsString('<div class="eo-ph-sub">01.12.2026 17:25 · '.e(__('orders.payment_history.why')).': '.e(__('orders.payment_history.superseded')).'</div>', $html);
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
}
