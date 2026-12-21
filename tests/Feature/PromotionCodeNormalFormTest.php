<?php

namespace Tests\Feature;

use DateTimeImmutable;
use EasyCo\Cart\Cart;
use EasyCo\Promotions\Contracts\PromotionRepository;
use EasyCo\Promotions\Enums\PromotionDiscountType;
use EasyCo\Promotions\Exceptions\PromotionCodeAlreadyExistsException;
use EasyCo\Promotions\Persistence\Eloquent\PromotionModel;
use EasyCo\Promotions\Promotion;
use EasyCo\Values\PromotionCode;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * VAL-4c: a promo code has ONE normal form (EasyCo\Values\PromotionCode: trimmed, multibyte lower-cased). «Лято10» saved, «ЛЯТО10» and « лято10 » find it — through the repository, so the answer is the same on SQLite (binary
 * comparison) and MySQL (a case-insensitive collation): the lookup compares two normal forms and never leans on the database. The migration that brings old rows to the normal form is checked here too.
 */
class PromotionCodeNormalFormTest extends TestCase
{
    use RefreshDatabase;

    private function save(string $code): Promotion
    {
        $promotion = Promotion::create(code: $code, discountType: PromotionDiscountType::PERCENTAGE, percentageBasisPoints: 1000);
        app(PromotionRepository::class)->save($promotion);

        return $promotion;
    }

    /** @return array<string, array{string}> */
    public static function spellings(): array
    {
        return ['capitalised' => ['Лято10'], 'upper case' => ['ЛЯТО10'], 'padded' => ['  лято10 '], 'mixed' => ['лЯтО10'], 'tab and newline around' => ["\tЛято10\n"]];
    }

    #[DataProvider('spellings')]
    public function test_a_cyrillic_code_is_found_in_every_spelling(string $typed): void
    {
        $saved = $this->save('Лято10');

        $this->assertSame('лято10', $saved->code(), 'stored in the normal form');
        $this->assertSame('лято10', PromotionModel::query()->findOrFail($saved->id())->code);
        $this->assertSame((string) $saved->id(), (string) app(PromotionRepository::class)->findByCode($typed)?->id());
    }

    /** ★ the lookup never leans on the database collation: whatever was typed, the value the query compares is already the normal form (so a binary-comparing database like SQLite finds it as MySQL does) */
    public function test_the_lookup_binds_the_normal_form_never_the_typed_text(): void
    {
        $this->save('Лято10');

        $bound = [];
        DB::listen(function ($query) use (&$bound): void {
            if (str_contains($query->sql, 'from `promotions`') || str_contains($query->sql, 'from "promotions"')) {
                $bound[] = $query->bindings[0] ?? null;
            }
        });

        app(PromotionRepository::class)->findByCode(' ЛЯТО10 ');

        $this->assertSame(['лято10'], $bound);
    }

    public function test_the_same_code_in_another_case_is_a_duplicate_on_every_database(): void
    {
        $this->save('Лято10');

        $this->expectException(PromotionCodeAlreadyExistsException::class);

        $this->save('ЛЯТО10');
    }

    public function test_a_latin_code_keeps_working(): void
    {
        $saved = $this->save('SUMMER20');

        $this->assertSame('summer20', $saved->code());
        $this->assertSame((string) $saved->id(), (string) app(PromotionRepository::class)->findByCode(' Summer20 ')?->id());
        $this->assertNull(app(PromotionRepository::class)->findByCode('summer21'));
    }

    public function test_the_cart_stores_the_code_in_the_same_normal_form(): void
    {
        $cart = Cart::forGuest('tok-'.uniqid(), new DateTimeImmutable('+1 day'));
        $cart->applyPromotionCode('  ЛЯТО10 ');

        $this->assertSame('лято10', $cart->appliedPromotionCode());
        $this->assertSame(PromotionCode::normalise('  ЛЯТО10 '), $cart->appliedPromotionCode());
    }

    // ---- the migration of stored codes ----------------------------------------------------------------------------------------

    private function migration(): Migration
    {
        return require base_path('packages/EasyCo/Promotions/database/migrations/2026_12_21_000001_normalise_stored_promotion_codes.php');
    }

    private function raw(string $code): int
    {
        return (int) DB::table('promotions')->insertGetId([
            'code' => $code, 'discount_type' => 'percentage', 'discount_percentage_basis_points' => 1000, 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_the_migration_brings_old_codes_to_the_normal_form_and_is_idempotent(): void
    {
        $capital = $this->raw('Лято10');
        $already = $this->raw('summer20');

        $this->migration()->up();
        $this->migration()->up();

        $this->assertSame('лято10', DB::table('promotions')->where('id', $capital)->value('code'));
        $this->assertSame('summer20', DB::table('promotions')->where('id', $already)->value('code'));
    }

    public function test_the_migration_refuses_when_two_codes_would_collide_and_changes_nothing(): void
    {
        // binary comparison on SQLite lets both exist; MySQL's collation would have refused the second insert already
        try {
            $this->raw('Лято10');
            $this->raw('ЛЯТО10');
        } catch (QueryException) {
            $this->markTestSkipped('this database already refuses two codes that differ only in case');
        }

        try {
            $this->migration()->up();
            $this->fail('the migration must refuse');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('1', $exception->getMessage(), 'the number of colliding groups is reported');
            $this->assertStringNotContainsString('Лято', $exception->getMessage(), 'counts only, never the codes');
        }

        $this->assertEqualsCanonicalizing(['Лято10', 'ЛЯТО10'], DB::table('promotions')->pluck('code')->all());
    }
}
