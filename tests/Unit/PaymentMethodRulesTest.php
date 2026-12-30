<?php

namespace Tests\Unit;

use App\Orders\PaymentMethodRules;
use EasyCo\Payment\Enums\RefundChannel;
use EasyCo\Payment\Registry\PaymentFlow;
use EasyCo\Payment\Registry\PaymentMethodDescriptor;
use EasyCo\Payment\Registry\PaymentMethodRegistry;
use EasyCo\Payment\Registry\PaymentSettlement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** PAY-2: what each kind of method answers, and that a code nothing describes is fail-closed. */
class PaymentMethodRulesTest extends TestCase
{
    private function rules(): PaymentMethodRules
    {
        $registry = new PaymentMethodRegistry;
        $label = static fn (string $locale): string => 'x';
        $registry->register(new PaymentMethodDescriptor(code: 'door', label: $label, sortOrder: 1, settlement: PaymentSettlement::ON_DELIVERY));
        $registry->register(new PaymentMethodDescriptor(code: 'wire', label: $label, sortOrder: 2, settlement: PaymentSettlement::BANK_RECEIPT));
        $registry->register(new PaymentMethodDescriptor(code: 'card', label: $label, sortOrder: 3, flow: PaymentFlow::REDIRECT));

        return new PaymentMethodRules($registry);
    }

    /** code => on delivery, bank receipts, provider only, default refund channel */
    public static function methods(): array
    {
        return [
            'on delivery' => ['door', true, false, false, RefundChannel::CASH],
            'bank receipt' => ['wire', false, true, false, RefundChannel::BANK],
            'provider' => ['card', false, false, true, RefundChannel::BANK],
            'unknown code' => ['nobody', false, false, true, RefundChannel::BANK],
        ];
    }

    #[DataProvider('methods')]
    public function test_each_question(string $code, bool $onDelivery, bool $receipts, bool $providerOnly, RefundChannel $channel): void
    {
        $this->assertSame($onDelivery, $this->rules()->collectedOnDelivery($code));
        $this->assertSame($receipts, $this->rules()->recordsBankReceipts($code));
        $this->assertSame($providerOnly, $this->rules()->settledByProviderOnly($code));
        $this->assertSame($channel, $this->rules()->defaultRefundChannel($code));
        $this->assertSame(['wire'], $this->rules()->bankReceiptCodes());
    }
}
