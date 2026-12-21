<?php

namespace Tests\Feature;

use App\Settings\Contracts\SiteSettingsRepository;
use EasyCo\Extensibility\Hook;
use EasyCo\Pricing\Currency;
use EasyCo\Pricing\DefaultCurrency;
use EasyCo\Promotions\Persistence\Eloquent\PromotionModel;
use EasyCo\Promotions\Promotion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PromotionControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsAdministrator();
    }

    /**
     * DefaultCurrency is plain static state, not container-scoped, so a test
     * that points it at a 0-decimal currency has to put the host application's
     * own configured currency back for the tests that run after it in the same
     * PHP process (the same reason DefaultCurrencyTest resets in tearDown).
     */
    protected function tearDown(): void
    {
        DefaultCurrency::set(Currency::of((string) config('services.pricing.default_currency')));

        parent::tearDown();
    }

    public function test_happy_path_store_for_a_percentage_promotion_returns_201_and_persists(): void
    {
        $response = $this->postJson('/api/promotions', [
            'code' => 'SUMMER20',
            'discount_type' => 'percentage',
            'percentage_basis_points' => 2000,
        ]);

        $response->assertStatus(201);
        $response->assertJson([
            'code' => 'summer20',
            'discount_type' => 'percentage',
            'percentage_basis_points' => 2000,
            'discount_amount' => null,
            'individual_use_only' => false,
            'exclude_sale_items' => false,
            'new_customers_only' => false,
            'status' => 'active',
        ]);
        $this->assertNotNull($response->json('id'));

        $this->assertDatabaseHas('promotions', [
            'id' => $response->json('id'),
            'code' => 'summer20',
            'discount_type' => 'percentage',
            'discount_percentage_basis_points' => 2000,
            'discount_amount_minor' => null,
        ]);
    }

    public function test_happy_path_store_for_a_fixed_amount_promotion_round_trips_the_money_correctly(): void
    {
        $response = $this->postJson('/api/promotions', [
            'code' => 'TENOFF',
            'discount_type' => 'fixed_amount',
            'discount_amount' => '10.00',
        ]);

        $response->assertStatus(201);
        $response->assertJsonPath('discount_amount.amount', '10.00');
        $response->assertJsonPath('discount_amount.currency', 'EUR');
        $response->assertJsonPath('percentage_basis_points', null);

        $this->assertDatabaseHas('promotions', [
            'id' => $response->json('id'),
            'code' => 'tenoff',
            'discount_type' => 'fixed_amount',
            'discount_amount_minor' => 1000,
            'discount_amount_currency' => 'EUR',
            'discount_percentage_basis_points' => null,
        ]);
    }

    // ---- VAL-4c: the API writes through PromotionWriter, the admin's one writer -----------------------------------------------

    /** ★ a percent of 0 (0 basis points) is a 422 on the API's own field name and writes nothing */
    public function test_a_zero_percent_is_a_422_and_writes_nothing(): void
    {
        $response = $this->postJson('/api/promotions', ['code' => 'ZEROPCT', 'discount_type' => 'percentage', 'percentage_basis_points' => 0]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['percentage_basis_points']);
        $this->assertSame(0, PromotionModel::count());
    }

    /** ★ a fixed amount of 0.00 is a 422 (any spelling of zero) and writes nothing */
    #[DataProvider('zeroAmounts')]
    public function test_a_zero_fixed_amount_is_a_422_and_writes_nothing(string $amount): void
    {
        $response = $this->postJson('/api/promotions', ['code' => 'ZEROAMT', 'discount_type' => 'fixed_amount', 'discount_amount' => $amount]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['discount_amount']);
        $this->assertSame(0, PromotionModel::count());
    }

    /** @return array<string, array{string}> */
    public static function zeroAmounts(): array
    {
        return ['0' => ['0'], '0.00' => ['0.00'], '0.0' => ['0.0']];
    }

    /** ★ 100 % is a valid promo code (a gift code), unlike a price list: 10000 basis points is accepted, 10001 is a 422 */
    public function test_a_promo_code_may_be_100_percent_and_not_more(): void
    {
        $this->postJson('/api/promotions', ['code' => 'GIFT', 'discount_type' => 'percentage', 'percentage_basis_points' => 10000])->assertStatus(201)->assertJsonPath('percentage_basis_points', 10000);
        $this->postJson('/api/promotions', ['code' => 'TOOMUCH', 'discount_type' => 'percentage', 'percentage_basis_points' => 10001])->assertStatus(422);
    }

    /** ★ a valid create writes the same audit row as the admin's writer (entity `promotion`, action `created`) */
    public function test_a_valid_create_writes_an_audit_row(): void
    {
        app(SiteSettingsRepository::class)->set('admin.activity_log_enabled', '1');

        $id = $this->postJson('/api/promotions', ['code' => 'AUDITED', 'discount_type' => 'percentage', 'percentage_basis_points' => 1250])->assertStatus(201)->json('id');

        $rows = DB::table('activity_log')->where('entity_type', 'promotion')->where('entity_id', (string) $id)->get(['action'])->pluck('action')->all();
        $this->assertSame(['created'], $rows);
    }

    /** ★ a valid create fires `promotion.created` once, after the commit, with the saved promotion — the same hook as the admin */
    public function test_a_valid_create_fires_the_created_hook(): void
    {
        $calls = [];
        Hook::action('promotion.created', function (Promotion $promotion) use (&$calls): void {
            $calls[] = [(string) $promotion->id(), $promotion->code(), DB::transactionLevel()];
        });
        $baseline = DB::transactionLevel();

        $id = $this->postJson('/api/promotions', ['code' => 'HOOKED', 'discount_type' => 'percentage', 'percentage_basis_points' => 500])->assertStatus(201)->json('id');

        $this->assertSame([[(string) $id, 'hooked', $baseline]], $calls);
    }

    /** a refused create fires no hook and writes no audit row */
    public function test_a_refused_create_fires_no_hook(): void
    {
        $fired = 0;
        Hook::action('promotion.created', function () use (&$fired): void {
            $fired++;
        });

        $this->postJson('/api/promotions', ['code' => 'NOHOOK', 'discount_type' => 'percentage', 'percentage_basis_points' => 0])->assertStatus(422);

        $this->assertSame(0, $fired);
    }

    /** the dates keep going through StoreDateTime: a wall-clock text is the store's time, and an until that is not after the from is a 422 (the writer's check) */
    public function test_an_until_not_after_the_from_is_a_422(): void
    {
        $this->postJson('/api/promotions', ['code' => 'DATES', 'discount_type' => 'percentage', 'percentage_basis_points' => 500, 'valid_from' => '2030-06-02 10:00', 'valid_until' => '2030-06-01 10:00'])
            ->assertStatus(422)->assertJsonValidationErrors(['valid_until']);
    }

    public function test_a_missing_code_is_rejected_with_422(): void
    {
        $response = $this->postJson('/api/promotions', [
            'discount_type' => 'percentage',
            'percentage_basis_points' => 2000,
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['code']);
        $this->assertSame(0, PromotionModel::count());
    }

    public function test_percentage_basis_points_supplied_when_discount_type_is_fixed_amount_returns_422(): void
    {
        $response = $this->postJson('/api/promotions', [
            'code' => 'BADCOMBO',
            'discount_type' => 'fixed_amount',
            'discount_amount' => '10.00',
            'percentage_basis_points' => 2000,
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['percentage_basis_points']);
        $this->assertSame(0, PromotionModel::count());
    }

    public function test_discount_amount_supplied_when_discount_type_is_percentage_returns_422(): void
    {
        $response = $this->postJson('/api/promotions', [
            'code' => 'BADCOMBO2',
            'discount_type' => 'percentage',
            'percentage_basis_points' => 2000,
            'discount_amount' => '10.00',
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['discount_amount']);
        $this->assertSame(0, PromotionModel::count());
    }

    public function test_a_duplicate_code_returns_a_clean_422_not_a_500(): void
    {
        $first = $this->postJson('/api/promotions', [
            'code' => 'DUPCODE',
            'discount_type' => 'percentage',
            'percentage_basis_points' => 1000,
        ]);
        $first->assertStatus(201);

        $second = $this->postJson('/api/promotions', [
            'code' => 'dupcode',
            'discount_type' => 'percentage',
            'percentage_basis_points' => 500,
        ]);

        $second->assertStatus(422);
        $this->assertSame(1, PromotionModel::count());
    }

    public function test_index_returns_everything_created_with_the_correct_shape_for_both_discount_types(): void
    {
        $this->postJson('/api/promotions', [
            'code' => 'SUMMER20',
            'discount_type' => 'percentage',
            'percentage_basis_points' => 2000,
        ])->assertStatus(201);

        $this->postJson('/api/promotions', [
            'code' => 'TENOFF',
            'discount_type' => 'fixed_amount',
            'discount_amount' => '10.00',
        ])->assertStatus(201);

        $response = $this->getJson('/api/promotions');

        $response->assertStatus(200);
        $response->assertJsonCount(2);

        $byCode = collect($response->json())->keyBy('code');

        $this->assertSame(2000, $byCode['summer20']['percentage_basis_points']);
        $this->assertNull($byCode['summer20']['discount_amount']);

        $this->assertNull($byCode['tenoff']['percentage_basis_points']);
        $this->assertSame('10.00', $byCode['tenoff']['discount_amount']['amount']);
        $this->assertSame('EUR', $byCode['tenoff']['discount_amount']['currency']);
    }

    // --- Input hardening: the code and the three amounts (input-hardening pass 1) -----

    public function test_a_256_character_code_is_a_422_field_error_and_writes_nothing(): void
    {
        $response = $this->postJson('/api/promotions', [
            'code' => str_repeat('я', 256),
            'discount_type' => 'percentage',
            'percentage_basis_points' => 2000,
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['code']);
        $this->assertSame(0, PromotionModel::count());
    }

    public function test_a_255_character_cyrillic_code_is_accepted_and_stored_unchanged(): void
    {
        $code = str_repeat('я', 255);

        $response = $this->postJson('/api/promotions', [
            'code' => $code,
            'discount_type' => 'percentage',
            'percentage_basis_points' => 2000,
        ]);

        $response->assertStatus(201);
        $response->assertJsonPath('code', $code);
        $this->assertDatabaseHas('promotions', ['code' => $code]);
    }

    /** @return array<string, array{string}> */
    public static function refusedCodeValues(): array
    {
        return [
            'a newline' => ["SUMMER\n20"],
            'a NUL byte' => ["SUMMER\020"],
            'a tab' => ["SUMMER\t20"],
            'a right-to-left override' => ['SUMMER'."\u{202E}".'20'],
        ];
    }

    #[DataProvider('refusedCodeValues')]
    public function test_a_code_carrying_a_control_or_bidirectional_character_is_a_422_and_writes_nothing(string $code): void
    {
        $response = $this->postJson('/api/promotions', [
            'code' => $code,
            'discount_type' => 'percentage',
            'percentage_basis_points' => 2000,
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['code']);
        $this->assertSame(0, PromotionModel::count());
    }

    /** Special characters are legitimate in a code and are never stripped. */
    public function test_a_code_with_special_characters_is_accepted_and_stored_unchanged(): void
    {
        $code = "o'brien & sons <ltd>";

        $response = $this->postJson('/api/promotions', [
            'code' => $code,
            'discount_type' => 'percentage',
            'percentage_basis_points' => 2000,
        ]);

        $response->assertStatus(201);
        $response->assertJsonPath('code', $code);
        $this->assertDatabaseHas('promotions', ['code' => $code]);
    }

    /**
     * Everything that used to reach Money::fromDecimal() as something it cannot
     * parse — the 500s — plus an amount with more decimals than EUR has, which
     * Money would silently round half-up. Each one is checked on all three
     * amount fields, and nothing may be written.
     *
     * @return array<string, array{string}>
     */
    public static function refusedAmounts(): array
    {
        return [
            'a 30-digit amount' => [str_repeat('9', 30)],
            'scientific notation' => ['1e5'],
            'a negative amount' => ['-1'],
            'a comma decimal' => ['1,5'],
            'more decimals than EUR has' => ['10.999'],
            'a trailing decimal point' => ['10.'],
            'an internal space' => ['1 0'],
            'a thousands separator' => ['1.000'],
        ];
    }

    #[DataProvider('refusedAmounts')]
    public function test_a_non_plain_amount_is_a_422_field_error_on_every_amount_field_and_writes_nothing(string $amount): void
    {
        foreach (['discount_amount', 'minimum_spend', 'maximum_spend'] as $field) {
            $payload = [
                'code' => 'PLAINAMOUNT',
                'discount_type' => 'fixed_amount',
                'discount_amount' => '10.00',
                $field => $amount,
            ];

            $response = $this->postJson('/api/promotions', $payload);

            $response->assertStatus(422);
            $response->assertJsonValidationErrors([$field]);
        }

        $this->assertSame(0, PromotionModel::count());
    }

    public function test_plain_amounts_with_the_currencys_own_precision_are_accepted(): void
    {
        $response = $this->postJson('/api/promotions', [
            'code' => 'NINETYNINE',
            'discount_type' => 'fixed_amount',
            'discount_amount' => '99.99',
            'minimum_spend' => '10.5',
            'maximum_spend' => '1000',
        ]);

        $response->assertStatus(201);
        $response->assertJsonPath('discount_amount.amount', '99.99');

        $this->assertDatabaseHas('promotions', [
            'id' => $response->json('id'),
            'code' => 'ninetynine',
            'discount_amount_minor' => 9999,
            'minimum_spend_amount_minor' => 1050,
            'maximum_spend_amount_minor' => 100000,
        ]);
    }

    // --- Input hardening pass 2: the usage limits and a 0-decimal currency --------------

    /**
     * promotions.usage_limit_* are unsignedIntegers: 4294967295 is the widest
     * value each column can hold, so it round-trips unchanged.
     */
    public function test_a_usage_limit_of_the_columns_own_maximum_is_accepted_and_stored_unchanged(): void
    {
        $response = $this->postJson('/api/promotions', [
            'code' => 'MAXUSAGE',
            'discount_type' => 'percentage',
            'percentage_basis_points' => 2000,
            'usage_limit_total' => 4294967295,
            'usage_limit_per_customer' => 4294967295,
            'usage_limit_items' => 4294967295,
        ]);

        $response->assertStatus(201);

        $this->assertDatabaseHas('promotions', [
            'code' => 'maxusage',
            'usage_limit_total' => 4294967295,
            'usage_limit_per_customer' => 4294967295,
            'usage_limit_items' => 4294967295,
        ]);
    }

    /**
     * Every limit crossed with every out-of-range value, built here rather than
     * with two attributes: PHPUnit runs one data provider at a time, it does not
     * take their product.
     *
     * @return array<string, array{string, int}>
     */
    public static function refusedUsageLimits(): array
    {
        $cases = [];

        foreach (['usage_limit_total', 'usage_limit_per_customer', 'usage_limit_items'] as $field) {
            $cases["{$field} one above the column"] = [$field, 4294967296];
            $cases["{$field} zero"] = [$field, 0];
            $cases["{$field} negative"] = [$field, -1];
        }

        return $cases;
    }

    #[DataProvider('refusedUsageLimits')]
    public function test_a_usage_limit_outside_the_columns_range_is_a_422_field_error_and_writes_nothing(string $field, int $value): void
    {
        $response = $this->postJson('/api/promotions', [
            'code' => 'BADLIMIT',
            'discount_type' => 'percentage',
            'percentage_basis_points' => 2000,
            $field => $value,
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors([$field]);
        $this->assertSame(0, PromotionModel::count());
    }

    /**
     * A 0-decimal currency (JPY here) makes the shared amount pattern take its
     * own branch. Before that branch existed the interpolated `\d{1,0}` was an
     * INVALID regex, which Laravel's `regex` rule refuses as a malformed
     * pattern — a 500 on EVERY request to this endpoint while such a currency was
     * configured, whatever the amount was. A whole-unit amount is accepted and
     * round-trips; a fractional one is a 422 rather than being silently rounded.
     */
    public function test_with_a_zero_decimal_currency_a_whole_amount_is_accepted_and_a_fractional_one_is_a_422_field_error(): void
    {
        DefaultCurrency::set(Currency::of('JPY'));

        $accepted = $this->postJson('/api/promotions', [
            'code' => 'YEN100',
            'discount_type' => 'fixed_amount',
            'discount_amount' => '100',
        ]);

        $accepted->assertStatus(201);
        $accepted->assertJsonPath('discount_amount.amount', '100');
        $accepted->assertJsonPath('discount_amount.currency', 'JPY');

        $this->assertDatabaseHas('promotions', [
            'code' => 'yen100',
            'discount_amount_minor' => 100,
            'discount_amount_currency' => 'JPY',
        ]);

        $refused = $this->postJson('/api/promotions', [
            'code' => 'YEN1005',
            'discount_type' => 'fixed_amount',
            'discount_amount' => '100.5',
        ]);

        $refused->assertStatus(422);
        $refused->assertJsonValidationErrors(['discount_amount']);
        $this->assertSame(1, PromotionModel::count());
    }
}
