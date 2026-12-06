<?php

namespace Tests\Fixtures\Modules\FakeModule;

use Illuminate\Support\ServiceProvider;

/** A module provider that fails when registered: the shop must still boot. */
final class ThrowingProvider extends ServiceProvider
{
    public function register(): void
    {
        throw new \RuntimeException('provider failed on purpose');
    }
}
