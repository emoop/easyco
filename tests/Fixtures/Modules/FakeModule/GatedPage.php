<?php

namespace Tests\Fixtures\Modules\FakeModule;

use Filament\Pages\Page;

/** SEC-5d fixture: a module page that says nothing about who may open it (no canAccess()): Filament's default would be «every signed-in staff member». */
class GatedPage extends Page
{
    protected static ?string $slug = 'fake-gated-page';

    protected string $view = 'fake-module::gated';

    public function noop(): void {}
}
