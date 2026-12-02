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
}
