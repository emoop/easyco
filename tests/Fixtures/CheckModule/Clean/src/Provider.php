<?php

namespace Tests\Fixtures\CheckModule\Clean\src;

use EasyCo\Modules\ModulePoints;
use EasyCo\Shipping\Carrier\CarrierCapability;
use EasyCo\Shipping\Carrier\CarrierRegistration;
use EasyCo\Shipping\Carrier\CarrierRegistry;
use Illuminate\Support\ServiceProvider;

final class Provider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadViewsFrom(dirname(__DIR__).'/resources/views', 'check-clean');

        $this->app->make(CarrierRegistry::class)->addCapability('econt', CarrierCapability::LABEL);
        $this->app->bind(CarrierRegistration::panelKey('econt'), static fn (): string => 'check-clean::panel');

        $points = $this->app->make(ModulePoints::class);
        $points->provide('check-clean', ModulePoints::PANEL, 'econt', 'things.make');
    }
}
