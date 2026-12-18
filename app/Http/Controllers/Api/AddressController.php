<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AddressResolver;
use App\Settings\CheckoutFormSettings;
use App\Settings\CheckoutRegionPolicy;
use App\Settings\RegionMode;
use App\Settings\StoreLocale;
use Illuminate\Validation\ValidationException;
use App\Rules\KnownCountryCode;
use App\Rules\PlainText;
use App\Rules\ValidPhone;
use App\Rules\ValidPostalCode;
use App\Services\PhoneNumbers;
use App\Services\PostalCodes;
use EasyCo\Address\Address;
use EasyCo\Address\Contracts\AddressRepository;
use EasyCo\Address\Enums\AddressDeliveryType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * The Address HTTP surface — see address-domain-design.md §1/§2.
 *
 * CHK-PP-3: it writes STREET addresses only; an office or a locker is a 422 on `delivery_type`. Stored pick-up rows are still read.
 *
 * store() works for a guest or a logged-in customer, auto-associating
 * to the account when logged in — exactly the same
 * Auth::guard('customer')->check() pattern CartController::
 * currentOrNewCart() uses for its own accountId resolution.
 *
 * index()/update() are auth:customer-only (see routes/api.php): a
 * guest address has no provable ownership after the fact, so listing
 * and updating are simply not available to guests at all, by design,
 * not an oversight — there is no equivalent of Cart's session-token
 * identification here.
 *
 * update()'s ownership check returns 404, not 403, for an address
 * belonging to a different account — same "don't reveal that a
 * resource exists for someone else" reasoning
 * ProductCategoryController::destroy()/findOwnedPivot() already uses
 * for a cross-product pivot.
 */
class AddressController extends Controller
{
    public function __construct(
        private readonly AddressRepository $addresses,
        private readonly CheckoutRegionPolicy $regionPolicy,
        private readonly CheckoutFormSettings $formSettings,
    ) {
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $this->validatedInput($request);

        $accountId = $this->currentAccountId();

        // ACC-2b: at most SAVED_LIMIT saved addresses per account. Only here: checkout never refuses, it just stops saving.
        // SEC-5e: the count and the insert are ONE unit of work under a lock on the account's row (the first statement of the transaction, so the
        // count that follows reads what every earlier request committed): two requests of one account queue up, and the second one counts the first one's address.
        $address = DB::transaction(function () use ($validated, $accountId): Address {
            if ($accountId !== null) {
                DB::table('accounts')->where('id', $accountId)->lockForUpdate()->value('id');

                if (count(AddressResolver::streetOnly($this->addresses->findByAccountId($accountId))) >= AddressResolver::SAVED_LIMIT) {
                    throw ValidationException::withMessages(['address_limit' => __('account.addresses.limit', ['max' => AddressResolver::SAVED_LIMIT], app(StoreLocale::class)->current())]);
                }
            }

            return $this->createAddress($validated, $accountId);
        });

        return response()->json($this->toArray($address), 201);
    }

    /** @param  array<string, mixed>  $validated */
    private function createAddress(array $validated, ?string $accountId): Address
    {
        $address = Address::create(
            deliveryType: AddressDeliveryType::from($validated['delivery_type']),
            recipientFirstName: $validated['recipient_first_name'],
            recipientLastName: $validated['recipient_last_name'],
            phone: $validated['phone'],
            accountId: $accountId,
            country: $validated['country'] ?? null,
            city: $validated['city'] ?? null,
            postalCode: $validated['postal_code'] ?? null,
            addressLine1: $validated['address_line_1'] ?? null,
            addressLine2: $validated['address_line_2'] ?? null,
            region: $this->regionOf($validated),
        );

        $this->addresses->save($address);

        return $address;
    }

    public function index(Request $request): JsonResponse
    {
        $accountId = (string) Auth::guard('customer')->id();

        $defaultId = $this->addresses->defaultAddressId($accountId);

        $items = array_map(
            fn (Address $address) => $this->toArray($address) + ['is_default' => $address->id() === $defaultId],
            $this->addresses->findByAccountId($accountId)
        );

        return response()->json(['data' => $items]);
    }

    public function update(Request $request, string $addressId): JsonResponse
    {
        $address = $this->addresses->findById($addressId);

        if ($address === null || $address->accountId() !== (string) Auth::guard('customer')->id()) {
            return response()->json([
                'message' => "No address \"{$addressId}\" found.",
            ], 404);
        }

        $validated = $this->validatedInput($request);

        $address->update(
            deliveryType: AddressDeliveryType::from($validated['delivery_type']),
            recipientFirstName: $validated['recipient_first_name'],
            recipientLastName: $validated['recipient_last_name'],
            phone: $validated['phone'],
            country: $validated['country'] ?? null,
            city: $validated['city'] ?? null,
            postalCode: $validated['postal_code'] ?? null,
            addressLine1: $validated['address_line_1'] ?? null,
            addressLine2: $validated['address_line_2'] ?? null,
            region: $this->regionOf($validated),
        );

        $this->addresses->save($address);

        return response()->json($this->toArray($address));
    }

    /** ACC-2b: DELETE /api/addresses/{addressId}: only the owner's; another account's and an unknown id are the same 404. 204, no body. */
    public function destroy(string $addressId): Response|JsonResponse
    {
        if (! $this->addresses->deleteOwned($addressId, (string) Auth::guard('customer')->id())) {
            return $this->notFound($addressId);
        }

        return response()->noContent();
    }

    /** ACC-2b: POST /api/addresses/{addressId}/default: idempotent; the same 404 rule. Answers the address (with is_default). */
    public function setDefault(string $addressId): JsonResponse
    {
        $accountId = (string) Auth::guard('customer')->id();

        if (! $this->addresses->setDefault($addressId, $accountId)) {
            return $this->notFound($addressId);
        }

        return response()->json($this->toArray($this->addresses->findById($addressId)) + ['is_default' => true]);
    }

    private function notFound(string $addressId): JsonResponse
    {
        return response()->json(['message' => "No address \"{$addressId}\" found."], 404);
    }

    /**
     * The submitted country is trimmed and uppercased BEFORE it is validated
     * (a customer typing "bg" is not wrong), then checked against the country
     * list for BOTH delivery types: the domain only checks the shape.
     *
     * @return array<string, mixed>
     */
    private function validatedInput(Request $request): array
    {
        // CHK-PP-3: the address book holds street addresses only. Said first and alone, before any field is judged.
        if ($request->input('delivery_type') === AddressDeliveryType::PICKUP_POINT->value) {
            throw ValidationException::withMessages(['delivery_type' => __('account.addresses.street_only', [], app(StoreLocale::class)->current())]);
        }

        if ($request->has('country')) {
            $request->merge(['country' => KnownCountryCode::normalize($request->input('country'))]);
        }

        $validated = $request->validate($this->validationRules(), [
            'country.required' => __('delivery.country.required'),
        ]);

        // Stored as E.164 (stage PH-1): the rule has just judged the number against this address's country.
        $validated['phone'] = PhoneNumbers::e164($validated['phone'], $validated['country'] ?? null) ?? $validated['phone'];

        // VAL-3b: stored in the postcode's one normal form (the rule has just judged it against this address's country); a blank one stays as the field was (optional).
        if (isset($validated['postal_code']) && trim((string) $validated['postal_code']) !== '') {
            $validated['postal_code'] = PostalCodes::normalised($validated['postal_code'], $validated['country'] ?? null);
        }

        return $validated;
    }

    /**
     * Every field here is stored in a varchar(255) column, so max:255 makes an
     * overlong value a 422 field error rather than a 500 from MySQL, and
     * PlainText refuses a control character or a bidirectional formatting
     * character (special characters such as `<` and `&` are allowed and are
     * escaped where they are displayed, never stripped here).
     *
     * The phone is judged by the rules of the address's country (ValidPhone, stage PH-1) and stored as E.164; max:32 only guards the raw input.
     *
     * @return array<string, mixed>
     */
    private function validationRules(): array
    {
        return [
            'delivery_type' => 'required|in:street_address',
            'recipient_first_name' => ['required', 'string', 'max:100', new PlainText()],
            'recipient_last_name' => ['required', 'string', 'max:100', new PlainText()],
            'phone' => ['required', 'string', 'max:32', new PlainText(), new ValidPhone('country', mobileOnly: $this->formSettings->phoneMobileOnly())],
            'country' => ['required', 'string', new KnownCountryCode('delivery.country.invalid')],
            'city' => ['required', 'string', 'max:255', new PlainText()],
            'address_line_1' => ['required', 'string', 'max:255', new PlainText()],
            'postal_code' => ['nullable', 'string', 'max:255', new PlainText(), new ValidPostalCode('country')],
            'address_line_2' => ['nullable', 'string', 'max:255', new PlainText()],
            // The fields of an office or a locker have no place on a street address.
            'carrier_code' => 'prohibited',
            'pickup_point_reference' => 'prohibited',
            'pickup_point_name' => 'prohibited',
            'pickup_point_address' => 'prohibited',
            'settlement' => 'prohibited',
            'pickup_point_kind' => 'prohibited',
            // The REGION of a street address (checkout RN-1); the merchant's per-country rule is applied by regionOf().
            'region' => ['nullable', 'string', 'max:100', new PlainText()],
        ];
    }

    /**
     * The region to store, by the merchant's rule for the address's country (RN-1, design 2.4): optional: trimmed or NULL; required: a blank
     * one is a 422 on `region`; hidden: ignored (NULL).
     *
     * @param  array<string, mixed>  $validated
     *
     * @throws ValidationException
     */
    private function regionOf(array $validated): ?string
    {
        $value = isset($validated['region']) ? trim((string) $validated['region']) : '';

        return match ($this->regionPolicy->modeFor((string) $validated['country'])) {
            RegionMode::HIDDEN => null,
            RegionMode::REQUIRED => $value !== '' ? $value : throw ValidationException::withMessages(['region' => __('validation.region_required')]),
            RegionMode::OPTIONAL => $value === '' ? null : $value,
        };
    }

    private function currentAccountId(): ?string
    {
        return Auth::guard('customer')->check() ? (string) Auth::guard('customer')->id() : null;
    }

    private function toArray(Address $address): array
    {
        return [
            'id' => $address->id(),
            'account_id' => $address->accountId(),
            'delivery_type' => $address->deliveryType()->value,
            'recipient_first_name' => $address->recipientFirstName(),
            'recipient_last_name' => $address->recipientLastName(),
            'phone' => $address->phone(),
            'country' => $address->country(),
            'city' => $address->city(),
            'postal_code' => $address->postalCode(),
            'address_line_1' => $address->addressLine1(),
            'address_line_2' => $address->addressLine2(),
            // COUR-2a.6: rows saved with a display name («Спиди») are read as the courier's code, so the page matches them to its method
            'carrier_code' => app(\App\Couriers\CourierDirectory::class)->canonicalCode($address->carrierCode()),
            'pickup_point_reference' => $address->pickupPointReference(),
            'settlement' => $address->settlement(),
            'pickup_point_name' => $address->pickupPointName(),
            'pickup_point_address' => $address->pickupPointAddress(),
            'pickup_point_kind' => $address->pickupPointKind(),
            'region' => $address->region(),
        ];
    }
}
