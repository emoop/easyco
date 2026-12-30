<?php

namespace Tests\Support;

use EasyCo\Payment\Contracts\PaymentMethodAdapter;
use EasyCo\Payment\Payment;
use EasyCo\Payment\PaymentAttemptResult;
use EasyCo\Payment\PaymentContext;
use EasyCo\Payment\PaymentRefundAttemptResult;
use EasyCo\Payment\Registry\PaymentFlow;
use EasyCo\Payment\Registry\PaymentMethodDescriptor;
use EasyCo\Payment\Registry\PaymentMethodRegistry;
use EasyCo\Pricing\Money;
use Illuminate\Contracts\Foundation\Application;
use LogicException;

/**
 * TEST ONLY: an online payment method that no customer can ever meet. Not offline, its attempt stays pending, and it counts
 * the calls of charge(). Installed into one test's container; nothing outside tests/ knows its code.
 */
final class FakeOnlinePayment implements PaymentMethodAdapter
{
    public const CODE = 'fake_online';

    public int $charges = 0;

    public static function install(Application $app): self
    {
        $adapter = new self;

        $app->make(PaymentMethodRegistry::class)->register(new PaymentMethodDescriptor(
            code: self::CODE,
            label: static fn (string $locale): string => 'Fake online',
            flow: PaymentFlow::REDIRECT,
            sortOrder: 90,
        ));
        $app->instance('payment.adapter.'.self::CODE, $adapter);

        return $adapter;
    }

    public function charge(Money $amount, PaymentContext $context): PaymentAttemptResult
    {
        $this->charges++;

        return PaymentAttemptResult::pending();
    }

    public function refund(Payment $original, Money $amount, PaymentContext $context): PaymentRefundAttemptResult
    {
        throw new LogicException('An online refund must never be called inside a transaction.');
    }

    public function isOffline(): bool
    {
        return false;
    }
}
