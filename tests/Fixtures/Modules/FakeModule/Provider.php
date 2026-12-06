<?php

namespace Tests\Fixtures\Modules\FakeModule;

use Illuminate\Support\ServiceProvider;

/** Counts how often the core registered and booted it: a disabled or incompatible module must leave both at zero. */
final class Provider extends ServiceProvider
{
    public static int $registered = 0;

    public static int $booted = 0;

    public function register(): void
    {
        self::$registered++;
        $this->app->bind('fake-module.marker', static fn (): string => 'registered');
    }

    public function boot(): void
    {
        self::$booted++;
    }
}
