<?php

namespace EasyCo\Shipments\Providers;

use EasyCo\Shipments\Contracts\ShipmentRepository;
use EasyCo\Shipments\Persistence\Eloquent\EloquentShipmentRepository;
use Illuminate\Support\ServiceProvider;

class ShipmentsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(ShipmentRepository::class, EloquentShipmentRepository::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
    }
}
