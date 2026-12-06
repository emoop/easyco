<?php

namespace Tests\Feature\Admin\Design;

use App\Filament\Design\ComponentPicker;
use App\Filament\Pages\Design\DesignScreen;
use App\Filament\Design\Zones\FooterZone;
use App\Filament\Design\Zones\HeaderZone;
use App\Storefront\Design\ComponentRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportAutoInjectedAssets\SupportAutoInjectedAssets;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\BuildsShippingZones;
use Tests\TestCase;

/** DES-PICK.2: «+ Добави компонент» in every cell of the header and the footer; the old component bar is gone. */
class DesignCellPickerTest extends TestCase
{
    use BuildsShippingZones;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        SupportAutoInjectedAssets::$hasRenderedAComponentThisRequest = false;
        $this->withoutVite();
        app()->setLocale('en');
        $this->actingAsStaff('Administrator');
    }

    private function screen(string $zone, ?string $device = null): Testable
    {
        $screen = Livewire::test(DesignScreen::class)->call('selectZone', $zone);

        return $device === null ? $screen : $screen->call('setDevice', $device);
    }

    /** @return list<array<string, mixed>> the cells of the layout on screen */
    private function cells(Testable $screen, string $layout): array
    {
        return array_merge(...array_map(static fn (array $row): array => $row['cells'], $screen->get('tree')[$layout]['rows']));
    }

    private function cell(Testable $screen, string $layout, string $id): array
    {
        return collect($this->cells($screen, $layout))->firstWhere('id', $id);
    }

    private function add(Testable $screen, string $cell, string $type): Testable
    {
        return $screen->callAction('addComponent', arguments: ['cell' => $cell, 'type' => $type]);
    }

    public function test_every_cell_of_the_header_and_the_footer_has_its_button_and_no_zone_has_the_bar(): void
    {
        foreach ([['header', 'desktop'], ['header', 'mobile'], ['footer', 'upper']] as [$zone, $layout]) {
            $screen = $this->screen($zone, $layout === 'upper' ? null : $layout);
            $html = $screen->html();

            $this->assertSame(count($this->cells($screen, $layout)), substr_count($html, 'data-ds-add="'), "{$zone} {$layout}");
            $this->assertStringContainsString('aria-label="Add a component to row 1, cell 1"', $html);
        }

        foreach (['header', 'footer', 'home', 'summary', 'sidebar', 'topbar', 'notfound', 'content', 'below', 'checkout'] as $zone) {
            $this->assertStringNotContainsString('ds-palette', $this->screen($zone)->html(), $zone);
        }
    }

    public function test_the_phones_menu_drawer_has_its_own_button(): void
    {
        $this->assertStringContainsString('aria-label="Add a component to the phone menu"', $this->screen('header', 'mobile')->html());
    }

    public function test_a_cells_picker_offers_exactly_what_that_cell_allows(): void
    {
        $screen = $this->screen('header', 'desktop');
        $page = $screen->instance();

        foreach ($this->cells($screen, 'desktop') as $cell) {
            $entries = $page->pickerEntries(null, $cell['id']);
            $this->assertSame(array_column($page->zoneObject()->palette($screen->get('tree'), 'desktop', $cell['id']), 'type'), array_column($entries, 'type'));
            $this->assertEqualsCanonicalizing(array_keys(ComponentRegistry::for('header')), array_column($entries, 'type'));
        }

        // the drawer takes fewer
        $mobile = $this->screen('header', 'mobile');
        $drawer = array_column($mobile->instance()->pickerEntries(null, HeaderZone::DRAWER_CELL), 'type');
        $this->assertNotContains('account', $drawer);
        $this->assertLessThan(count(ComponentRegistry::for('header')), count($drawer));

        // a cell that is not in the layout offers nothing
        $this->assertSame([], $page->pickerEntries(null, 'nope'));
        $this->assertSame([], $page->pickerEntries());
    }

    public function test_a_chosen_tile_is_added_at_the_end_of_that_cell_only_and_its_settings_open(): void
    {
        $screen = $this->screen('header', 'desktop');
        $cells = $this->cells($screen, 'desktop');
        $target = $cells[1]['id'];
        $before = array_map(static fn (array $c): array => array_column($c['items'], 'type'), $cells);

        $this->add($screen, $target, 'text');

        $after = $this->cells($screen, 'desktop');
        $items = $this->cell($screen, 'desktop', $target)['items'];

        $this->assertSame([...$before[1], 'text'], array_column($items, 'type'));
        $this->assertSame($before[0], array_column($after[0]['items'], 'type'));
        $this->assertSame($before[2], array_column($after[2]['items'], 'type'));
        $screen->assertSet('selected', ['kind' => 'node', 'id' => end($items)['id']]);

        // the footer: an HTML block into a column
        $footer = $this->screen('footer');
        $column = $this->cells($footer, 'upper')[0]['id'];
        $this->add($footer, $column, 'html_block');
        $this->assertSame('html_block', collect($this->cell($footer, 'upper', $column)['items'])->last()['type']);
    }

    public function test_a_component_at_its_most_is_offered_disabled_and_refused_when_posted(): void
    {
        $screen = $this->screen('header', 'desktop');
        $cell = $this->cells($screen, 'desktop')[0]['id'];
        $logos = static fn (Testable $s): int => collect(array_merge(...array_column($s->get('tree')['desktop']['rows'], 'cells')))->flatMap(fn (array $c) => $c['items'])->where('type', 'logo')->count();

        if ($logos($screen) === 0) {
            $this->add($screen, $cell, 'logo');
        }

        $this->assertSame(1, $logos($screen));
        $logo = collect($screen->instance()->pickerEntries(null, $cell))->firstWhere('type', 'logo');
        $this->assertNotNull($logo['reason']);

        $this->add($screen, $cell, 'logo');
        $this->assertSame(1, $logos($screen), 'a second logo is refused by the server');
    }

    public function test_a_type_the_cell_does_not_allow_is_refused_on_add_and_on_save(): void
    {
        $screen = $this->screen('header', 'mobile');
        $before = json_encode($screen->get('tree'));

        $this->add($screen, HeaderZone::DRAWER_CELL, 'account');
        $this->add($screen, HeaderZone::DRAWER_CELL, 'nonsense');
        $this->add($screen, 'no-such-cell', 'text');
        $this->assertSame($before, json_encode($screen->get('tree')));

        $zone = new HeaderZone;
        $tree = $screen->get('tree');
        $tree['mobile']['rows'][0]['cells'][0]['items'][] = ['id' => 'nbogus001', 'type' => 'nonsense', 'settings' => []];
        try {
            $errors = $zone->validate($tree);
        } catch (\Throwable $e) {
            $errors = [$e->getMessage()];
        }
        $this->assertNotSame([], $errors, 'a type the cell does not allow is refused on save');

        $footer = $this->screen('footer');
        $this->add($footer, $this->cells($footer, 'upper')[0]['id'], 'nonsense');
        $this->assertNotContains('nonsense', array_column(array_merge(...array_column($this->cells($footer, 'upper'), 'items')), 'type'));
    }

    public function test_every_header_and_footer_component_has_a_group_an_icon_and_both_descriptions(): void
    {
        foreach ([[new HeaderZone, 'header'], [new FooterZone, 'footer']] as [$zone, $key]) {
            foreach (array_keys(ComponentRegistry::for($key)) as $type) {
                $meta = $zone->pickerMeta($type);
                $this->assertContains($meta['group'] ?? null, ComponentPicker::GROUPS, "{$key} {$type}");
                $this->assertNotNull(svg($meta['icon']), "{$key} {$type}");

                foreach (['bg', 'en'] as $locale) {
                    $this->assertTrue(trans()->hasForLocale($meta['description'], $locale), "{$key} {$type} {$locale}");
                }
            }

            $this->assertSame([], $zone->pickerMeta('some_extension'));
        }
    }

    public function test_the_picker_opens_for_a_cell_with_its_groups(): void
    {
        $screen = $this->screen('header', 'desktop');
        $cell = $this->cells($screen, 'desktop')[0]['id'];

        $screen->mountAction('addComponent', ['cell' => $cell])->assertMountedActionModalSee('Navigation')->assertMountedActionModalSee('A search field.');
    }
}
