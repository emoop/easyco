<?php

namespace EasyCo\Payment\Registry;

/**
 * How a method's money arrives, stated by the method itself (checkout-form-v2-design.md section 8.2, PAY-2). ON_DELIVERY:
 * collected when the parcel is handed over. BANK_RECEIPT: staff record a bank transfer. PROVIDER: only the online provider can
 * say that the money is in.
 */
enum PaymentSettlement: string
{
    case ON_DELIVERY = 'on_delivery';
    case BANK_RECEIPT = 'bank_receipt';
    case PROVIDER = 'provider';
}
