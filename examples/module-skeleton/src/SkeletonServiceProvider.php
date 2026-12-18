<?php

namespace Example\Skeleton;

use EasyCo\Modules\ModulePoints;
use EasyCo\Shipping\Carrier\CarrierRegistration;
use Illuminate\Support\ServiceProvider;

/**
 * Booted by the core only while the module is installed, compatible and switched on. It binds what the module brings AND declares it as a point; the core never
 * uses a binding that is not declared (module-api.md §5).
 *
 * This skeleton brings one thing: a panel for the create-waybill form of ONE courier. It brings no assembler, so on its own the values of the panel would reach the
 * core's assembler, which ignores them: a real module adds its assembler (X2) next to the panel (module-guide.md §3).
 */
final class SkeletonServiceProvider extends ServiceProvider
{
    /**
     * The code of the courier this panel is for: your module's own courier code, written once, here. `example` is no courier of the core, so the panel is never
     * drawn and an installed skeleton changes nothing in a shop. Never copy the code of one of the core's couriers into a string: take it from a constant of the
     * courier's descriptor (module-guide.md §4).
     */
    public const COURIER = 'example';

    public function boot(): void
    {
        $this->loadViewsFrom(dirname(__DIR__).'/resources/views', 'skeleton');

        // X3: a Blade view NAME. A literal `namespace::view`, so that easyco:check-module finds the view.
        $this->app->bind(CarrierRegistration::panelKey(self::COURIER), static fn (): string => 'skeleton::panel');

        // The values the panel's fields start with (module-api.md §12.2). Only what staff have not chosen is filled; the module still validates everything it receives.
        $this->app->bind(CarrierRegistration::panelDefaultsKey(self::COURIER), static fn (): array => ['pack' => 'box']);

        // Declare the point. No feature: the module is free, so the gate is never asked. One module per point: a second module claiming the same courier's panel is refused.
        $points = $this->app->make(ModulePoints::class);
        $points->provide(Manifest::CODE, ModulePoints::PANEL, self::COURIER);
    }
}
