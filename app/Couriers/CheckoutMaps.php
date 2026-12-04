<?php

namespace App\Couriers;

use EasyCo\Shipping\Carrier\CarrierRegistration;
use EasyCo\Shipping\Contracts\CheckoutMap;
use Illuminate\Contracts\Container\Container;

/**
 * WHICH couriers show their own map in the checkout right now (COUR-2b): installed, switched on, «Карта в чекаута» not switched off, and the
 * package has a CheckoutMap. The one answer for the page's button, the quote's `integration.map`, the map-address endpoint and the checkout's
 * headers. Settings only: no courier is called.
 */
final class CheckoutMaps
{
    public function __construct(
        private readonly CourierDirectory $couriers,
        private readonly CourierSettings $settings,
        private readonly Container $container,
    ) {}

    /** The courier's map, or null when the checkout shows none for it. */
    public function for(string $code): ?CheckoutMap
    {
        $key = CarrierRegistration::mapKey($code);

        if (! $this->couriers->isEnabled($code) || ! $this->settings->mapEnabled($code) || ! $this->container->bound($key)) {
            return null;
        }

        $map = $this->container->make($key);

        return $map instanceof CheckoutMap ? $map : null;
    }

    /** @return array<string, string> courier code => the exact origin of its map, for the couriers that show one */
    public function origins(): array
    {
        $origins = [];

        foreach ($this->couriers->installed() as $descriptor) {
            $map = $this->for($descriptor->code());

            if ($map !== null) {
                $origins[$descriptor->code()] = $map->origin();
            }
        }

        return $origins;
    }

    /** @return list<string> the setting keys origins() reads, for a caller that reads its settings with one `getMany` */
    public function settingKeys(): array
    {
        $keys = [];

        foreach ($this->couriers->installed() as $descriptor) {
            $keys[] = $this->settings->key($descriptor->code(), CourierSettings::ENABLED);
            $keys[] = $this->settings->key($descriptor->code(), CourierSettings::MAP_ENABLED);
        }

        return $keys;
    }
}
