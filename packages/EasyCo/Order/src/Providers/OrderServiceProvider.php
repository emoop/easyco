<?php

namespace EasyCo\Order\Providers;

use EasyCo\Order\Contracts\OrderRepository;
use EasyCo\Order\Contracts\PhoneKeyReader;
use EasyCo\Order\Persistence\Eloquent\EloquentOrderRepository;
use EasyCo\Order\StoredPhoneKeyReader;
use Illuminate\Support\ServiceProvider;

class OrderServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(OrderRepository::class, EloquentOrderRepository::class);
        // VAL-3: the app rebinds this to the reader that knows the phone library and the delivery country (App\Services\PhoneKeys).
        $this->app->bindIf(PhoneKeyReader::class, StoredPhoneKeyReader::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
    }
}
