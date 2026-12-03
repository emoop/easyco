<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AddressResolver;
use App\Services\PickupKindSource;
use App\Settings\CheckoutFormSettings;
use App\Settings\CheckoutRegionPolicy;
use App\Settings\RegionMode;
use App\Settings\StoreLocale;
use Illuminate\Validation\ValidationException;
use App\Rules\KnownCountryCode;
use App\Rules\PlainText;
use App\Rules\ValidPhone;
use App\Services\PhoneNumbers;
use EasyCo\Address\Address;
use EasyCo\Address\Contracts\AddressRepository;
use EasyCo\Address\Enums\AddressDeliveryType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

/**
 * The Address HTTP surface — see address-domain-design.md §1/§2.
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
        private readonly PickupKindSource $pickupKinds,
        private readonly CheckoutRegionPolicy $regionPolicy,
        private readonly CheckoutFormSettings $formSettings,
    ) {
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $this->validatedInput($request);

        // ACC-2b: at most SAVED_LIMIT saved addresses per account. Only here: checkout never refuses, it just stops saving.
        $accountId = $this->currentAccountId();

        if ($accountId !== null && count(AddressResolver::streetOnly($this->addresses->findByAccountId($accountId))) >= AddressResolver::SAVED_LIMIT) {
            throw ValidationException::withMessages(['address_limit' => __('account.addresses.limit', ['max' => AddressResolver::SAVED_LIMIT], app(StoreLocale::class)->current())]);
        }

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
            carrierCode: app(\App\Couriers\CourierDirectory::class)->canonicalCode($validated['carrier_code'] ?? null),
            pickupPointReference: $validated['pickup_point_reference'] ?? null,
            settlement: $validated['settlement'] ?? null,
            pickupPointName: $validated['pickup_point_name'] ?? null,
            pickupPointAddress: $validated['pickup_point_address'] ?? null,
            pickupPointKind: $this->kindOf($validated),
            region: $this->regionOf($validated),
        );

        $this->addresses->save($address);

        return response()->json($this->toArray($address), 201);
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
            carrierCode: app(\App\Couriers\CourierDirectory::class)->canonicalCode($validated['carrier_code'] ?? null),
            pickupPointReference: $validated['pickup_point_reference'] ?? null,
            settlement: $validated['settlement'] ?? null,
            pickupPointName: $validated['pickup_point_name'] ?? null,
            pickupPointAddress: $validated['pickup_point_address'] ?? null,
            pickupPointKind: $this->kindOf($validated),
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
        if ($request->has('country')) {
            $request->merge(['country' => KnownCountryCode::normalize($request->input('country'))]);
        }

        $validated = $request->validate($this->validationRules(), [
            'country.required' => __('delivery.country.required'),
        ]);

        // Stored as E.164 (stage PH-1): the rule has just judged the number against this address's country.
        $validated['phone'] = PhoneNumbers::e164($validated['phone'], $validated['country'] ?? null) ?? $validated['phone'];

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
            'delivery_type' => 'required|in:street_address,pickup_point',
            'recipient_first_name' => ['required', 'string', 'max:100', new PlainText()],
            'recipient_last_name' => ['required', 'string', 'max:100', new PlainText()],
            'phone' => ['required', 'string', 'max:32', new PlainText(), new ValidPhone('country', mobileOnly: $this->formSettings->phoneMobileOnly())],
            // Required for BOTH delivery types (owner decision D1): a pickup point is in a country too.
            'country' => ['required', 'string', new KnownCountryCode('delivery.country.invalid')],
            'city' => ['required_if:delivery_type,street_address', 'prohibited_if:delivery_type,pickup_point', 'string', 'max:255', new PlainText()],
            'address_line_1' => ['required_if:delivery_type,street_address', 'prohibited_if:delivery_type,pickup_point', 'string', 'max:255', new PlainText()],
            'postal_code' => ['nullable', 'prohibited_if:delivery_type,pickup_point', 'string', 'max:255', new PlainText()],
            'address_line_2' => ['nullable', 'prohibited_if:delivery_type,pickup_point', 'string', 'max:255', new PlainText()],
            // Delivery type is the only thing that may vary these three: they
            // keep their required_if/prohibited_if shape exactly. What is added
            // is a WIDTH and CONTENT guard — each is stored in a varchar(255)
            // column, so max:255 makes an overlong value a 422 field error
            // rather than a 500 from MySQL, and PlainText refuses a control
            // character or a bidirectional override.
            'carrier_code' => ['required_if:delivery_type,pickup_point', 'prohibited_if:delivery_type,street_address', 'string', 'max:255', new PlainText()],
            // IDENTIFIED (reference) or DESCRIBED (pickup_point_address): the reference and the name are optional (checkout form v2, section 3).
            'pickup_point_reference' => ['nullable', 'prohibited_if:delivery_type,street_address', 'string', 'max:255', new PlainText()],
            // The display snapshot of the chosen office (stage 4f): what the customer saw, required for a NEW pickup address and
            // refused for a street address. Text for people; the reference above is the identifier, and nothing verifies these.
            'pickup_point_name' => ['nullable', 'prohibited_if:delivery_type,street_address', 'string', 'max:255', new PlainText()],
            'pickup_point_address' => ['required_if:delivery_type,pickup_point', 'prohibited_if:delivery_type,street_address', 'string', 'max:255', new PlainText()],
            'settlement' => ['required_if:delivery_type,pickup_point', 'prohibited_if:delivery_type,street_address', 'string', 'max:255', new PlainText()],
            // The KIND of the pickup point (stage 5g-2a): office | locker, optional; a street address has none.
            'pickup_point_kind' => ['nullable', 'prohibited_if:delivery_type,street_address', 'string', 'in:office,locker'],
            // The REGION of a street address (checkout RN-1); the merchant's per-country rule is applied by regionOf().
            'region' => ['nullable', 'prohibited_if:delivery_type,pickup_point', 'string', 'max:100', new PlainText()],
        ];
    }

    /**
     * The pickup kind to store, read through the ONE seam (stage 5g-2a): a claim today. Null for a street address or when none is stated.
     *
     * @param  array<string, mixed>  $validated
     */
    private function kindOf(array $validated): ?string
    {
        if (($validated['delivery_type'] ?? null) !== AddressDeliveryType::PICKUP_POINT->value) {
            return null;
        }

        return $this->pickupKinds->kindFor((string) $validated['carrier_code'], $validated['pickup_point_reference'] ?? null, $validated['pickup_point_kind'] ?? null)?->value;
    }

    /**
     * The region to store, by the merchant's rule for the address's country (RN-1, design 2.4): optional: trimmed or NULL; required: a blank
     * one is a 422 on `region`; hidden: ignored (NULL). A pickup point has none.
     *
     * @param  array<string, mixed>  $validated
     *
     * @throws ValidationException
     */
    private function regionOf(array $validated): ?string
    {
        if (($validated['delivery_type'] ?? null) !== AddressDeliveryType::STREET_ADDRESS->value) {
            return null;
        }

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
