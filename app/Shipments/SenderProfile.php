<?php

namespace App\Shipments;

use App\Couriers\CourierDirectory;
use App\Couriers\CourierSettings;

/**
 * The sender profile and the warehouse of a courier (COUR-3a.5), as the merchant typed them on «Куриери» → the courier's card → «Подател и склад».
 * The courier's descriptor declares which fields are the sender's (CourierField::SECTION_SENDER); this class only reads the stored values for the courier's
 * CURRENT environment and hands them to ShipmentService::create() under the names the assembler reads: `origin_id` is the warehouse, and `sender_name`,
 * `sender_phone`, `sender_email` the contact. None of it is a secret.
 *
 * `missing()` lists the field NAMES that are still empty: while it is not empty the one-click block shows «Липсват данни за подател» instead of the form
 * (a creation without them would be refused by the courier's gateway anyway; this says so before a click).
 */
final class SenderProfile
{
    public function __construct(
        private readonly CourierDirectory $couriers,
        private readonly CourierSettings $settings,
    ) {}

    /** @return array{originRef: ?string, sender: array<string, string>, missing: list<string>} */
    public function for(string $code): array
    {
        $descriptor = $this->couriers->descriptor($code);

        if ($descriptor === null) {
            return ['originRef' => null, 'sender' => [], 'missing' => []];
        }

        $values = $this->settings->plainValues($descriptor, $this->settings->environment($code));
        $originRef = null;
        $sender = [];
        $missing = [];

        foreach ($descriptor->fields() as $field) {
            if (! $field->isSender()) {
                continue;
            }

            $value = $values[$field->name] ?? null;

            if ($value === null || $value === '') {
                if ($field->required) {
                    $missing[] = $field->name;
                }

                continue;
            }

            if ($field->name === 'origin_id') {
                $originRef = $value;
            } else {
                $sender[$field->name] = $value;
            }
        }

        return ['originRef' => $originRef, 'sender' => $sender, 'missing' => $missing];
    }
}
