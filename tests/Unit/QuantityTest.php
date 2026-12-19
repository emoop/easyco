<?php

namespace Tests\Unit;

use App\Rules\ValidQuantity;
use App\Services\Quantities;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** VAL-4a: the one factory of a quantity (validation-architecture.md §3.1, «Quantity») and its Laravel rule. */
class QuantityTest extends TestCase
{
    /** @return array<string, array{0: mixed, 1: int}> */
    public static function accepted(): array
    {
        return ['the text 1' => ['1', 1], 'the number 1' => [1, 1], 'spaces around' => [' 2 ', 2], 'leading zeros' => ['007', 7], 'the cap' => [99, 99], 'the cap as text' => ['99', 99]];
    }

    #[DataProvider('accepted')]
    public function test_a_whole_number_within_the_cap_is_a_quantity(mixed $raw, int $expected): void
    {
        $this->assertSame($expected, Quantities::parse($raw)?->value());
    }

    /** @return array<string, array{0: mixed}> */
    public static function refused(): array
    {
        return [
            'zero' => [0], 'text zero' => ['0'], 'negative' => [-1], 'negative text' => ['-1'], 'over the cap' => [100], 'over the cap as text' => ['100'],
            'a decimal text' => ['1.5'], 'a decimal comma' => ['1,5'], 'an exponent' => ['1e2'], 'a sign' => ['+2'], 'a space inside' => ['1 000'], 'empty' => [''], 'spaces only' => ['  '],
            'null' => [null], 'a list' => [[]], 'a float' => [1.5], 'a whole float' => [2.0], 'true' => [true], 'hex' => ['0x1A'], 'too long for an integer' => ['99999999999999999999'],
            'non-latin digits' => ['١٢'],
        ];
    }

    #[DataProvider('refused')]
    public function test_everything_else_is_refused(mixed $raw): void
    {
        $this->assertNull(Quantities::parse($raw));
    }

    public function test_a_caller_with_another_maximum_passes_it(): void
    {
        $this->assertSame(150, Quantities::parse('150', 500)?->value());
        $this->assertNull(Quantities::parse(501, 500));
        $this->assertNull(Quantities::parse('99999999999999999999', PHP_INT_MAX), 'never clamped to the largest integer');
        $this->assertNull(Quantities::parse(0, 500), 'the floor stays 1 whatever the maximum');
    }

    /** @return array<string, array{0: mixed, 1: string, 2: array<string, int>}> */
    public static function messages(): array
    {
        return [
            'a decimal' => ['1.5', 'validation.integer', []],
            'a word' => ['two', 'validation.integer', []],
            'zero' => ['0', 'validation.min.numeric', ['min' => 1]],
            'negative' => [-3, 'validation.min.numeric', ['min' => 1]],
            'over the cap' => [100, 'validation.max.numeric', ['max' => 99]],
        ];
    }

    /** @param  array<string, int>  $replace */
    #[DataProvider('messages')]
    public function test_the_rule_says_why_in_laravels_own_messages(mixed $raw, string $key, array $replace): void
    {
        $validator = Validator::make(['quantity' => $raw], ['quantity' => ['required', new ValidQuantity()]]);

        $this->assertSame([__($key, ['attribute' => 'quantity'] + $replace)], $validator->errors()->get('quantity'));
    }

    public function test_the_rule_passes_a_quantity_and_leaves_blank_to_required(): void
    {
        $this->assertTrue(Validator::make(['quantity' => ' 2 '], ['quantity' => [new ValidQuantity()]])->passes());
        $this->assertTrue(Validator::make(['quantity' => ''], ['quantity' => [new ValidQuantity()]])->passes());
        $this->assertTrue(Validator::make(['quantity' => ''], ['quantity' => ['required', new ValidQuantity()]])->fails());
    }
}
