<?php

namespace Tests\Fixtures\Modules\SecondModule;

use EasyCo\Modules\ModulePoints;
use EasyCo\Shipping\Carrier\CarrierRegistration;
use Illuminate\Support\ServiceProvider;

/** Binds what the fake module binds (its own marker under each key) and declares the same seats for `$courier`: the case VAL-2e settles. */
final class SecondProvider extends ServiceProvider
{
    public static string $courier = 'boxnow';

    public function register(): void
    {
        $this->app->bind(CarrierRegistration::assemblerKey(self::$courier), SecondAssembler::class);
        $this->app->bind(CarrierRegistration::panelKey(self::$courier), static fn (): string => 'second-module::panel');
        $this->app->bind(CarrierRegistration::panelDefaultsKey(self::$courier), static fn (): array => ['second' => 1]);

        $points = $this->app->make(ModulePoints::class);
        $points->provide('second-module', ModulePoints::ASSEMBLER, self::$courier, 'things.make');
        $points->provide('second-module', ModulePoints::PANEL, self::$courier, 'things.make');
        $points->provide('second-module', ModulePoints::ADDRESS_ORDERS, self::$courier, 'things.make');
    }
}
