<?php

namespace App\Shipments;

use RuntimeException;

/**
 * Raised inside the shipments service for a check that fails BEFORE anything is attempted; the service turns it into ShipmentResult::refused(). Carries a closed reason
 * and, since module_api 1.8 (VAL-2d), optionally ONE field of the module's own panel with a short label (forField()): the order page then says «Check the field “…”».
 * The field is checked by the core (RefusedField): a key or label that does not pass is ignored, and the refusal is shown as its reason says.
 */
final class ShipmentRefusedException extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly ?string $field = null, public readonly ?string $fieldLabel = null)
    {
        parent::__construct($reason);
    }

    /**
     * A refusal that names the field of the module's panel to check: `$field` is the `voucherInput` key (`[a-z][a-z0-9_]{0,31}`, one the panel binds), `$label` what the
     * panel calls it (plain text, up to 60 characters). Use it with `ShipmentResult::REFUSAL_BAD_INPUT`.
     */
    public static function forField(string $reason, string $field, string $label): self
    {
        return new self($reason, $field, $label);
    }
}
