<?php

namespace EasyCo\Shipping\Carrier;

use EasyCo\Shipping\Exceptions\CarrierRegistrationException;
use EasyCo\Shipping\ShippingCode;

/**
 * One registry entry: a carrier's code, the name a merchant sees in the admin,
 * and which of the three capabilities it declares. The entry says what the
 * carrier CLAIMS; the container bindings (CarrierCapability::containerKey())
 * are what actually serve it, and the resolver refuses a declared capability
 * whose binding is missing.
 */
final class CarrierRegistration
{
    /** @var list<CarrierCapability> */
    public readonly array $capabilities;

    /** @param list<CarrierCapability> $capabilities */
    public function __construct(
        public readonly string $code,
        public readonly string $name,
        array $capabilities,
    ) {
        if (! ShippingCode::isValid($code)) {
            throw CarrierRegistrationException::invalidCode($code);
        }

        if (trim($name) === '') {
            throw CarrierRegistrationException::emptyName($code);
        }

        $unique = [];

        foreach ($capabilities as $capability) {
            $unique[$capability->value] = $capability;
        }

        if ($unique === []) {
            throw CarrierRegistrationException::noCapabilities($code);
        }

        $this->capabilities = array_values($unique);
    }

    /** The named container key of the courier's CourierDescriptor (an installed courier that can be switched on). */
    public static function descriptorKey(string $code): string
    {
        return 'shipping.carrier.'.$code.'.descriptor';
    }

    /** The named container key of the courier's CourierOptions (optional: the merchant choices of §15.6). */
    public static function optionsKey(string $code): string
    {
        return 'shipping.carrier.'.$code.'.options';
    }

    /** Where a courier's ShipmentVoucherGateway is bound (COUR-3a.4). The `label` capability is what the settings page reads to offer «С един клик». */
    public static function vouchersKey(string $code): string
    {
        return 'shipping.carrier.'.$code.'.vouchers';
    }

    /** The named container key of the courier's ParcelSizes (optional: the sizes a voucher can be created for, COUR-3a.5). */
    public static function sizesKey(string $code): string
    {
        return 'shipping.carrier.'.$code.'.sizes';
    }

    /** The named container key of the courier's CheckoutMap (optional: its own office / locker map in the checkout, COUR-2b). */
    public static function mapKey(string $code): string
    {
        return 'shipping.carrier.'.$code.'.map';
    }

    /** The named container key of the courier's TrackingLink (optional: the public tracking page, §15.7). */
    public static function trackingKey(string $code): string
    {
        return 'shipping.carrier.'.$code.'.tracking';
    }

    /** X2: the named container key of the courier's ShipmentDraftAssembler (optional: reads an order into a shipment request; the core's own assembler is used when none is provided). */
    public static function assemblerKey(string $code): string
    {
        return 'shipping.carrier.'.$code.'.assembler';
    }

    /** X3: the named container key of the courier's order-block panel: a Blade view NAME (a string) drawn in place of the size buttons (optional). */
    public static function panelKey(string $code): string
    {
        return 'shipping.carrier.'.$code.'.panel';
    }

    /**
     * VAL-2d (module_api 1.8): the named container key of the DEFAULT VALUES of the courier's panel fields: bound to an array `voucherInput key => value`
     * (`['pay_after' => 'none']`; a key `[a-z][a-z0-9_]{0,31}`, a value an int, a bool or plain text up to 100 characters, at most 20 keys). Optional. The order
     * page seeds a key that is still unset when the create form is shown; a value staff chose is never overwritten.
     */
    public static function panelDefaultsKey(string $code): string
    {
        return 'shipping.carrier.'.$code.'.panel_defaults';
    }

    public function provides(CarrierCapability $capability): bool
    {
        return in_array($capability, $this->capabilities, true);
    }
}
