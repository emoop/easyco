<?php

namespace App\Rules;

use App\Services\PostalCodes;
use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Arr;

/**
 * A postal code that is valid in the country it belongs to (VAL-3b): the Laravel / Filament boundary of `PostalCodes::parse()`, the one factory. The country is the value of
 * `$countryField` in the same data (a dotted path works: `invoice.country`), or `forCountry()` for a form that holds its own state. A BLANK value passes: whether the field is
 * required is another rule's business, as it always was. A value with no country to judge it in is refused with its own message, never let through.
 */
final class ValidPostalCode implements DataAwareRule, ValidationRule
{
    /** @var array<string, mixed> */
    private array $data = [];

    public function __construct(
        private readonly string $countryField = 'country',
        private readonly ?string $fixedCountry = null,
    ) {
    }

    /** For a form that holds its own state (the admin's delivery change): the country is the one the form shows. */
    public static function forCountry(?string $country): self
    {
        return new self(fixedCountry: $country === null ? '' : $country);
    }

    /** @param  array<string, mixed>  $data */
    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            $fail('storefront.postal_code_invalid')->translate();

            return;
        }

        if (trim($value) === '') {
            return;
        }

        $country = $this->fixedCountry ?? $this->data[$this->countryField] ?? Arr::get($this->data, $this->countryField);
        $country = is_string($country) ? strtoupper(trim($country)) : '';

        if (preg_match('/^[A-Z]{2}$/', $country) !== 1) {
            $fail('storefront.postal_code_needs_country')->translate();

            return;
        }

        if (PostalCodes::parse($value, $country) === null) {
            $fail($country === 'BG' ? 'storefront.checkout_postal_code_invalid' : 'storefront.postal_code_invalid')->translate();
        }
    }
}
