<?php

namespace Tests\Fixtures\Modules\FakeModule;

/** A page that NARROWS access: its own canAccess() says no. Even a staff member the core's gate lets in is refused. */
final class NarrowPage extends GatedPage
{
    protected static ?string $slug = 'fake-narrow-page';

    public static function canAccess(): bool
    {
        return false;
    }
}
