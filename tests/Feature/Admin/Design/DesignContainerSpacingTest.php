<?php

namespace Tests\Feature\Admin\Design;

use App\Content\HtmlBlocks\HtmlBlockModel;
use App\Filament\Pages\Design\DesignScreen;
use App\Settings\Contracts\SiteSettingsRepository;
use App\Storefront\Below\BelowSlots;
use App\Storefront\Below\BelowStore;
use App\Storefront\Home\ContainerBlock;
use App\Storefront\Home\HomeCompiler;
use App\Storefront\Home\HomeDrafts;
use App\Storefront\Home\HomeValidator;
use App\Storefront\Home\SpacerBlock;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportAutoInjectedAssets\SupportAutoInjectedAssets;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\BuildsShippingZones;
use Tests\Feature\Storefront\BuildsStorefrontCatalog;
use Tests\TestCase;

/** DES-CONT.2: containers touch, a top and a bottom padding, «Разделител», underlined links and the contrast hint. */
class DesignContainerSpacingTest extends TestCase
{
    use BuildsShippingZones;
    use BuildsStorefrontCatalog;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        SupportAutoInjectedAssets::$hasRenderedAComponentThisRequest = false;
        Storage::fake('public');
        $this->withoutVite();
        app()->setLocale('en');
    }

    private static function heading(string $text, array $settings = []): array
    {
        return ['type' => 'heading', 'settings' => ['text' => $text] + $settings];
    }

    private static function container(array $children, array $settings = []): array
    {
        return ['type' => 'container', 'settings' => $settings + ['bg' => 'primary'], 'children' => $children];
    }

    private static function spacer(array $settings = []): array
    {
        return ['type' => 'spacer', 'settings' => $settings];
    }

    private static function layout(array ...$sections): array
    {
        return ['spacing' => '32', 'sections' => $sections];
    }

    private function home(array ...$sections): string
    {
        app(HomeCompiler::class)->publish(self::layout(...$sections), app(SiteSettingsRepository::class));

        return $this->get('/')->assertOk()->getContent();
    }

    private function screen(string $zone): Testable
    {
        $this->actingAsStaff('Administrator');

        return Livewire::test(DesignScreen::class)->call('selectZone', $zone);
    }

    /** The classes of every section and spacer of the page, in the order of the markup. @return list<string> */
    private static function sections(string $html): array
    {
        preg_match_all('/<(?:section|div) class="(sf-hp-section [^"]*)"/', $html, $m);

        return $m[1];
    }

    private static function css(): string
    {
        return str_replace("\r\n", "\n", (string) file_get_contents(resource_path('css/storefront.css')));
    }

    public function test_containers_have_no_page_gap_around_them(): void
    {
        [$first, , $second] = self::sections($this->home(self::container([self::heading('A')]), self::container([self::heading('B')], ['spacing' => '96'])));
        $this->assertStringNotContainsString('sf-hp-flush', $first, 'the first section has no gap anyway');
        $this->assertStringContainsString('sf-hp-flush-d sf-hp-flush-m', $second);
        $this->assertStringNotContainsString('sf-hp-mt-', $second, 'a stored spacing above on a container is ignored');

        $classes = self::sections($this->home(self::heading('A'), self::container([self::heading('B')]), self::heading('C'), self::heading('D')));
        [$a, $box, , $c, $d] = $classes;
        $this->assertStringNotContainsString('sf-hp-flush', $a.$d);
        $this->assertStringContainsString('sf-hp-flush-d sf-hp-flush-m', $box);
        $this->assertStringContainsString('sf-hp-flush-d sf-hp-flush-m', $c);

        // the merchant's own spacing above still applies after a container
        $after = self::sections($this->home(self::container([self::heading('B')]), self::heading('C', ['spacing' => '48'])))[2];
        $this->assertSame('sf-hp-section sf-hp-heading sf-hp-mt-48', $after);

        // hidden on a phone: there the two headings keep the page's gap
        $c = self::sections($this->home(self::heading('A'), self::container([self::heading('B')], ['phone' => false]), self::heading('C')))[3];
        $this->assertSame('sf-hp-section sf-hp-heading sf-hp-flush-d', $c);
    }

    public function test_a_page_without_a_container_or_inside_one_without_a_spacer_is_marked_nowhere(): void
    {
        $this->assertStringNotContainsString('sf-hp-flush', $this->home(self::heading('A'), self::spacer(), self::heading('B', ['spacing' => '8'])));
        $this->assertStringNotContainsString('sf-hp-flush', $this->home(self::container([self::heading('A'), self::heading('B')])));

        $css = self::css();
        $this->assertStringContainsString('.sf-hp-section.sf-hp-flush-m { margin-top: 0; }', $css);
        $this->assertStringContainsString('.sf-hp-section.sf-hp-flush-d { margin-top: 0; }', $css);
    }

    /** The heading's own outer margins would show the page between two containers. */
    public function test_a_heading_next_to_a_container_has_no_outer_margin_on_that_side(): void
    {
        $css = self::css();

        foreach (['d', 'm'] as $device) {
            $this->assertStringContainsString(".sf-hp-container:not(.sf-ct-hide-{$device}) + .sf-hp-heading .sf-hp-heading-row { margin-top: 0; }", $css);
            $this->assertStringContainsString(".sf-hp-heading:has(+ .sf-hp-container:not(.sf-ct-hide-{$device})) .sf-hp-heading-row { margin-bottom: 0; }", $css);
        }

        $this->assertStringContainsString('.sf-ct .sf-spacer + .sf-hp-heading .sf-hp-heading-row { margin-top: 0; }', $css);
        $this->assertStringContainsString('.sf-ct .sf-hp-heading:has(+ .sf-spacer) .sf-hp-heading-row { margin-bottom: 0; }', $css);
    }

    public function test_each_padding_has_its_class_and_the_old_field_is_both_sides(): void
    {
        foreach (ContainerBlock::PAD as $value) {
            $classes = ContainerBlock::classes(['pad_top' => $value, 'pad_bottom' => $value]);
            $this->assertStringContainsString("sf-ct-pt-{$value} sf-ct-pb-{$value} ", $classes);
        }

        // with a background «none» is S, on that side only
        // DES-CONT.3: «Без» is 0 with or without a background
        $this->assertStringContainsString('sf-ct-pt-0 sf-ct-pb-2xl ', ContainerBlock::classes(['bg' => 'primary', 'pad_top' => '0', 'pad_bottom' => '2xl']));
        $this->assertStringContainsString('sf-ct-pt-0 sf-ct-pb-0 ', ContainerBlock::classes(['bg' => 'primary']));
        $this->assertStringContainsString('sf-ct-pt-0 sf-ct-pb-0 ', ContainerBlock::classes(['bg' => 'none']));
        $this->assertStringContainsString('sf-ct-pt-m sf-ct-pb-m ', ContainerBlock::classes(['pad_y' => 'm']));

        $old = ['type' => 'container', 'settings' => ['pad_y' => 'l'], 'children' => []];
        [$home, $errors] = HomeValidator::validate(self::layout($old));
        $this->assertSame([], $errors);
        [$below, $belowErrors] = BelowSlots::validate(['slots' => [$old]]);
        $this->assertSame([], $belowErrors);

        foreach ([$home['sections'][0]['settings'], $below['slots'][0]['settings']] as $settings) {
            $this->assertSame(['l', 'l'], [$settings['pad_top'], $settings['pad_bottom']]);
            $this->assertArrayNotHasKey('pad_y', $settings);
        }

        foreach ([['pad_top' => 'xxl'], ['pad_bottom' => '16'], ['pad_y' => 'xl']] as $bad) {
            $box = ['type' => 'container', 'settings' => $bad, 'children' => []];
            $this->assertNotSame([], HomeValidator::validate(self::layout($box))[1], json_encode($bad));
            $this->assertNotSame([], BelowSlots::validate(['slots' => [$box]])[1], json_encode($bad));
        }
    }

    public function test_no_component_has_an_outer_margin_inside_a_container(): void
    {
        $css = self::css();

        foreach ([
            '.sf-ct .sf-lp-slot-bottom:first-child { margin-block-start: 0; }',
            '.sf-ct .sf-lp-slot-bottom:last-child { margin-block-end: 0; }',
            '.sf-ct .sf-hp-heading:first-child .sf-hp-heading-row { margin-top: 0; }',
            '.sf-ct .sf-hp-heading:last-child .sf-hp-heading-row { margin-bottom: 0; }',
            '.sf-ct :is(.sf-hp-html, .sf-hb) > :first-child { margin-top: 0; }',
            '.sf-ct :is(.sf-hp-html, .sf-hb) > :last-child { margin-bottom: 0; }',
            '.sf-ct .sf-ptab-panel { padding-bottom: 0; }',
            '.sf-ct .sf-ptab-panel > :last-child { margin-bottom: 0; }',
        ] as $rule) {
            $this->assertStringContainsString($rule, $css);
        }
    }

    public function test_the_stylesheet_has_the_padding_values(): void
    {
        [$phone, $desktop] = explode('@media (min-width: 48rem)', substr(self::css(), strpos(self::css(), '.sf-ct-pt-0 {')), 2);

        foreach (['xs' => '0.5', 's' => '1', 'm' => '2', 'l' => '2.5', 'xl' => '3', '2xl' => '4'] as $size => $rem) {
            $this->assertStringContainsString(".sf-ct-pt-{$size} { padding-top: {$rem}rem; }", $phone);
            $this->assertStringContainsString(".sf-ct-pb-{$size} { padding-bottom: {$rem}rem; }", $phone);
        }

        foreach (['l' => '3', 'xl' => '4.5', '2xl' => '6'] as $size => $rem) {
            $this->assertStringContainsString(".sf-ct-pt-{$size} { padding-top: {$rem}rem; }", $desktop);
            $this->assertStringContainsString(".sf-ct-pb-{$size} { padding-bottom: {$rem}rem; }", $desktop);
        }
    }

    public function test_a_spacer_is_offered_in_both_zones_and_inside_a_container(): void
    {
        $home = $this->screen('home');
        $this->assertContains('spacer', array_column($home->instance()->pickerEntries(), 'type'));
        $home->callAction('addComponent', arguments: ['type' => 'container']);
        $id = $home->get('tree')['main']['rows'][0]['cells'][0]['items'][0]['id'];
        $this->assertContains('spacer', array_column($home->instance()->pickerEntries($id), 'type'));
        $home->callAction('addComponent', arguments: ['type' => 'spacer', 'container' => $id])->set('props.settings.height', '64')->call('apply')->assertHasNoErrors();
        $stored = HomeDrafts::draft()['sections'][0]['children'][0];
        $this->assertSame(['spacer', '64', 'same'], [$stored['type'], $stored['settings']['height'], $stored['settings']['height_phone']]);

        $below = $this->screen('below');
        $below->callAction(TestAction::make('add')->schemaComponent('slots', 'propsForm')->arguments(['type' => 'spacer']));
        $below->callAction(TestAction::make('add')->schemaComponent('slots', 'propsForm')->arguments(['type' => 'container']));
        $key = array_key_last($below->get('props.slots'));
        $below->callAction(TestAction::make('add')->schemaComponent("slots.{$key}.children", 'propsForm')->arguments(['type' => 'spacer']));
        $below->call('apply')->assertHasNoErrors();

        $slots = $below->get('tree')['values']['slots'];
        $this->assertSame(['spacer', 'container'], array_column($slots, 'type'));
        $this->assertSame(['show' => true, 'height' => '32', 'height_phone' => 'same'], $slots[0]['settings']);
        $this->assertSame(['spacer'], array_column($slots[1]['children'], 'type'));
        $this->assertSame($slots, $this->screen('below')->call('apply')->assertHasNoErrors()->get('tree')['values']['slots']);
    }

    public function test_the_spacers_heights_and_what_is_refused(): void
    {
        foreach (SpacerBlock::HEIGHTS as $height) {
            $this->assertSame("sf-spacer sf-spacer-h-{$height}", SpacerBlock::classes(['height' => $height]));
            $this->assertSame("sf-spacer sf-spacer-h-32 sf-spacer-m-{$height}", SpacerBlock::classes(['height_phone' => $height]));
            $this->assertStringContainsString(".sf-spacer-h-{$height} { height: {$height}px; }", self::css());
            $this->assertStringContainsString(".sf-spacer-m-{$height} { height: {$height}px; }", self::css());
        }

        foreach ([['height' => '10'], ['height' => 'same'], ['height_phone' => '200'], ['color' => 'primary']] as $bad) {
            $this->assertNotSame([], HomeValidator::validate(self::layout(self::spacer($bad)))[1], json_encode($bad));
            $this->assertNotSame([], BelowSlots::validate(['slots' => [self::spacer($bad)]])[1], json_encode($bad));
        }

        // no heading below the gallery; nothing of a listing page's template
        $this->assertNotSame([], BelowSlots::validate(['slots' => [self::spacer() + ['heading' => 'X']]])[1]);
        $this->assertNotSame([], HomeValidator::validate(self::layout(self::spacer()), true)[1]);
        // reading: a bad height is the default, the page stays
        [$clean, $errors] = HomeValidator::validateForRead(self::layout(self::spacer(['height' => '10'])));
        $this->assertSame([[], '32'], [$errors, $clean['sections'][0]['settings']['height']]);
        $this->assertSame([], BelowSlots::read(['slots' => [self::spacer(['height' => '10'])]])['slots']);
        // it counts towards the list's maximum
        $this->assertNotSame([], HomeValidator::validate(self::layout(...array_fill(0, 13, self::spacer())))[1]);
        $this->assertNotSame([], BelowSlots::validate(['slots' => array_fill(0, 7, self::spacer())])[1]);
    }

    public function test_a_spacer_is_one_empty_element_and_fills_a_container_of_its_own(): void
    {
        $html = $this->home(self::container([self::spacer(['height' => '64', 'height_phone' => '16'])]), self::spacer(['show' => false]));

        $this->assertStringContainsString('<div class="sf-hp-section sf-hp-spacer sf-spacer sf-spacer-h-64 sf-spacer-m-16" aria-hidden="true"></div>', $html);
        $this->assertStringContainsString('sf-hp-container', $html);
        $this->assertSame(1, substr_count($html, 'sf-hp-spacer'));
        $this->assertDoesNotMatchRegularExpression('/<main.*\sstyle=.*<\/main>/s', $html);

        // inside a container: no gap before or after it
        [, $a, $space, $b] = self::sections($this->home(self::container([self::heading('A'), self::spacer(), self::heading('B')])));
        $this->assertStringNotContainsString('sf-hp-flush', $a);
        $this->assertStringContainsString('sf-hp-flush-d sf-hp-flush-m', $space);
        $this->assertStringContainsString('sf-hp-flush-d sf-hp-flush-m', $b);
    }

    public function test_the_slots_below_the_gallery_touch_around_a_container(): void
    {
        config(['app.url' => 'https://shop.test']);
        $this->fakePublicDiskWithUrl('https://cdn.test/storage');
        $this->seedPricing();
        $this->makeCategory(1, 'Clothing', 'clothing');
        $this->makeProduct(1, ['categories' => [1], 'name' => 'P1', 'slug' => 'p1', 'price' => '10.00', 'stock' => 3, 'timeline' => '2026-01-01 10:00:00']);
        $block = HtmlBlockModel::query()->create(['title' => 'B', 'body' => '<p>In</p>'])->id;
        $html = ['type' => 'html_block', 'html_block' => $block];
        [$set, $errors] = BelowSlots::validate(['slots' => [
            ['type' => 'container', 'children' => [self::spacer(['height' => '64'])]],
            ['type' => 'container', 'children' => [$html]],
            $html,
            self::spacer(['height' => '8']),
        ]]);
        $this->assertSame([], $errors);
        BelowStore::publish($set);

        $page = $this->get('/product/p1')->assertOk()->getContent();
        preg_match('/<div class="sf-below">.*?<\/main>/s', $page, $m);
        $below = trim((string) preg_replace(['/\s+/', '/> </'], [' ', '><'], $m[0] ?? ''));

        $this->assertSame(2, substr_count($below, '<div class="sf-below-container '));
        $this->assertStringContainsString('<div class="sf-lp-slot-bottom sf-spacer sf-spacer-h-64" aria-hidden="true"></div></div><div class="sf-below-container ', $below);
        $this->assertStringContainsString('<div class="sf-lp-slot-bottom sf-spacer sf-spacer-h-8" aria-hidden="true"></div>', $below);

        $css = self::css();
        $this->assertStringNotContainsString('.sf-below-container.sf-ct { margin-block-start', $css);
        $this->assertStringContainsString('.sf-below-container:not(.sf-ct-hide-m) + .sf-lp-slot-bottom { margin-block-start: 0; }', $css);
        $this->assertStringContainsString('.sf-below-container:not(.sf-ct-hide-d) + .sf-lp-slot-bottom { margin-block-start: 0; }', $css);
        $this->assertStringContainsString('.sf-below-container > .sf-spacer, .sf-below-container > .sf-spacer + .sf-lp-slot-bottom { margin-block-start: 0; }', $css);
    }

    public function test_links_in_a_coloured_container_are_underlined_and_buttons_are_not(): void
    {
        $this->assertStringContainsString(".sf-ct:is(.sf-ct-has-bg, .sf-ct-ink) a:not(.sf-card a, .sf-pc-link, .sf-hp-tile-link, .sf-car-link, [class*='button'], [class*='btn']) { color: inherit; text-decoration: underline; }", self::css());
    }

    public function test_the_contrast_hint(): void
    {
        $theme = ['text' => '#171717', 'primary' => '#171717'];
        $this->assertTrue(ContainerBlock::lowContrast('light', 'custom', '#f2f2f2', $theme));
        $this->assertTrue(ContainerBlock::lowContrast('dark', 'primary', null, $theme));
        $this->assertFalse(ContainerBlock::lowContrast('auto', 'custom', '#f2f2f2', $theme));
        $this->assertFalse(ContainerBlock::lowContrast('light', 'custom', '#102040', $theme));
        $this->assertFalse(ContainerBlock::lowContrast('light', 'none', null, $theme));

        $hint = 'The text may be hard to read on this background.';
        $screen = $this->screen('home')->callAction('addComponent', arguments: ['type' => 'container']);
        $screen->set('props.settings.bg', 'custom')->set('props.settings.bg_custom', '#f2f2f2')->assertDontSee($hint);
        $screen->set('props.settings.text_color', 'light')->assertSee($hint);
        $screen->set('props.settings.text_color', 'dark')->assertDontSee($hint);
        // only a hint
        $screen->set('props.settings.text_color', 'light')->call('apply')->assertHasNoErrors();
    }
}
