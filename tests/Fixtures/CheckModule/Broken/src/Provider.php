<?php

namespace Tests\Fixtures\CheckModule\Broken\src;

use EasyCo\Shipping\Carrier\CarrierRegistration;
use Illuminate\Support\ServiceProvider;

final class Provider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadViewsFrom(dirname(__DIR__).'/resources/views', 'check-broken');

        $this->app->bind(CarrierRegistration::panelKey('econt'), static fn (): string => 'check-broken::panel');
        $this->app->bind(CarrierRegistration::panelKey('speedy'), static fn (): string => 'check-broken::gone');
    }
}
