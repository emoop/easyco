<?php

namespace Tests\Feature\Admin\Design;

use App\Content\HtmlBlocks\HtmlBlockModel;
use App\Filament\Pages\Design\DesignScreen;
use App\Settings\AppearanceSettings;
use App\Settings\Contracts\SiteSettingsRepository;
use App\Storefront\Appearance\AppearanceCompiler;
use App\Storefront\Below\BelowSlots;
use App\Storefront\Home\ContainerBlock;
use App\Storefront\Home\HomeCompiler;
use App\Storefront\Home\HomeDrafts;
use App\Storefront\Home\HomeValidator;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportAutoInjectedAssets\SupportAutoInjectedAssets;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\BuildsShippingZones;
use Tests\TestCase;

/** DES-CONT: «Контейнер»: its rules, the picker, the editor and what the shop prints. */
class DesignContainerTest extends TestCase
{
    use BuildsShippingZones;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        SupportAutoInjectedAssets::$hasRenderedAComponentThisRequest = false;
        Storage::fake('public');
        $this->withoutVite();
        app()->setLocale('en');
    }

    private static function heading(string $text): array
    {
        return ['type' => 'heading', 'settings' => ['text' => $text]];
    }

    /** @param list<array<string, mixed>> $children */
    private static function container(array $children, array $settings = []): array
    {
        return ['type' => 'container', 'settings' => $settings, 'children' => $children];
    }

    private static function layout(array ...$sections): array
    {
        return ['spacing' => '32', 'sections' => $sections];
    }

    private function publish(array $layout): void
    {
        app(HomeCompiler::class)->publish($layout, app(SiteSettingsRepository::class));
    }

    private function screen(string $zone): Testable
    {
        $this->actingAsStaff('Administrator');

        return Livewire::test(DesignScreen::class)->call('selectZone', $zone);
    }

    /** @return list<array<string, mixed>> */
    private function items(Testable $screen): array
    {
        return $screen->get('tree')['main']['rows'][0]['cells'][0]['items'];
    }

    public function test_a_container_with_children_is_accepted(): void
    {
        [$clean, $errors] = HomeValidator::validate(self::layout(self::container([self::heading('A'), self::heading('B')], ['bg' => 'custom', 'bg_custom' => '#112233', 'line_top' => true, 'pad_x' => '4'])));

        $this->assertSame([], $errors);
        $this->assertSame(['heading', 'heading'], array_column($clean['sections'][0]['children'], 'type'));
    }

    public function test_what_the_validators_refuse(): void
    {
        $bad = [
            'nested' => self::container([self::container([])]),
            'unknown setting' => self::container([], ['shadow' => 'x']),
            'unknown key' => self::container([]) + ['extra' => 1],
            'padding' => self::container([], ['pad_x' => '5']),
            'thickness' => self::container([], ['line_top' => true, 'line_top_size' => '9']),
            'palette' => self::container([], ['bg' => 'red']),
            'short colour' => self::container([], ['bg' => 'custom', 'bg_custom' => '#123']),
            'dark colour' => self::container([], ['bg' => 'primary', 'bg_dark' => 'url(x)']),
            'missing colour' => self::container([], ['bg' => 'custom']),
        ];

        foreach ($bad as $name => $section) {
            [, $errors] = HomeValidator::validate(self::layout($section));
            $this->assertNotSame([], $errors, "home: {$name}");
            [, $errors] = BelowSlots::validate(['slots' => [($name === 'nested' ? ['type' => 'container', 'children' => [['type' => 'container']]] : $section + ['heading' => ''])]]);
            $this->assertNotSame([], $errors, "below: {$name}");
        }

        // not a thing of a listing page's template
        [, $errors] = HomeValidator::validate(self::layout(self::container([])), true);
        $this->assertNotSame([], $errors);
    }

    public function test_the_limits_of_a_type_count_inside_containers_too(): void
    {
        $carousel = ['type' => 'carousel', 'settings' => []];
        [, $errors] = HomeValidator::validate(self::layout($carousel, self::container([$carousel, $carousel])));

        $this->assertSame(['sections.1.children.1'], array_keys($errors));
    }

    public function test_the_picker_offers_the_container_only_where_it_may_go(): void
    {
        $home = $this->screen('home');
        $this->assertContains('container', array_column($home->instance()->pickerEntries(), 'type'));
        $home->callAction('addComponent', arguments: ['type' => 'container']);
        $id = $this->items($home)[0]['id'];
        $this->assertNotContains('container', array_column($home->instance()->pickerEntries($id), 'type'));
        $this->assertStringContainsString('data-ds-add="'.$id.'"', $home->html());

        foreach (['summary'] as $zone) {
            $this->assertNotContains('container', array_column($this->screen($zone)->instance()->pickerEntries(), 'type'), $zone);
        }
    }

    public function test_the_containers_own_button_adds_into_it_and_the_arrows_move_inside(): void
    {
        $screen = $this->screen('home')->callAction('addComponent', arguments: ['type' => 'container']);
        $id = $this->items($screen)[0]['id'];

        $screen->callAction('addComponent', arguments: ['type' => 'heading', 'container' => $id])->set('props.settings.text', 'First');
        $screen->callAction('addComponent', arguments: ['type' => 'heading', 'container' => $id])->set('props.settings.text', 'Second')->call('apply');

        $items = $this->items($screen);
        $this->assertCount(1, $items);
        $this->assertSame(['First', 'Second'], array_map(static fn (array $n): string => $n['settings']['text'], $items[0]['children']));

        $screen->call('moveNode', $items[0]['children'][1]['id'], 'up');
        $this->assertSame('Second', $this->items($screen)[0]['children'][0]['settings']['text']);
        $this->assertSame('Second', HomeDrafts::draft()['sections'][0]['children'][0]['settings']['text']);

        // a container never goes into a container
        $screen->callAction('addComponent', arguments: ['type' => 'container', 'container' => $id]);
        $this->assertCount(2, $this->items($screen)[0]['children']);

        // removing a full one asks, naming how many go with it
        $screen->mountAction('removeContainer', ['id' => $id])->assertMountedActionModalSee('(2)')->callMountedAction();
        $this->assertSame([], $this->items($screen));
    }

    public function test_the_containers_settings_are_applied(): void
    {
        $screen = $this->screen('home')->callAction('addComponent', arguments: ['type' => 'container']);
        $screen->set('props.settings.bg', 'custom')->set('props.settings.bg_custom', '#aabbcc')->set('props.settings.pad_top', '2xl')->set('props.settings.pad_bottom', 'xs')->call('apply')->assertHasNoErrors();

        $stored = HomeDrafts::draft()['sections'][0]['settings'];
        $this->assertSame(['custom', '#aabbcc', '2xl', 'xs'], [$stored['bg'], $stored['bg_custom'], $stored['pad_top'], $stored['pad_bottom']]);
    }

    public function test_the_below_zone_holds_a_container_with_its_own_slots(): void
    {
        $screen = $this->screen('below');
        $screen->callAction(TestAction::make('add')->schemaComponent('slots', 'propsForm')->arguments(['type' => 'container']));
        $key = array_key_first($screen->get('props.slots'));
        $add = static fn (string $type): TestAction => TestAction::make('add')->schemaComponent("slots.{$key}.children", 'propsForm')->arguments(['type' => $type]);

        $screen->callAction($add('similar'));
        $screen->callAction($add('container'));
        $screen->call('apply')->assertHasNoErrors();

        $slot = $screen->get('tree')['values']['slots'][0];
        $this->assertSame('container', $slot['type']);
        $this->assertSame(['carousel'], array_column($slot['children'], 'type'));

        // removing a container that holds a slot asks, with the number that goes with it
        $screen->mountAction(TestAction::make('delete')->schemaComponent('slots', 'propsForm')->arguments(['item' => array_key_first($screen->get('props.slots'))]))->assertMountedActionModalSee('(1)')->unmountAction();
        $this->assertCount(1, $screen->get('props.slots'));

        // read back into the panel and applied again: the same
        $again = $this->screen('below')->call('apply')->assertHasNoErrors();
        $this->assertSame($slot, $again->get('tree')['values']['slots'][0]);
    }

    public function test_the_zones_with_the_picker_have_no_component_bar(): void
    {
        foreach (['home', 'summary'] as $zone) {
            $this->assertStringNotContainsString('ds-chip-add', $this->screen($zone)->html(), $zone);
        }

        // DES-PICK.2: the header and the footer have it too (a button in every cell)
        foreach (['header', 'footer'] as $zone) {
            $this->assertStringNotContainsString('ds-chip-add', $this->screen($zone)->html(), $zone);
        }
    }

    public function test_a_home_page_without_a_container_is_printed_as_before(): void
    {
        $this->publish(self::layout(self::heading('One'), self::heading('Two')));
        $html = $this->get('/')->assertOk()->getContent();
        preg_match('/<div class="sf-hp sf-hp-gap-32">.*?<\/main>/s', $html, $m);

        $this->assertSame(
            '<div class="sf-hp sf-hp-gap-32"> <section class="sf-hp-section sf-hp-heading"> <div class="sf-hp-heading-row sf-hp-h2 sf-hp-lines sf-hp-l1"> <span class="sf-hp-line" aria-hidden="true"></span> <h2 class="sf-hp-heading-text">One</h2> <span class="sf-hp-line" aria-hidden="true"></span></div> </section> <section class="sf-hp-section sf-hp-heading"> <div class="sf-hp-heading-row sf-hp-h2 sf-hp-lines sf-hp-l1"> <span class="sf-hp-line" aria-hidden="true"></span> <h2 class="sf-hp-heading-text">Two</h2> <span class="sf-hp-line" aria-hidden="true"></span></div> </section> </div> </main>',
            trim((string) preg_replace('/\s+/', ' ', $m[0] ?? '')),
        );
        $this->assertStringNotContainsString('sf-ct', $html);
        $this->assertStringContainsString('<main class="sf-main">', $html);
    }

    public function test_a_published_container_is_printed_with_classes_and_its_colour_in_the_stylesheet(): void
    {
        $this->publish(self::layout(self::container([self::heading('Inside')], ['bg' => 'custom', 'bg_custom' => '#AABBCC', 'bg_dark' => '#112233', 'line_bottom' => true, 'line_bottom_size' => '3'])));

        $html = $this->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('sf-hp-container sf-ct sf-ct-has-bg sf-ct-bg-aabbcc sf-ct-bgd-112233 sf-ct-ink sf-ct-tx-dark sf-ct-txd-light sf-ct-pt-0 sf-ct-pb-0 sf-ct-px-default sf-ct-lb sf-ct-lbw-3 sf-ct-lbc-p-border', $html);
        $this->assertStringContainsString('Inside', $html);
        $this->assertDoesNotMatchRegularExpression('/<main.*\sstyle=.*<\/main>/s', $html);

        $css = implode('', array_map(static fn (string $f): string => (string) Storage::disk('public')->get($f), Storage::disk('public')->files(AppearanceCompiler::DIRECTORY)));
        $this->assertStringContainsString('.sf-ct-bg-aabbcc{--sf-ct-bg:#aabbcc}', $css);
        $this->assertStringContainsString("html[data-theme='dark'] .sf-ct-bgd-112233{--sf-ct-bg:#112233}", $css);
        $this->assertFalse(ContainerBlock::isValidRule('.sf-ct-bg-aabbcc{--sf-ct-bg:#aabbcc}body{display:none}'));
    }

    public function test_a_draft_container_is_only_in_the_signed_preview(): void
    {
        $this->publish(self::layout(self::heading('Live')));
        HomeDrafts::saveDraft(HomeValidator::validate(self::layout(self::container([self::heading('Secret')], ['bg' => 'custom', 'bg_custom' => '#010203'])))[0]);

        $this->assertStringNotContainsString('Secret', $this->get('/')->getContent());
        $preview = $this->get(\App\Http\Controllers\Storefront\DesignPreviewController::previewUrl('home'))->assertOk()->getContent();
        $this->assertStringContainsString('Secret', $preview);
        $this->assertStringContainsString('design-preview-', $preview);
    }

    public function test_an_invalid_stored_container_is_left_out_and_logged(): void
    {
        $this->publish(self::layout(self::container([self::heading('Broken')]), self::heading('Kept')));
        $settings = app(SiteSettingsRepository::class);
        $document = json_decode((string) $settings->get(AppearanceSettings::DESIGN_COMPILED_KEY), true);
        $document['zones']['home']['global']['layout']['sections'][0]['settings']['pad_x'] = '99';
        $settings->set(AppearanceSettings::DESIGN_COMPILED_KEY, (string) json_encode($document));
        app(\App\Storefront\Appearance\StorefrontAppearance::class)->refresh();
        Log::spy();

        $html = $this->get('/')->assertOk()->getContent();

        $this->assertStringContainsString('Kept', $html);
        $this->assertStringNotContainsString('Broken', $html);
        $this->assertStringNotContainsString('sf-hp-container', $html);
        // DES-CONT.1: the second view says nothing new
        $this->get('/')->assertOk();
        Log::shouldHaveReceived('warning')->once();
    }

    /** @return list<string> the text classes of a container with these settings */
    private static function textClasses(array $settings): array
    {
        return array_values(array_filter(explode(' ', ContainerBlock::classes($settings)), static fn (string $c): bool => $c === 'sf-ct-ink' || str_starts_with($c, 'sf-ct-tx')));
    }

    public function test_the_text_colour_of_every_choice(): void
    {
        $light = ['bg' => 'custom', 'bg_custom' => '#f0f0f0'];
        $dark = ['bg' => 'custom', 'bg_custom' => '#102040'];

        $this->assertSame([], self::textClasses([]));
        $this->assertSame(['sf-ct-ink', 'sf-ct-tx-dark'], self::textClasses($light));
        $this->assertSame(['sf-ct-ink', 'sf-ct-tx-light'], self::textClasses($dark));
        $this->assertSame(['sf-ct-ink', 'sf-ct-tx-dark', 'sf-ct-txd-light'], self::textClasses($light + ['bg_dark' => '#000000']));
        $this->assertSame(['sf-ct-ink', 'sf-ct-tx-light', 'sf-ct-txd-dark'], self::textClasses($dark + ['bg_dark' => '#ffffff']));
        $this->assertSame(['sf-ct-ink', 'sf-ct-tx-p-accent'], self::textClasses(['bg' => 'accent']));
        // an explicit choice stays, in both themes, with or without a background
        $this->assertSame(['sf-ct-ink', 'sf-ct-tx-light'], self::textClasses($light + ['text_color' => 'light', 'bg_dark' => '#ffffff']));
        $this->assertSame(['sf-ct-ink', 'sf-ct-tx-dark'], self::textClasses(['text_color' => 'dark']));

        foreach (['red', '#ffffff'] as $bad) {
            $box = self::container([], ['text_color' => $bad]);
            $this->assertNotSame([], HomeValidator::validate(self::layout($box))[1]);
            $this->assertNotSame([], BelowSlots::validate(['slots' => [$box + ['heading' => '']]])[1]);
        }
    }

    public function test_a_theme_colour_gets_its_text_rule_when_the_stylesheet_is_compiled(): void
    {
        $compiler = app(AppearanceCompiler::class);
        $boxes = [['bg' => 'accent']];

        $this->assertSame([], $compiler->containerRules($boxes, []), 'the default colours are in storefront.css');
        $this->assertSame(['.sf-ct-tx-p-accent{--sf-ct-ink:var(--sf-ct-dark-ink,#171717)}'], $compiler->containerRules($boxes, ['appearance.color.accent' => '#ffee00']));
        $rules = $compiler->containerRules($boxes, ['appearance.color.accent' => '#220000', 'appearance.color.text' => '#223344']);
        $this->assertSame(['.sf-ct{--sf-ct-dark-ink:#223344}', '.sf-ct-tx-p-accent{--sf-ct-ink:#ffffff}'], $rules);

        foreach ($rules as $rule) {
            $this->assertTrue(ContainerBlock::isValidRule($rule), $rule);
            $this->assertFalse(ContainerBlock::isValidRule($rule.'body{display:none}'));
            $this->assertFalse(ContainerBlock::isValidRule($rule."\n"));
        }

        $this->assertFalse(ContainerBlock::isValidRule('.sf-ct-tx-p-accent{--sf-ct-ink:red}'));

        // a theme save recompiles it for the PUBLISHED containers
        $this->publish(self::layout(self::container([self::heading('A')], ['bg' => 'accent'])));
        $settings = app(SiteSettingsRepository::class);
        $settings->set('appearance.color.accent', '#ffee00');
        app(\App\Storefront\Header\AppearanceRecompiler::class)->run($settings);
        $css = implode('', array_map(static fn (string $f): string => (string) Storage::disk('public')->get($f), Storage::disk('public')->files(AppearanceCompiler::DIRECTORY)));
        $this->assertStringContainsString('.sf-ct-tx-p-accent{--sf-ct-ink:var(--sf-ct-dark-ink,#171717)}', $css);
    }

    public function test_the_phone_side_padding_is_never_less_than_the_pages(): void
    {
        $css = str_replace("\r\n", "\n", (string) file_get_contents(resource_path('css/storefront.css')));
        [$base, $desktop] = explode('@media (min-width: 48rem)', substr($css, strpos($css, '.sf-ct-px-0 {')), 2);

        foreach (['2', '4', '6', '8'] as $n) {
            $this->assertStringContainsString(".sf-ct-px-{$n} { --sf-ct-px: max(var(--sf-page-pad), {$n}%); }", $base);
            $this->assertStringContainsString(".sf-ct-px-{$n} { --sf-ct-px: {$n}%; }", $desktop);
        }

        $this->assertStringContainsString('.sf-ct-px-0 { --sf-ct-px: 0%; }', $base);
    }

    public function test_a_first_or_last_container_takes_the_pages_padding_away(): void
    {
        $box = static fn (array $settings = []): array => self::container([self::heading('In')], $settings + ['bg' => 'primary']);
        $main = function (array ...$sections): string {
            $this->publish(self::layout(...$sections));
            preg_match('/<main class="([^"]*)">/', $this->get('/')->assertOk()->getContent(), $m);

            return $m[1];
        };

        $this->assertSame('sf-main sf-flush-t-d sf-flush-t-m', $main($box(), self::heading('B')));
        $this->assertSame('sf-main sf-flush-b-d sf-flush-b-m', $main(self::heading('A'), $box()));
        $this->assertSame('sf-main sf-flush-t-d sf-flush-b-d sf-flush-t-m sf-flush-b-m', $main($box()));
        $this->assertSame('sf-main', $main(self::heading('A'), $box(), self::heading('B')));
        // DES-CONT.3: neither a background nor a line is needed
        $this->assertSame('sf-main sf-flush-t-d sf-flush-t-m', $main($box(['bg' => 'none']), self::heading('B')));
        $this->assertSame('sf-main sf-flush-b-d sf-flush-b-m', $main(self::heading('A'), $box(['bg' => 'none'])));
        $this->assertSame('sf-main', $main(self::heading('A'), $box(['bg' => 'none']), self::heading('B')));
        $this->assertSame('sf-main sf-flush-t-d sf-flush-t-m', $main($box(['bg' => 'none', 'line_top' => true]), self::heading('B')));
        // hidden on a phone: the phone's page keeps its padding
        $this->assertSame('sf-main sf-flush-t-d', $main($box(['phone' => false]), self::heading('B')));
        // hidden on a phone, and the next container is the first one there: it loses its top margin there too
        $this->assertSame('sf-main sf-flush-t-d sf-flush-b-d sf-flush-t-m sf-flush-b-m', $main($box(['phone' => false]), $box()));
        $this->assertMatchesRegularExpression('/sf-hp-container [^"]* sf-ct-top-m"/', $this->get('/')->getContent());
    }

    public function test_the_publish_notices_exist_for_every_zone(): void
    {
        foreach (['bg', 'en'] as $locale) {
            foreach (array_keys(DesignScreen::ZONES) as $zone) {
                $this->assertTrue(\Illuminate\Support\Facades\Lang::hasForLocale('design.notices.published_'.$zone, $locale), "{$locale} {$zone}");
            }
        }
    }

    public function test_a_container_costs_no_query_of_its_own_and_its_blocks_are_compiled(): void
    {
        $block = HtmlBlockModel::query()->create(['title' => 'B', 'body' => '<p>From a block</p>']);
        $inside = [['type' => 'html_block', 'settings' => ['html_block' => $block->id]], ['type' => 'product_grid', 'settings' => []]];

        $count = function (array $layout): array {
            $this->publish($layout);
            $this->get('/');
            DB::flushQueryLog();
            DB::enableQueryLog();
            $html = $this->get('/')->assertOk()->getContent();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return [$n, $html];
        };

        [$flat] = $count(self::layout(...$inside));
        [$nested, $html] = $count(self::layout(self::container($inside)));

        $this->assertLessThanOrEqual($flat, $nested);
        $this->assertStringContainsString('From a block', $html);
    }
}
