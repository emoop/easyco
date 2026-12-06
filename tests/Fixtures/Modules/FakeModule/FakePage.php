<?php

namespace Tests\Fixtures\Modules\FakeModule;

use Filament\Pages\Page;

/** A Filament page of the fixture module (never rendered by the tests: only its presence in the panel is). */
final class FakePage extends Page
{
    protected static ?string $slug = 'fake-module-page';
}
