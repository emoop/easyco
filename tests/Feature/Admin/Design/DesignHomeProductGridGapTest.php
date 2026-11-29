<?php

namespace Tests\Feature\Admin\Design;

use App\Filament\Pages\Design\DesignScreen;
use App\Settings\AppearanceSettings;
use App\Settings\Contracts\SiteSettingsRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportAutoInjectedAssets\SupportAutoInjectedAssets;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsShippingZones;
use Tests\Feature\Storefront\BuildsStorefrontCatalog;
use Tests\TestCase;

/**
 * The gap of a home «Продуктова решетка» reaches the page for EVERY value of its list, 0 and 4 included (no value is swallowed into the default 16): Design screen -> publish -> the home page's class.
 */
class DesignHomeProductGridGapTest extends TestCase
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
        $this->seedPricing();
        $this->makeCategory(1, 'Clothing', 'clothing');
        $this->makeProduct(1, ['name' => 'P1', 'slug' => 'p1', 'categories' => [1], 'price' => '10.00', 'stock' => 3]);
        $this->actingAsStaff('Administrator');
    }

    /** @return array<string, array{0: string}> */
    public static function gaps(): array
    {
        return array_combine(['0', '4', '8', '12', '16', '20', '24', '32'], array_map(static fn (string $g): array => [$g], ['0', '4', '8', '12', '16', '20', '24', '32']));
    }

    #[DataProvider('gaps')]
    public function test_every_gap_of_the_list_is_published_and_printed_as_it_is(string $gap): void
    {
        $screen = Livewire::test(DesignScreen::class)->call('selectZone', 'home')->call('addNode', 'product_grid');
        $screen->set('props.settings.gap', $gap)->call('apply')->assertHasNoErrors()->call('publish')->assertHasNoErrors();

        $stored = (array) json_decode((string) app(SiteSettingsRepository::class)->get(AppearanceSettings::HOME_PUBLISHED_KEY), true);

        $this->assertSame($gap, $stored['sections'][0]['settings']['gap'], 'stored as chosen');
        $this->assertStringContainsString('sf-hp-prg-'.$gap.'"', $this->get('/')->assertOk()->getContent(), 'printed as chosen');
    }
}
