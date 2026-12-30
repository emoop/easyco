<?php

namespace EasyCo\Payment\Enums;

/** Whether a provider's money is real: a provider keeps test and live payments apart, and so do we. */
enum PaymentMode: string
{
    case TEST = 'test';
    case LIVE = 'live';
}
