<?php

namespace Tests\Feature\Admin\Design;

use App\Filament\Design\ComponentPicker;
use App\Filament\Pages\Design\DesignScreen;
use App\Storefront\Home\HomeCatalog;
use App\Storefront\Home\HomeValidator;
use App\Storefront\ProductSummary\ProductSummaryCatalog;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportAutoInjectedAssets\SupportAutoInjectedAssets;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\BuildsShippingZones;
use Tests\TestCase;

/** DES-PICK: «+ Добави компонент» — which zones show it, what it offers, what a chosen tile does. The search itself runs in the browser (checked there). */
class DesignComponentPickerTest extends TestCase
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

    private function screen(string $zone): Testable
    {
        return Livewire::test(DesignScreen::class)->call('selectZone', $zone);
    }

    /** @return list<string> */
    private function types(Testable $screen): array
    {
        return array_column($screen->get('tree')['main']['rows'][0]['cells'][0]['items'], 'type');
    }

    private function slot(string $type): TestAction
    {
        return TestAction::make('add')->schemaComponent('slots', 'propsForm')->arguments(['type' => $type]);
    }

    /** @return array<string, list<string>> group => types */
    private function grouped(array $entries): array
    {
        return array_map(static fn (array $tiles): array => array_column($tiles, 'type'), ComponentPicker::groups($entries));
    }

    public function test_the_list_zones_show_the_button_and_the_others_do_not(): void
    {
        // DES-PICK.2: the header and the footer have it in every cell (DesignCellPickerTest)
        foreach (['home', 'summary', 'below', 'content', 'header', 'footer'] as $zone) {
            $this->assertStringContainsString('Add a component', $this->screen($zone)->html(), $zone);
        }

        foreach (['sidebar', 'notfound', 'topbar'] as $zone) {
            $this->assertStringNotContainsString('Add a component', $this->screen($zone)->html(), $zone);
        }
    }

    public function test_the_home_picker_offers_exactly_the_home_components_grouped_with_texts(): void
    {
        $screen = $this->screen('home');
        $entries = $screen->instance()->pickerEntries();

        $this->assertSame([
            'content' => ['heading', 'html_block', 'image_grid', 'hero'],
            'products' => ['product_grid', 'carousel'],
            'layout' => ['container', 'spacer'],
            'navigation' => ['tiles'],
        ], $this->grouped($entries));
        $this->assertEqualsCanonicalizing(array_keys(HomeCatalog::all()), array_column($entries, 'type'));
        $screen->mountAction('addComponent')->assertMountedActionModalSee('A heading with a line on each side.')->assertMountedActionModalSee('Navigation');
    }

    public function test_the_summary_picker_offers_what_can_still_be_added(): void
    {
        $screen = $this->screen('summary');
        $offered = array_column($screen->instance()->pickerEntries(), 'type');

        $this->assertSame(array_column($screen->instance()->palette(), 'type'), $offered);
        $this->assertSame([], array_diff($offered, array_keys(ProductSummaryCatalog::all())));
        $this->assertNotContains('title', $offered, 'the default column already has its title');
    }

    public function test_every_component_has_a_group_an_icon_and_both_descriptions(): void
    {
        foreach ([HomeCatalog::all(), ProductSummaryCatalog::all()] as $catalog) {
            foreach ($catalog as $type => $descriptor) {
                $this->assertContains($descriptor['picker']['group'] ?? null, ComponentPicker::GROUPS, $type);
                $this->assertNotNull(svg($descriptor['picker']['icon']), $type);

                foreach (['bg', 'en'] as $locale) {
                    $this->assertTrue(trans()->hasForLocale($descriptor['picker']['description'], $locale), "{$type} {$locale}");
                }
            }
        }
    }

    public function test_a_component_without_metadata_is_offered_under_other(): void
    {
        $groups = ComponentPicker::groups([['type' => 'promo', 'label' => 'Promo'], ['type' => 'x', 'label' => 'X', 'picker' => ['group' => 'nonsense']]]);

        $this->assertSame(['other'], array_keys($groups));
        $this->assertSame(['promo', 'x'], array_column($groups['other'], 'type'));
        $this->assertSame(ComponentPicker::DEFAULT_ICON, $groups['other'][0]['icon']);
    }

    public function test_a_chosen_tile_is_added_at_the_end_and_its_settings_open(): void
    {
        $screen = $this->screen('home')->call('addNode', 'heading')->set('props.settings.text', 'First');
        $screen->call('selectLayout', 'main');
        $screen->callAction('addComponent', arguments: ['type' => 'tiles']);

        $this->assertSame(['heading', 'tiles'], $this->types($screen));
        $items = $screen->get('tree')['main']['rows'][0]['cells'][0]['items'];
        $screen->assertSet('selected', ['kind' => 'node', 'id' => $items[1]['id']]);
        $this->assertSame('First', $items[0]['settings']['text']);
    }

    public function test_a_type_the_zone_does_not_allow_is_not_added_and_is_refused_on_save(): void
    {
        $screen = $this->screen('home')->callAction('addComponent', arguments: ['type' => 'purchase']);

        $this->assertSame([], $this->types($screen));
        [, $errors] = HomeValidator::validate(['spacing' => HomeCatalog::DEFAULT_SPACING, 'sections' => [['type' => 'purchase', 'settings' => []]]]);
        $this->assertNotSame([], $errors);

        $below = $this->screen('below')->callAction($this->slot('hero'));
        $this->assertSame([], (array) $below->get('props.slots'));
        $below->set('props.slots', ['a' => ['type' => 'hero', 'heading' => '']])->call('apply');
        $this->assertNotContains('hero', array_column($below->get('tree')['values']['slots'], 'type'));
    }

    public function test_a_chosen_tile_appends_a_slot_below_the_gallery(): void
    {
        $screen = $this->screen('below');

        foreach (['tabs', 'html_block'] as $type) {
            $screen->callAction($this->slot($type));
        }

        $this->assertSame(['tabs', 'html_block'], array_column(array_values($screen->get('props.slots')), 'type'));
        $screen->assertSet('panelDirty', true);
    }

    public function test_a_chosen_tile_fills_the_empty_slot_below_a_list_page(): void
    {
        $screen = $this->screen('content');
        $screen->callAction(TestAction::make('pickBottom')->schemaComponent('categories.default.bottomPicker', 'propsForm')->arguments(['type' => 'carousel']));

        $screen->assertSet('props.categories.default.bottom_type', 'carousel')->assertSet('panelDirty', true);
    }
}
