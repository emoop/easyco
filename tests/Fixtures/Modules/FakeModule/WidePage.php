<?php

namespace Tests\Fixtures\Modules\FakeModule;

/** A page that tries to WIDEN access: its own canAccess() says yes to everyone. The core's gate must still say no to staff without the permission. */
final class WidePage extends GatedPage
{
    protected static ?string $slug = 'fake-wide-page';

    public static function canAccess(): bool
    {
        return true;
    }
}
