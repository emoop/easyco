<?php

namespace Tests\Feature\Validation;

use App\Filament\Pages\Design\DesignScreen;
use App\Filament\Resources\PriceListResource\Pages\CreatePriceList;
use App\Filament\Resources\PriceListResource\Pages\EditPriceList;
use App\Filament\Resources\PromotionResource\Pages\CreatePromotion;
use App\Filament\Resources\PromotionResource\Pages\EditPromotion;
use App\Http\Middleware\ApplyStoreTimezone;
use App\Settings\AppearanceSettings;
use App\Settings\Contracts\SiteSettingsRepository;
use App\Settings\StoreTimezone;
use App\Storefront\Appearance\StorefrontAppearance;
use DateTimeImmutable;
use DateTimeZone;
use EasyCo\Pricing\Contracts\PriceListRepository;
use EasyCo\Pricing\Persistence\Eloquent\PriceListModel;
use EasyCo\Pricing\Seeders\PricingSystemListsSeeder;
use EasyCo\Promotions\Persistence\Eloquent\PromotionModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * VAL-1 point 2 (VAL-0 #3): campaign and promo-code dates typed in the admin, with the store in Europe/Sofia — UTC+3 in summer, UTC+2 in
 * winter. What the merchant types is the store's wall clock; the database stores the UTC instant; reopening the form shows what was typed.
 * The panel's own middleware (ApplyStoreTimezone) runs first, exactly as on a real request.
 */
class CampaignDatesTimezoneTest extends TestCase
{
    use RefreshDatabase;

    private static int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();

        app(SiteSettingsRepository::class)->set(StoreTimezone::KEY, 'Europe/Sofia');
        app(ApplyStoreTimezone::class)->handle(Request::create('/admin'), static fn () => response(''));
        app(PricingSystemListsSeeder::class)->run(app(PriceListRepository::class));
        $this->actingAsAdministrator();
    }

    /** @return array<string, array{0: string, 1: string}> typed store-local time, the UTC instant it is */
    public static function seasons(): array
    {
        return [
            'summer (UTC+3)' => ['2027-07-01 10:00:00', '2027-07-01 07:00:00'],
            'winter (UTC+2)' => ['2027-01-15 10:00:00', '2027-01-15 08:00:00'],
        ];
    }

    private static function utcOf(mixed $stored): string
    {
        return (new DateTimeImmutable((string) $stored, new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }

    /** The picker (seconds off) holds the wall clock to the minute. */
    private function assertShownAs(string $typed, mixed $state): void
    {
        $this->assertSame(substr($typed, 0, 16), substr((string) $state, 0, 16), 'what the reopened edit form shows');
    }

    #[DataProvider('seasons')]
    public function test_a_price_list_valid_from_typed_at_10_local_is_stored_as_utc_and_shown_back_as_10(string $typed, string $utc): void
    {
        $name = 'Season '.(++self::$n);

        Livewire::test(CreatePriceList::class)
            ->fillForm(['name' => $name, 'percentage' => '10', 'confirm_all_products' => true, 'valid_from' => $typed])
            ->call('create')
            ->assertHasNoFormErrors();

        $row = PriceListModel::query()->where('name', $name)->firstOrFail();
        $this->assertSame($utc, self::utcOf(DB::table('pricing_price_lists')->where('id', $row->id)->value('valid_from')), 'the stored UTC instant');

        $this->assertShownAs($typed, Livewire::test(EditPriceList::class, ['record' => $row->id])->get('data.valid_from'));
    }

    #[DataProvider('seasons')]
    public function test_a_promotion_valid_from_typed_at_10_local_is_stored_as_utc_and_shown_back_as_10(string $typed, string $utc): void
    {
        $code = 'TZ'.(++self::$n);

        Livewire::test(CreatePromotion::class)
            ->fillForm(['code' => $code, 'discount_type' => 'percentage', 'percentage' => '10', 'is_active' => true, 'valid_from' => $typed])
            ->call('create')
            ->assertHasNoFormErrors();

        $row = PromotionModel::query()->where('code', $code)->firstOrFail();
        $this->assertSame($utc, self::utcOf(DB::table('promotions')->where('id', $row->id)->value('valid_from')), 'the stored UTC instant');

        $this->assertShownAs($typed, Livewire::test(EditPromotion::class, ['record' => $row->id])->get('data.valid_from'));
    }

    #[DataProvider('seasons')]
    public function test_a_promotion_edit_saved_without_touching_the_date_keeps_the_instant(string $typed, string $utc): void
    {
        $code = 'TZE'.(++self::$n);
        Livewire::test(CreatePromotion::class)
            ->fillForm(['code' => $code, 'discount_type' => 'percentage', 'percentage' => '10', 'is_active' => true, 'valid_from' => $typed])
            ->call('create');
        $row = PromotionModel::query()->where('code', $code)->firstOrFail();

        Livewire::test(EditPromotion::class, ['record' => $row->id])->fillForm(['minimum_spend' => '5'])->call('save')->assertHasNoFormErrors();

        $this->assertSame($utc, self::utcOf(DB::table('promotions')->where('id', $row->id)->value('valid_from')));
    }

    #[DataProvider('seasons')]
    public function test_a_price_list_edit_saved_without_touching_the_date_keeps_the_instant(string $typed, string $utc): void
    {
        $name = 'Kept '.(++self::$n);
        Livewire::test(CreatePriceList::class)
            ->fillForm(['name' => $name, 'percentage' => '10', 'confirm_all_products' => true, 'valid_from' => $typed])
            ->call('create');
        $row = PriceListModel::query()->where('name', $name)->firstOrFail();

        Livewire::test(EditPriceList::class, ['record' => $row->id])->fillForm(['percentage' => '12', 'confirm_all_products' => true])->call('save')->assertHasNoFormErrors();

        $this->assertSame($utc, self::utcOf(DB::table('pricing_price_lists')->where('id', $row->id)->value('valid_from')));
    }

    // ---- the API: no offset = the store's wall clock; an offset is kept --------------------------------------------------------

    public function test_the_promotion_api_reads_a_date_without_an_offset_in_the_store_zone_and_keeps_an_explicit_offset(): void
    {
        $this->postJson('/api/promotions', ['code' => 'APITZ1', 'discount_type' => 'percentage', 'percentage_basis_points' => 1000, 'valid_from' => '2027-07-01 10:00', 'valid_until' => '2027-07-02T10:00:00+00:00'])
            ->assertCreated();

        $row = DB::table('promotions')->where('code', 'APITZ1')->first();
        $this->assertSame('2027-07-01 07:00:00', self::utcOf($row->valid_from), 'no offset: 10:00 in Europe/Sofia');
        $this->assertSame('2027-07-02 10:00:00', self::utcOf($row->valid_until), 'an explicit offset is kept');
    }

    // ---- past 2038-01-19: a field error, not a MySQL 500 --------------------------------------------------------------------

    public function test_a_promotion_date_after_2038_is_a_field_error(): void
    {
        Livewire::test(CreatePromotion::class)
            ->fillForm(['code' => 'FAR1', 'discount_type' => 'percentage', 'percentage' => '10', 'valid_until' => '2039-01-01 00:00:00'])
            ->call('create')
            ->assertHasFormErrors(['valid_until']);

        $this->assertSame(0, DB::table('promotions')->where('code', 'FAR1')->count());
    }

    public function test_a_price_list_date_after_2038_is_a_field_error(): void
    {
        Livewire::test(CreatePriceList::class)
            ->fillForm(['name' => 'Far', 'percentage' => '10', 'confirm_all_products' => true, 'valid_until' => '2039-01-01 00:00:00'])
            ->call('create')
            ->assertHasFormErrors(['valid_until']);

        $this->assertSame(0, PriceListModel::query()->where('name', 'Far')->count());
    }

    public function test_a_promotion_api_date_after_2038_is_a_422(): void
    {
        $this->postJson('/api/promotions', ['code' => 'FARAPI', 'discount_type' => 'percentage', 'percentage_basis_points' => 1000, 'valid_until' => '2039-01-01 00:00'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['valid_until']);
    }

    // ---- the top-bar banner ----------------------------------------------------------------------------------------------------

    public function test_the_banner_start_is_shown_as_stored_and_a_republish_without_touching_it_keeps_it(): void
    {
        $settings = app(SiteSettingsRepository::class);
        $settings->set(AppearanceSettings::BANNER_ENABLED, '1');
        $settings->set(AppearanceSettings::BANNER_TEXT, 'Summer sale');
        $settings->set(AppearanceSettings::BANNER_STARTS_AT, '2027-07-01 10:00');

        $screen = Livewire::test(DesignScreen::class)->call('selectZone', 'topbar');
        $this->assertStringStartsWith('2027-07-01 10:00', (string) $screen->get('props.starts_at'), 'the picker shows what is stored, the store\'s wall clock');

        $screen->set('props.text', 'Summer sale!')->call('apply')->assertHasNoErrors()->call('publish')->assertHasNoErrors();
        $this->assertSame('2027-07-01 10:00', $settings->get(AppearanceSettings::BANNER_STARTS_AT));

        // 10:00 in Sofia in July is 07:00 UTC
        $appearance = app(StorefrontAppearance::class);
        $this->assertNull($appearance->banner(new DateTimeImmutable('2027-07-01 06:59:00', new DateTimeZone('UTC'))));
        $this->assertNotNull($appearance->banner(new DateTimeImmutable('2027-07-01 07:00:00', new DateTimeZone('UTC'))));
    }
}
