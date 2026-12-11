<?php

namespace Tests\Feature\Storefront;

use App\Filament\Pages\Design\DesignScreen;
use App\Settings\AppearanceSettings;
use App\Settings\Contracts\SiteSettingsRepository;
use App\Storefront\Appearance\StorefrontAppearance;
use App\Storefront\Cache\CachePurgeCollector;
use App\Storefront\Cache\CacheVersion;
use App\Storefront\Home\HomeDrafts;
use App\Storefront\Home\HomeValidator;
use App\Storefront\PageDesign\PageDesign;
use App\Storefront\PageDesign\PageDesignStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportAutoInjectedAssets\SupportAutoInjectedAssets;
use Livewire\Livewire;
use Tests\Concerns\BuildsShippingZones;
use Tests\TestCase;

/**
 * CARD-2: «Размери върху картата» (`cardSizes` in the «Каталог» zone of «Дизайн», default ON). ON: the cards are what they were (a size list after the photo and the product id the sizes script reads).
 * OFF: no size list and no product id on any card (listing, home grid, carousel, search), so the page has nothing to ask the card-sizes endpoint for. A change reaches cached pages like every
 * «Дизайн» publish: the purge key `all` (the Varnish purge and the Laravel-side CacheVersion::ALL).
 */
class CardSizesSwitchTest extends TestCase
{
    use BuildsShippingZones;
    use BuildsStorefrontCatalog;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        SupportAutoInjectedAssets::$hasRenderedAComponentThisRequest = false;
        $this->withoutVite();
        app()->setLocale('en');

        config(['app.url' => 'https://shop.test', 'app.name' => 'Raf Shop']);
        $this->fakePublicDiskWithUrl('https://cdn.test/storage');
        $this->seedPricing();
        $this->makeCategory(1, 'Clothing', 'clothing');

        foreach ([1, 2, 3] as $i) {
            $this->makeProduct($i, ['name' => "P{$i}", 'slug' => "p{$i}", 'categories' => [1], 'price' => '10.00', 'stock' => 3, 'timeline' => sprintf('2026-01-%02d 10:00:00', $i)]);
            $this->makeImage($i, $i); // the size list belongs to a card WITH a photo
        }
    }

    private function visit(string $url): string
    {
        $this->app->forgetScopedInstances();

        return (string) $this->get($url)->assertOk()->getContent();
    }

    private function publishSizes(bool $on): void
    {
        [$clean, $errors] = PageDesign::validate(PageDesign::CATALOG, ['cardSizes' => $on] + PageDesign::defaults(PageDesign::CATALOG), false);
        $this->assertSame([], $errors);
        PageDesignStore::publish(PageDesign::CATALOG, $clean);
    }

    private function publishHome(): void
    {
        [$clean, $errors] = HomeValidator::validate(['spacing' => '16', 'sections' => [
            ['type' => 'product_grid', 'settings' => []],
            ['type' => 'carousel', 'settings' => ['kind' => 'products']],
        ]]);
        $this->assertSame([], $errors);
        HomeDrafts::publish($clean);
    }

    /** @return array{0: int, 1: int, 2: int} cards, size lists, product ids */
    private function counts(string $html): array
    {
        return [substr_count($html, '<article class="sf-card"'), substr_count($html, 'class="sf-card-sizes"'), substr_count($html, 'data-product-id=')];
    }

    public function test_the_setting_is_on_by_default_for_an_existing_and_a_new_shop(): void
    {
        $this->assertTrue(PageDesign::defaults(PageDesign::CATALOG)['cardSizes']);
        $this->assertTrue(app(StorefrontAppearance::class)->catalogCardSizes(), 'a shop that never set it');

        // a shop that published the «Каталог» zone BEFORE this switch existed (no key): on
        app(SiteSettingsRepository::class)->set(AppearanceSettings::CATALOG_DESIGN_KEY, json_encode(['cols' => '5']));
        app(StorefrontAppearance::class)->refresh();
        $this->assertTrue(app(StorefrontAppearance::class)->catalogCardSizes());
        $this->assertSame([3, 3, 3], $this->counts($this->visit('/product-category/clothing')), 'today\'s cards');

        // a bad stored value is that value alone at its default (on); the other choices stay
        app(SiteSettingsRepository::class)->set(AppearanceSettings::CATALOG_DESIGN_KEY, json_encode(['cols' => '5', 'cardSizes' => 'nope']));
        app(StorefrontAppearance::class)->refresh();
        $this->assertTrue(app(StorefrontAppearance::class)->catalogCardSizes());
        $this->assertSame(5, app(StorefrontAppearance::class)->catalogColumns()['desktop']);
    }

    public function test_off_is_saved_and_no_card_carries_a_size_list_or_a_product_id_anywhere(): void
    {
        $this->publishHome();
        $this->publishSizes(false);

        $this->assertFalse(json_decode((string) app(SiteSettingsRepository::class)->get(AppearanceSettings::CATALOG_DESIGN_KEY), true)['cardSizes'], 'saved');
        $this->assertFalse(app(StorefrontAppearance::class)->catalogCardSizes());

        // (the search results print the same card partial; the search is off in this shop)
        foreach (['/product-category/clothing', '/'] as $url) {
            $html = $this->visit($url);
            [$cards, $lists, $ids] = $this->counts($html);

            $this->assertGreaterThan(0, $cards, "{$url}: cards are there");
            $this->assertSame([0, 0], [$lists, $ids], "{$url}: no strip markup and no id for the sizes script");
            $this->assertStringNotContainsString('sf-card-photo-bottom', $html);
        }
    }

    public function test_on_again_restores_todays_cards(): void
    {
        $this->publishHome();
        $this->publishSizes(false);
        $this->publishSizes(true);

        $this->assertSame([3, 3, 3], $this->counts($this->visit('/product-category/clothing')));
        [$cards, $lists, $ids] = $this->counts($this->visit('/'));
        $this->assertSame([$cards, $cards], [$lists, $ids], 'home: every card');
    }

    public function test_the_script_asks_only_for_cards_that_carry_a_size_list(): void
    {
        $js = (string) file_get_contents(resource_path('js/storefront.js'));

        $this->assertStringContainsString("cards[i].querySelector('.sf-card-sizes') !== null", $js, 'no list on the page: no ids, no request');
        $this->assertStringContainsString("credentials: 'same-origin'", $js, 'CARD-fix-1 kept');
    }

    public function test_a_change_purges_every_cached_page_like_any_design_publish(): void
    {
        $collector = app(CachePurgeCollector::class);
        $collector->reset();

        $this->publishSizes(false);
        $this->assertContains('all', $collector->pendingKeys(), 'the purge key of every «Дизайн» publish');

        $before = CacheVersion::get(CacheVersion::ALL);
        $collector->flush();
        $this->assertNotSame($before, CacheVersion::get(CacheVersion::ALL), 'the Laravel-side version moves too');
    }

    public function test_the_switch_is_in_the_catalog_zone_and_its_publish_purges(): void
    {
        $this->actingAsStaff('Administrator');
        $screen = Livewire::test(DesignScreen::class)->call('selectZone', 'catalog');
        $screen->assertSee(__('design.page_design.fields.cardSizes'));

        $before = CacheVersion::get(CacheVersion::ALL);

        $screen->set('props.cardSizes', false)->call('apply')->call('publish')->assertHasNoErrors();

        $this->assertFalse(json_decode((string) app(SiteSettingsRepository::class)->get(AppearanceSettings::CATALOG_DESIGN_KEY), true)['cardSizes']);
        // the Livewire request ends with the collector's flush (the `all` key: the Varnish purge when a page cache is configured, and CacheVersion::ALL)
        $this->assertNotSame($before, CacheVersion::get(CacheVersion::ALL));
    }

    public function test_the_labels_exist_in_both_languages(): void
    {
        foreach (['bg' => 'Размери върху картата', 'en' => 'Sizes on the product card'] as $locale => $label) {
            $this->assertSame($label, __('design.page_design.fields.cardSizes', [], $locale));
            $this->assertNotSame('design.page_design.hints.cardSizes', __('design.page_design.hints.cardSizes', [], $locale));
        }
    }

    public function test_the_endpoint_still_answers_when_off(): void
    {
        $this->publishSizes(false);

        // kept as it is: the pages no longer call it; it only reads what the product page shows anyway (no new public data), and a cached page from before the switch must not break meanwhile
        $this->get('/storefront/card-sizes?ids=1,2')->assertOk()->assertJsonStructure(['sizes']);
    }
}
