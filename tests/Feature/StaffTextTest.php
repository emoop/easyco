<?php

namespace Tests\Feature;

use App\Filament\Resources\OrderBlockResource\Pages\ListOrderBlocks;
use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Privacy\SuppressionList;
use App\Rules\StaffText;
use App\Services\DeliveryChange\DeliveryChangeRequest;
use App\Services\DeliveryChange\OrderDeliveryChanger;
use App\Services\MoneyOnlyRefunder;
use App\Services\MoneyOnlyRefundRequest;
use App\Services\OrderBlockService;
use App\Services\OrderEditor;
use App\Services\OrderNoteRecorder;
use App\Services\OrderPromotionCodeChange;
use App\Services\OrderStatusChanger;
use App\Services\RefundRequest;
use App\Services\RefundStatusChanger;
use DateTimeImmutable;
use EasyCo\Order\Enums\OrderStatus;
use EasyCo\Payment\Contracts\PaymentRepository;
use EasyCo\Payment\Enums\PaymentStatus;
use EasyCo\Payment\Enums\RefundChannel;
use EasyCo\Payment\Payment;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\BuildsRefundableOrders;
use Tests\TestCase;

/**
 * VAL-4b: every free text staff write on an order, a refund or a block is bounded (StaffText) and plain: refused by the service that stores it and as a field error
 * in the form; a normal multi-line note is stored as typed. Nothing is written by a refused call.
 */
class StaffTextTest extends TestCase
{
    use BuildsRefundableOrders;
    use RefreshDatabase;

    private const NOTE = "Обади се клиентът.\r\nДоставка след 18:00 — <b>„важно“</b> & 'още' 🙂";

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsAdministrator();
    }

    /** @return array<string, string> what is refused in a multi-line text of at most $max characters */
    private static function bad(int $max): array
    {
        return [
            'too long' => str_repeat('я', $max + 1),
            'a bidi override' => "fine \u{202E}enif",
            'a control character' => "fine\x07",
            'a tab' => "a\tb",
        ];
    }

    private function settled(OrderStatus $status = OrderStatus::SHIPPED): array
    {
        return $this->refundableOrder([['quantity' => 4, 'unit' => 1000]], status: $status);
    }

    /** A settled order with one OWED refund. */
    private function owed(): array
    {
        $order = $this->settled();
        app(OrderStatusChanger::class)->recordReturn($order['orderId'], [['originatingSaleLineId' => $order['saleLineIds'][0], 'quantityReturned' => 2, 'restock' => true]], $this->at());

        return ['order' => $order, 'refund' => $this->refundsOf($order['payment'])[0]];
    }

    private function snapshot(): array
    {
        return [
            DB::table('order_events')->count(), DB::table('payment_refunds')->count(), DB::table('order_blocks')->count(),
            DB::table('operational_sales_sale_lines')->count(), DB::table('orders')->orderBy('id')->pluck('status')->all(),
        ];
    }

    private function assertRefusedByService(int $max, string $field, callable $call): void
    {
        $before = $this->snapshot();

        foreach (self::bad($max) as $case => $text) {
            try {
                $call($text);
                $this->fail("{$field}, {$case}: the service took it");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($field, $e->errors(), $case);
            }
        }

        $this->assertSame($before, $this->snapshot(), 'a refused text writes nothing');
    }

    // ------------------------------------------------------------------ the services

    public function test_the_status_changes_refuse_a_bad_note_or_reason(): void
    {
        $order = $this->settled(OrderStatus::PLACED);
        $id = $order['orderId'];
        $changer = app(OrderStatusChanger::class);
        $lines = [['originatingSaleLineId' => $order['saleLineIds'][0], 'quantityReturned' => 1, 'restock' => true]];

        foreach (['confirm', 'ship', 'deliver'] as $method) {
            $this->assertRefusedByService(StaffText::NOTE_MAX, 'note', fn (string $text) => $changer->{$method}($id, $this->at(), $text));
        }

        $this->assertRefusedByService(StaffText::REASON_MAX, 'reason', fn (string $text) => $changer->cancel($id, $this->at(), $text));
        $this->assertRefusedByService(StaffText::REASON_MAX, 'reason', fn (string $text) => $changer->recordReturn($id, $lines, $this->at(), $text));
        $this->assertRefusedByService(StaffText::REASON_MAX, 'deduction_reason', fn (string $text) => $changer->cancel($id, $this->at(), null, [], new RefundRequest(deduction: $this->eur(100), deductionReason: $text)));
    }

    public function test_the_other_order_services_refuse_a_bad_text(): void
    {
        $order = $this->settled();
        $id = $order['orderId'];

        $this->assertRefusedByService(StaffText::NOTE_MAX, 'note', fn (string $text) => app(OrderNoteRecorder::class)->record($id, $text, $this->at()));
        $this->assertRefusedByService(StaffText::REASON_MAX, 'reason', fn (string $text) => app(OrderEditor::class)->apply($id, 0, [], OrderPromotionCodeChange::unchanged(), null, null, $text, $this->at()));
        $this->assertRefusedByService(StaffText::REASON_MAX, 'reason', fn (string $text) => app(MoneyOnlyRefunder::class)->record($id,
            new MoneyOnlyRefundRequest(shipping: $this->eur(0), adjustment: $this->eur(100), reason: $text, channel: RefundChannel::CASH), $this->at()));
        $this->assertRefusedByService(StaffText::NOTE_MAX, 'note', fn (string $text) => app(OrderDeliveryChanger::class)->change($id, 0, 0,
            new DeliveryChangeRequest(kind: DeliveryChangeRequest::KINDS[0], recipientFirstName: 'Ivan', recipientLastName: 'Ivanov', phone: '+359888123456', note: $text), $this->at()));
    }

    public function test_the_refund_services_refuse_a_bad_text(): void
    {
        ['refund' => $refund] = $this->owed();
        $changer = app(RefundStatusChanger::class);
        $paidOutAt = new DateTimeImmutable('2026-09-28 11:00:00');

        $this->assertRefusedByService(StaffText::NOTE_MAX, 'note', fn (string $text) => $changer->markPaidOut($refund->id(), $paidOutAt, null, $text, $this->at()));
        $this->assertRefusedByService(StaffText::REASON_MAX, 'reference', fn (string $text) => $changer->markPaidOut($refund->id(), $paidOutAt, $text, null, $this->at()));
        $this->assertRefusedByService(StaffText::REASON_MAX, 'reference', fn () => $changer->markPaidOut($refund->id(), $paidOutAt, "two\nlines", null, $this->at()));
        $this->assertRefusedByService(StaffText::REASON_MAX, 'reason', fn (string $text) => $changer->cancelOwed($refund->id(), $text, $this->at()));
    }

    public function test_a_block_reason_is_one_line_of_at_most_500_characters_and_is_no_longer_cut_off(): void
    {
        $blocks = app(OrderBlockService::class);
        $block = static fn (string $reason) => $blocks->block(\App\Enums\OrderBlockType::EMAIL, 'a@example.com', 30, $reason);

        $this->assertRefusedByService(StaffText::LONG_REASON_MAX, 'reason', $block);
        $this->assertRefusedByService(StaffText::LONG_REASON_MAX, 'reason', fn () => $block("two\nlines"));

        $exact = str_repeat('я', StaffText::LONG_REASON_MAX);
        $this->assertSame($exact, $block('  '.$exact.'  ')->reason, 'exactly the column, trimmed as before');

        $this->expectException(InvalidArgumentException::class);
        app(SuppressionList::class)->lift('a@example.com', str_repeat('x', StaffText::LONG_REASON_MAX + 1));
    }

    public function test_a_service_refusal_reads_as_a_translated_sentence_in_bulgarian(): void
    {
        app()->setLocale('bg');
        $note = fn (string $text) => app(OrderNoteRecorder::class)->record('1', $text, $this->at());
        $block = static fn (string $text) => app(OrderBlockService::class)->block(\App\Enums\OrderBlockType::EMAIL, 'a@example.com', 30, $text);
        $messages = [];

        foreach ([[$note, "x\u{202E}y"], [$block, "x\u{202E}y"], [$note, str_repeat('a', StaffText::NOTE_MAX + 1)]] as [$call, $text]) {
            try {
                $call($text);
            } catch (ValidationException $e) {
                $messages[] = $e->getMessage();
            }
        }

        $this->assertSame([
            'Полето note не може да съдържа контролни символи (освен нови редове) или символи за двупосочно форматиране.',
            'Полето reason не може да съдържа контролни символи или символи за двупосочно форматиране.',
            'Полето note не може да е по-дълго от 1000 знака.',
        ], $messages);
        $this->assertDoesNotMatchRegularExpression('/validation\.|storefront\./', implode(' ', $messages), 'a sentence, never a lang key');
    }

    public function test_normal_multi_line_texts_are_stored_as_typed(): void
    {
        $order = $this->settled(OrderStatus::PLACED);
        $id = $order['orderId'];
        $changer = app(OrderStatusChanger::class);
        $reasons = static fn () => DB::table('order_events')->whereNotNull('reason')->orderBy('id')->pluck('reason')->all();

        $changer->confirm($id, $this->at(), self::NOTE);
        app(OrderNoteRecorder::class)->record($id, $longest = str_repeat('я', StaffText::NOTE_MAX), $this->at());
        $changer->cancel($id, $this->at(), self::NOTE);

        $this->assertContains(self::NOTE, $reasons());
        $this->assertContains($longest, $reasons());

        ['refund' => $refund] = $this->owed();
        app(RefundStatusChanger::class)->markPaidOut($refund->id(), new DateTimeImmutable('2026-09-28 11:00:00'), 'BANK-77 / „а“', self::NOTE, $this->at());
        $row = DB::table('payment_refunds')->where('id', $refund->id())->first();

        $this->assertSame(['BANK-77 / „а“', self::NOTE], [$row->paid_out_reference, $row->paid_out_note]);
    }

    // ------------------------------------------------------------------ the forms

    private function page(string $orderId): Testable
    {
        app()->forgetScopedInstances();

        return Livewire::test(ViewOrder::class, ['record' => $orderId]);
    }

    public function test_every_order_dialog_shows_a_field_error_and_writes_nothing(): void
    {
        $placed = $this->settled(OrderStatus::PLACED)['orderId'];
        // the order editor is offered only while the money is not in: a pending, answered payment
        $editable = $this->refundableOrder([['quantity' => 4, 'unit' => 1000]], status: OrderStatus::PLACED, settle: false)['orderId'];
        $payment = Payment::create($editable, 'cash_on_delivery', $this->eur(4000), PaymentStatus::PENDING);
        $payment->recordAttemptResult(PaymentStatus::PENDING, null, null, $this->at());
        app(PaymentRepository::class)->save($payment);
        $confirmed = $this->settled(OrderStatus::CONFIRMED)['orderId'];
        $shipped = $this->settled(OrderStatus::SHIPPED)['orderId'];
        ['order' => $owedOrder, 'refund' => $refund] = $this->owed();
        $line = DB::table('operational_sales_sale_lines')->where('transaction_id', DB::table('orders')->where('id', $shipped)->value('transaction_id'))->value('id');
        $refundAction = static fn (string $name): TestAction => TestAction::make($name)->schemaComponent('refund_actions_'.$refund->id());
        $delivery = TestAction::make('change_delivery')->schemaComponent(true, 'infolist');
        $block = TestAction::make('block_email')->schemaComponent('email', schema: 'infolist');
        $edit = TestAction::make('edit_order')->schemaComponent(true, 'infolist');
        $before = $this->snapshot();
        $long = str_repeat('a', StaffText::NOTE_MAX + 1);

        foreach ([$long, "x\u{202E}y"] as $bad) {
            foreach ([
                [$placed, 'confirm', ['note' => $bad], 'note'],
                [$confirmed, 'ship', ['note' => $bad], 'note'],
                [$shipped, 'deliver', ['note' => $bad], 'note'],
                [$placed, 'cancel', ['reason' => $bad], 'reason'],
                [$shipped, 'record_return', ['quantity' => [$line => 1], 'restock' => [$line => true], 'reason' => $bad], 'reason'],
                [$shipped, 'record_return', ['quantity' => [$line => 1], 'restock' => [$line => true], 'deduction' => '1', 'deduction_reason' => $bad], 'deduction_reason'],
                [$shipped, 'refund_money_only', ['adjustment' => '1', 'channel' => 'cash', 'reason' => $bad], 'reason'],
                [$editable, $edit, ['reason' => $bad], 'reason'],
                [$placed, 'add_note', ['note' => $bad], 'note'],
                [$owedOrder['orderId'], $refundAction('mark_refund_paid_out'), ['reference' => 'R', 'note' => $bad], 'note'],
                [$owedOrder['orderId'], $refundAction('mark_refund_paid_out'), ['reference' => $bad, 'note' => null], 'reference'],
                [$owedOrder['orderId'], $refundAction('cancel_refund'), ['reason' => $bad], 'reason'],
                [$placed, $block, ['duration' => '180', 'reason' => $bad], 'reason'],
            ] as [$orderId, $action, $data, $field]) {
                $this->page($orderId)->callAction($action, data: $data)->assertHasActionErrors([$field]);
            }

            $dialog = $this->page($placed)->mountAction($delivery);
            $dialog->fillForm(['note' => $bad])->callMountedAction()->assertHasFormErrors(['note']);

            app()->forgetScopedInstances();
            Livewire::test(ListOrderBlocks::class)->callAction('add_block', data: ['type' => 'email', 'value' => 'b@example.com', 'duration' => '180', 'reason' => $bad])
                ->assertHasActionErrors(['reason']);
        }

        $this->assertSame($before, $this->snapshot(), 'no dialog wrote anything');
    }
}
