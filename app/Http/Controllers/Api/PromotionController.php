<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Rules\PlainText;
use App\Services\Exceptions\PromotionInvalidException;
use App\Services\PromotionWriter;
use App\Support\StoreDateTime;
use DateTimeImmutable;
use EasyCo\Pricing\BasisPoints;
use EasyCo\Pricing\Currency;
use EasyCo\Pricing\DefaultCurrency;
use EasyCo\Pricing\Money;
use EasyCo\Promotions\Contracts\PromotionRepository;
use EasyCo\Promotions\Promotion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * HTTP surface for the global, reusable Promotion set. Deliberately
 * minimal, mirroring BrandController's style: no auth, no form request
 * class, no resource transformer — store()/index() only, no
 * update/delete for now. The write is PromotionWriter's, the admin's one
 * writer (VAL-4c): the same validation, the same audit entry, the same hooks.
 *
 * PERCENT CEILINGS, different on purpose: a promo code may be up to 100 %
 * (a gift code: the whole base); a price list or campaign stays under 100 %
 * (PriceListWriter refuses 100). 0 % and 0.00 are refused by the writer.
 *
 * NO PromotionScope attach/list/detach here, and NO Cart integration —
 * both are separate, later prompts. This controller only lets a
 * merchant create and list promo codes.
 */
class PromotionController extends Controller
{
    public function __construct(
        private readonly PromotionRepository $promotions,
        private readonly PromotionWriter $writer,
    ) {
    }

    /**
     * The three amounts (discount_amount, minimum_spend, maximum_spend) are
     * plain decimal STRINGS, checked against exactly the shape and the
     * precision Money::fromDecimal() parses them with further down:
     *
     *  - at most 9 integer digits, so the biginteger of minor units cannot
     *    overflow (999999999.99 EUR is 99999999999 minor units);
     *  - no more fractional digits than the currency has places;
     *  - no sign (a negative discount is not something this endpoint accepts),
     *    no exponent, no thousands separator, no spaces, no comma.
     *
     * `numeric|min:0` alone is NOT enough, and its failure mode is a 500 rather
     * than a 422: `1e5` passes `numeric`, and then Money::fromDecimal() throws
     * an uncaught InvalidArgumentException; `1,5` does the same. A value with
     * more decimals than the currency uses is silently ROUNDED half-up by Money
     * — Money is deliberately left exactly as it is (see its own docblock), so
     * the scale is refused here instead: a merchant who typed 10.999 must be
     * told, not quietly charged 11.00.
     */
    public function store(Request $request): JsonResponse
    {
        $currency = DefaultCurrency::get();
        $amount = self::plainAmountPattern($currency);

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:255', new PlainText()],
            'discount_type' => 'required|in:percentage,fixed_amount',
            'percentage_basis_points' => 'required_if:discount_type,percentage|prohibited_if:discount_type,fixed_amount|integer|min:0|max:10000',
            'discount_amount' => ['required_if:discount_type,fixed_amount', 'prohibited_if:discount_type,percentage', 'numeric', 'min:0', 'regex:'.$amount],
            'individual_use_only' => 'boolean',
            'exclude_sale_items' => 'boolean',
            'new_customers_only' => 'boolean',
            'minimum_spend' => ['nullable', 'numeric', 'min:0', 'regex:'.$amount],
            'maximum_spend' => ['nullable', 'numeric', 'min:0', 'regex:'.$amount],
            // The ceiling is each column's own width (unsignedInteger):
            // usage_limit_* are counts, and 4294967295 is the widest value the
            // column can hold — its refusal of 4294967296 is what makes the
            // difference a 422 field error rather than a 500 from MySQL. min:1
            // stays: "0 uses allowed" is not a limit, it is a disabled coupon.
            'usage_limit_total' => 'nullable|integer|min:1|max:4294967295',
            'usage_limit_per_customer' => 'nullable|integer|min:1|max:4294967295',
            'usage_limit_items' => 'nullable|integer|min:1|max:4294967295',
            // VAL-1: StoreDateTime is the one reader — text without an offset is the store's wall clock, ISO 8601 with an offset keeps
            // it; the columns are TIMESTAMPs, so past 2038-01-19 is a 422, never a 500 from MySQL
            'valid_from' => ['nullable', 'string', self::storeDateRule()],
            'valid_until' => ['nullable', 'string', self::storeDateRule()],
            // P5: a PUBLIC code is listed in every customer's cart, so it must carry a short plain-text description for them.
            'is_public' => 'boolean',
            'public_description' => ['nullable', 'string', 'max:120', 'required_if:is_public,true,1', new PlainText()],
        ], self::amountFormatMessages());

        // VAL-4c: the SAME writer as the admin form (its validation, its audit entry, its hooks). This controller only checks the SHAPE of the JSON above and hands the values over in the writer's own form: the percent as the
        // text a merchant types (0 and 0.00 are refused by the writer, not here), the amounts as the decimal strings the pattern above already allowed.
        $data = [
            'code' => $validated['code'],
            'discount_type' => $validated['discount_type'],
            'percentage' => isset($validated['percentage_basis_points']) ? BasisPoints::of((int) $validated['percentage_basis_points'])->text() : null,
            'discount_amount' => isset($validated['discount_amount']) ? (string) $validated['discount_amount'] : null,
            'individual_use_only' => $validated['individual_use_only'] ?? false,
            'exclude_sale_items' => $validated['exclude_sale_items'] ?? false,
            'new_customers_only' => $validated['new_customers_only'] ?? false,
            'minimum_spend' => isset($validated['minimum_spend']) ? (string) $validated['minimum_spend'] : null,
            'maximum_spend' => isset($validated['maximum_spend']) ? (string) $validated['maximum_spend'] : null,
            'usage_limit_total' => $validated['usage_limit_total'] ?? null,
            'usage_limit_per_customer' => $validated['usage_limit_per_customer'] ?? null,
            'usage_limit_items' => $validated['usage_limit_items'] ?? null,
            'valid_from' => $validated['valid_from'] ?? null,
            'valid_until' => $validated['valid_until'] ?? null,
            'is_public' => (bool) ($validated['is_public'] ?? false),
            'public_description' => $validated['public_description'] ?? null,
            'is_active' => true,
            'scopes' => [],
        ];

        try {
            $promotion = $this->writer->create($data);
        } catch (PromotionInvalidException $exception) {
            // the writer names the admin form's fields; the API's own name for the percent is `percentage_basis_points`
            $errors = [];

            foreach ($exception->errors as $field => $messages) {
                $errors[$field === 'percentage' ? 'percentage_basis_points' : $field] = $messages;
            }

            throw ValidationException::withMessages($errors);
        }

        return response()->json($this->toListItem($promotion), 201);
    }

    /** A date StoreDateTime::parse() reads that fits a TIMESTAMP column. */
    private static function storeDateRule(): \Closure
    {
        return static function (string $attribute, mixed $value, \Closure $fail): void {
            $instant = StoreDateTime::tryParse($value);

            if ($instant === null || ! StoreDateTime::fitsTimestamp($instant)) {
                $fail(__('promotions.errors.date_invalid'));
            }
        };
    }

    public function index(): JsonResponse
    {
        $promotions = array_map(
            fn (Promotion $promotion) => $this->toListItem($promotion),
            $this->promotions->all()
        );

        return response()->json($promotions);
    }

    /**
     * The one pattern all three amounts share: digits only, an optional dot
     * with at most as many decimals as the currency has minor-unit places, at
     * most nine integer digits, anchored at both ends so a leading/trailing
     * space is a refusal rather than a silent trim.
     *
     * A 0-decimal currency takes the branch below, not the common pattern:
     * interpolating `{1,0}` would hand the `regex` rule the invalid pattern
     * `\d{1,0}`, which Laravel refuses as malformed — a 500 for EVERY request
     * through this endpoint while that currency is configured, whatever the
     * amount. JPY/KRW amounts are whole units, so no fractional group at all.
     */
    private static function plainAmountPattern(Currency $currency): string
    {
        $places = $currency->decimalPlaces();

        if ($places === 0) {
            return '/^\d{1,9}$/';
        }

        return '/^\d{1,9}(\.\d{1,'.$places.'})?$/';
    }

    /**
     * `regex` is the only rule here whose framework message would be the bare
     * "format is invalid" sentence, and this project's own lang key says what a
     * merchant actually has to type.
     *
     * @return array<string, string>
     */
    private static function amountFormatMessages(): array
    {
        return [
            'discount_amount.regex' => __('validation.money_format'),
            'minimum_spend.regex' => __('validation.money_format'),
            'maximum_spend.regex' => __('validation.money_format'),
        ];
    }

    private function toListItem(Promotion $promotion): array
    {
        return [
            'id' => $promotion->id(),
            'code' => $promotion->code(),
            'discount_type' => $promotion->discountType()->value,
            'percentage_basis_points' => $promotion->percentageBasisPoints(),
            'discount_amount' => $this->moneyToArray($promotion->discountAmount()),
            'individual_use_only' => $promotion->individualUseOnly(),
            'exclude_sale_items' => $promotion->excludeSaleItems(),
            'minimum_spend' => $this->moneyToArray($promotion->minimumSpend()),
            'maximum_spend' => $this->moneyToArray($promotion->maximumSpend()),
            'new_customers_only' => $promotion->newCustomersOnly(),
            'usage_limit_total' => $promotion->usageLimitTotal(),
            'usage_limit_per_customer' => $promotion->usageLimitPerCustomer(),
            'usage_limit_items' => $promotion->usageLimitItems(),
            'valid_from' => $promotion->validFrom()?->format(DateTimeImmutable::ATOM),
            'valid_until' => $promotion->validUntil()?->format(DateTimeImmutable::ATOM),
            'status' => $promotion->status()->value,
            'is_public' => $promotion->isPublic(),
            'public_description' => $promotion->publicDescription(),
        ];
    }

    private function moneyToArray(?Money $money): ?array
    {
        if ($money === null) {
            return null;
        }

        return ['amount' => $money->decimalValue(), 'currency' => $money->currency()->code()];
    }
}
