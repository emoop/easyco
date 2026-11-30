<?php

namespace Tests\Feature\Storefront;

use App\Settings\Contracts\SiteSettingsRepository;
use App\Settings\GallerySettings;
use App\Storefront\PageDesign\PageDesign;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportAutoInjectedAssets\SupportAutoInjectedAssets;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * PB-GAL-MOB: the phone mode «На цялата ширина» (`full-width`): the value is validated like the other gallery choices, it is the default of a shop that never saved the setting, the strip and its slides are
 * labelled, the first image is eager and the rest lazy, the dashes (aria-hidden) are one per slide, none for one slide or when the setting is off, and the two older phone modes print what they always printed.
 */
class GalleryFullWidthTest extends TestCase
{
    use BuildsStorefrontCatalog;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        SupportAutoInjectedAssets::$hasRenderedAComponentThisRequest = false;

        $this->fakePublicDiskWithUrl('https://cdn.test/storage');
        $this->seedPricing();
        $this->makeProduct(1, ['name' => 'Summer dress', 'slug' => 'summer-dress', 'price' => '10.00', 'stock' => 1]);
    }

    private function setting(string $key, string $value): void
    {
        app(SiteSettingsRepository::class)->set($key, $value);
    }

    private function images(int $count): void
    {
        for ($i = 1; $i <= $count; $i++) {
            $this->makeImage($i, 1, $i);
        }
    }

    private function gallery(): string
    {
        $this->app->forgetScopedInstances();
        $html = $this->get('/product/summer-dress')->assertOk()->getContent();
        $this->assertSame(1, preg_match('/<section class="sf-gallery.*?<\/section>/s', $html, $m));

        return preg_replace('/<noscript>.*?<\/noscript>/s', '', $m[0]);
    }

    // ---- the value ----------------------------------------------------------------------------------------------------------------------

    /** @return array<string, array{string, string}> */
    public static function phoneModes(): array
    {
        return ['the new mode' => ['full-width', 'full-width'], 'the old strip' => ['carousel', 'carousel'], 'the old thumbnails' => ['thumbs-below', 'thumbs-below'], 'unknown' => ['marquee', 'full-width'], 'markup' => ['"><b>x', 'full-width']];
    }

    #[DataProvider('phoneModes')]
    public function test_the_reader_keeps_an_allowed_phone_mode_and_falls_back_to_the_default_for_anything_else(string $stored, string $expected): void
    {
        $this->assertSame($expected, GallerySettings::fromValues(null, $stored, null, null, null)->mobileMode);
    }

    public function test_a_shop_that_never_saved_the_setting_gets_the_new_mode_and_the_dashes(): void
    {
        $settings = GallerySettings::fromValues(null, null, null, null, null);

        $this->assertSame('full-width', $settings->mobileMode);
        $this->assertSame('yes', $settings->indicator);
        $this->assertTrue($settings->showsDashes());
    }

    /** @return array<string, array{string, bool}> */
    public static function designValues(): array
    {
        return ['the new mode' => ['full-width', true], 'the old strip' => ['carousel', true], 'the old thumbnails' => ['thumbs-below', true], 'unknown' => ['marquee', false], 'empty' => ['', false]];
    }

    #[DataProvider('designValues')]
    public function test_the_design_form_validator_accepts_the_new_mode_and_the_saved_old_ones_and_rejects_the_rest(string $value, bool $accepted): void
    {
        [, $errors] = PageDesign::validate(PageDesign::PRODUCT, ['gallery_mobile_mode' => $value]);

        $accepted ? $this->assertArrayNotHasKey('gallery_mobile_mode', $errors) : $this->assertArrayHasKey('gallery_mobile_mode', $errors);
    }

    /** @return array<string, array{string, bool}> */
    public static function indicatorValues(): array
    {
        return ['yes' => ['yes', true], 'no' => ['no', true], 'unknown' => ['dots', false]];
    }

    #[DataProvider('indicatorValues')]
    public function test_the_design_form_validator_takes_only_yes_or_no_for_the_indicator(string $value, bool $accepted): void
    {
        [, $errors] = PageDesign::validate(PageDesign::PRODUCT, ['gallery_indicator' => $value]);

        $accepted ? $this->assertArrayNotHasKey('gallery_indicator', $errors) : $this->assertArrayHasKey('gallery_indicator', $errors);
    }

    // ---- the page ---------------------------------------------------------------------------------------------------------------------

    public function test_the_page_prints_the_strip_with_labelled_slides_the_first_image_eager_and_the_others_lazy(): void
    {
        $this->images(3);

        $gallery = $this->gallery();

        $this->assertStringContainsString('data-gal-mobile="full-width"', $gallery);
        $this->assertStringContainsString('role="region" aria-roledescription="carousel" aria-label="Product photo strip"', $gallery);
        $this->assertSame(3, substr_count($gallery, 'aria-roledescription="slide"'));
        $this->assertStringContainsString('aria-label="Photo 1 of 3"', $gallery);
        $this->assertStringContainsString('aria-label="Photo 3 of 3"', $gallery);
        $this->assertSame(1, substr_count($gallery, 'loading="eager" fetchpriority="high"'));
        $this->assertSame(2, substr_count($gallery, 'loading="lazy"') - 3, 'two lazy photos; the three thumbnails are lazy as they always were');
        $this->assertStringContainsString('sizes="(min-width: 1024px) 50vw, 100vw"', $gallery, 'a phone photo is 100vw');
    }

    public function test_the_dashes_are_one_per_slide_aria_hidden_and_the_first_is_active(): void
    {
        $this->images(4);
        $this->makeImage(9, 1, 5, 'ready', null, [], 'video');
        DB::table('catalog_media')->where('id', 9)->update(['path' => 'p/9.mp4', 'mime' => 'video/mp4']);

        $gallery = $this->gallery();

        $this->assertSame(1, preg_match('/<div class="sf-gal-dashes" aria-hidden="true">(.*?)<\/div>/s', $gallery, $m));
        $this->assertSame(5, substr_count($m[1], 'class="sf-gal-dash'), 'one dash per slide: four photos and the video');
        $this->assertSame(1, substr_count($m[1], 'is-active'));
        $this->assertStringStartsWith('<span class="sf-gal-dash is-active">', $m[1]);
        $this->assertStringContainsString('aria-label="Video 5 of 5"', $gallery, 'a video is a slide of the same strip');
    }

    public function test_one_image_has_no_dashes(): void
    {
        $this->images(1);

        $this->assertStringNotContainsString('sf-gal-dash', $this->gallery());
    }

    public function test_the_dashes_are_off_when_the_setting_says_no(): void
    {
        $this->images(3);
        $this->setting(GallerySettings::INDICATOR_KEY, 'no');

        $gallery = $this->gallery();

        $this->assertStringNotContainsString('sf-gal-dash', $gallery);
        $this->assertStringContainsString('data-gal-mobile="full-width"', $gallery);
    }

    #[DataProvider('oldModes')]
    public function test_the_two_older_phone_modes_print_no_strip_labels_and_no_dashes(string $mode): void
    {
        $this->images(3);
        $this->setting(GallerySettings::MOBILE_MODE_KEY, $mode);

        $gallery = $this->gallery();

        $this->assertStringContainsString("data-gal-mobile=\"{$mode}\"", $gallery);

        foreach (['sf-gal-dash', 'aria-roledescription', 'role="region"', 'tabindex'] as $needle) {
            $this->assertStringNotContainsString($needle, $gallery, $mode);
        }
    }

    /** @return array<string, array{string}> */
    public static function oldModes(): array
    {
        return ['carousel' => ['carousel'], 'thumbs-below' => ['thumbs-below']];
    }

    /** the desktop output does not depend on the phone mode, apart from the parts only the new phone mode prints */
    public function test_the_gallery_markup_differs_between_the_old_and_the_new_phone_mode_only_by_the_strip_parts(): void
    {
        $this->images(3);
        $this->setting(GallerySettings::MOBILE_MODE_KEY, 'carousel');
        $old = $this->gallery();

        $this->setting(GallerySettings::MOBILE_MODE_KEY, 'full-width');
        $new = $this->gallery();

        $strip = static fn (string $html): string => preg_replace(['/ role="region"[^>]*tabindex="0"/', '/ role="group" aria-roledescription="slide" aria-label="[^"]*"/', '/\s*<div class="sf-gal-dashes".*?<\/div>/s', '/data-gal-mobile="[^"]*"/'], '', $html);

        $this->assertSame($strip($old), $strip($new));
    }
}
