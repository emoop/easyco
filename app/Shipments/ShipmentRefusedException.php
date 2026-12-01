<?php

namespace App\Shipments;

use RuntimeException;

/** Raised inside the shipments service for a check that fails BEFORE anything is attempted; the service turns it into ShipmentResult::refused(). Carries a closed reason only. */
final class ShipmentRefusedException extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
