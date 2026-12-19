<?php

namespace App\Rules;

use App\Services\Quantities;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The boundary form of `App\Services\Quantities::parse()` (VAL-4a): the same answer, told in Laravel's own messages (not a whole number; below 1; above the maximum). A blank value
 * is not judged here: whether the field is required stays the caller's `required`. `$max` null is the cart line cap.
 */
final class ValidQuantity implements ValidationRule
{
    public function __construct(private readonly ?int $max = null)
    {
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $max = $this->max ?? Quantities::CART_LINE_MAX;

        if (Quantities::parse($value, $max) !== null) {
            return;
        }

        if (Quantities::parse($value, PHP_INT_MAX) !== null) {
            $fail('validation.max.numeric')->translate(['max' => $max]);

            return;
        }

        $wholeBelowOne = (is_int($value) && $value < 1) || (is_string($value) && preg_match('/^\s*(-\d+|0+)\s*$/', $value) === 1);
        $wholeBelowOne ? $fail('validation.min.numeric')->translate(['min' => 1]) : $fail('validation.integer')->translate();
    }
}
