<?php

namespace EasyCo\Shipping\Carrier;

use EasyCo\Shipping\Exceptions\InvalidCarrierDataException;

/**
 * One merchant choice of one courier that is NOT per environment (courier-integration-design.md §15.6): a closed list of values
 * with a default. Declared by the courier's own package through CourierOptions, stored by the application as the plain site setting
 * `couriers.<code>.<key>`, and read back through resolve(): a value that is absent or not in the list is the default, never an error.
 *
 * Only the `choice` kind exists today (COUR-3a.1: `waybills` and `cod_accounting`). Texts are translation keys under `couriers.`: the
 * label is `options.<key>`, its hint `options.<key>_help`, each value `options.values.<value>`; the package holds no wording.
 */
final class CourierOption
{
    /** Who creates the waybill: the merchant in the courier's own profile, or one click from the order (only where an adapter can). */
    public const WAYBILLS = 'waybills';

    public const WAYBILLS_MANUAL = 'manual';

    public const WAYBILLS_ONE_CLICK = 'one_click';

    /** Who issues the receipt for a cash-on-delivery parcel. Stored and shown in COUR-3a; sent to the courier from COUR-4. */
    public const COD_ACCOUNTING = 'cod_accounting';

    /** @param list<string> $values the allowed values, the default among them */
    public function __construct(
        public readonly string $key,
        public readonly array $values,
        public readonly string $default,
    ) {
        if (preg_match('/^[a-z][a-z0-9_]{0,39}$/D', $key) !== 1) {
            throw InvalidCarrierDataException::field(self::class, 'key', 'must be a short snake_case name');
        }

        if ($values === [] || count($values) !== count(array_unique($values))) {
            throw InvalidCarrierDataException::field(self::class, 'values', 'must be a non-empty list of different values');
        }

        foreach ($values as $value) {
            if (preg_match('/^[a-z][a-z0-9_]{0,39}$/D', $value) !== 1) {
                throw InvalidCarrierDataException::field(self::class, 'values', 'each value must be a short snake_case name');
            }
        }

        if (! in_array($default, $values, true)) {
            throw InvalidCarrierDataException::field(self::class, 'default', 'must be one of the values');
        }
    }

    /** `waybills`: manual by default; one click is a value every courier lists, offered only where a shipment gateway exists. */
    public static function waybills(): self
    {
        return new self(self::WAYBILLS, [self::WAYBILLS_MANUAL, self::WAYBILLS_ONE_CLICK], self::WAYBILLS_MANUAL);
    }

    /** `cod_accounting`: the one value the courier's agreement with the merchant allows (a later owner decision may widen the list). */
    public static function codAccounting(string $value): self
    {
        return new self(self::COD_ACCOUNTING, [$value], $value);
    }

    public function accepts(string $value): bool
    {
        return in_array($value, $this->values, true);
    }

    /** The stored text as a value of this option: itself when allowed, else the default. */
    public function resolve(?string $stored): string
    {
        $stored = $stored === null ? null : trim($stored);

        return $stored !== null && $this->accepts($stored) ? $stored : $this->default;
    }
}
