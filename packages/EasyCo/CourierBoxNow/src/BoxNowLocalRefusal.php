<?php

namespace EasyCo\CourierBoxNow;

use RuntimeException;

/** A request that BOX NOW would refuse for a reason we can see ourselves: nothing is sent. Carries a closed code only. */
final class BoxNowLocalRefusal extends RuntimeException
{
    public function __construct(public readonly string $closedCode, public readonly ?string $courierCode = null)
    {
        parent::__construct($closedCode);
    }
}
