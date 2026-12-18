<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The postcode of a delivery to an ADDRESS (COUR-2a.5), as the checkout names it. Since VAL-3b it holds no rule of its own: it is `ValidPostalCode` (the Laravel boundary of
 * `PostalCodes::parse()`, the one factory) reading the country from `$countryField` of the same request. Bulgaria has many villages and small towns with the same name in different
 * regions, so the postcode (with the region) is what identifies the place.
 */
final class DeliveryPostalCode implements DataAwareRule, ValidationRule
{
    private ValidPostalCode $rule;

    public function __construct(string $countryField = 'country')
    {
        $this->rule = new ValidPostalCode($countryField);
    }

    /** @param  array<string, mixed>  $data */
    public function setData(array $data): static
    {
        $this->rule->setData($data);

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $this->rule->validate($attribute, $value, $fail);
    }
}
