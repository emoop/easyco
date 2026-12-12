# Module API

*(MOD-1, extended in MOD-2 (1.1), MOD-4 (1.2), MOD-7a (1.3) and MOD-7b (1.4); the design is `paid-modules-design.md` §1.3, §4.4. This file is generic: it names no module.)*

A **module** is a composer package of type `easyco-module` that plugs into the core through a manifest (`EasyCo\Modules\ModuleManifest`). This file lists **every class a module may rely on**. Anything not listed here is **private to the core**, whatever its visibility: it may change or disappear in any release, and a module that uses it has no claim.

## 1. The version

The core states its module API version in `config/easyco.php`:

| Key | Meaning |
|---|---|
| `version` | the core's own release (`1.0.0`) |
| `module_api` | the version of **this file** (`1.4`) |

A module's manifest says which range of `module_api` it works with (`requiresModuleApi()`: `^1.0`, `~1.2` or an exact `1.0`). At boot the core registers the module only when the range fits; otherwise the module is **incompatible** and nothing of it is registered (one log line; the «Модули» page, MOD-3, says why).

## 2. Change rules

| Step | What may change | Who is told |
|---|---|---|
| **patch** (`1.0.0` → `1.0.1`) | nothing in this list: fixes inside the core | nobody |
| **minor** (`1.0` → `1.1`) | **additions only**: a new listed class, a new public method, a new optional parameter at the end, a new enum case | the changelog |
| **major** (`1.x` → `2.0`) | anything that breaks a listed class: a renamed or removed class or method, a changed parameter or return type, a removed enum case, a changed meaning | announced one release ahead; modules are released against the new major first |

Rules that follow:

1. A class or method in the list below changes its public signature **only in a major step**.
2. `module_api` is raised in the **same change** that alters the list: minor for an addition, major for a break. A change to a listed class without a change of `module_api` is a bug.
3. The core's tests read the list below and fail when a listed class or method disappears (`tests/Feature/Modules/ModuleApiListTest.php`). Removing a line from the list is a **major** step too: it must raise `module_api` to the next major.
4. A module never calls into a class that is not listed, never reads a table of the core directly, and never touches a core view.
5. A module reaches the core through: the classes below, the container keys of the carrier registry (`CarrierRegistration::*Key()`), hooks (`HookRegistry`), site settings through the module's own keys (`modules.<code>.*`), and its own tables (prefix chosen by the module).
6. A module follows [validation-architecture.md](validation-architecture.md): for every value, decision and state change that has an owner there (§3) it calls that owner and never writes the check again; the core checks what a module returns anyway (§5 there).

## 3. The list

The block below is read by the test. One entry per line: `Class` (it must exist), `Class::method` (the public method must exist), `Class::CASE` (the enum case or constant must exist). Lines starting with `#` are comments.

```module-api
# --- Module mechanism (package easyco/modules) ---
EasyCo\Modules\ModuleManifest
EasyCo\Modules\ModuleManifest::code
EasyCo\Modules\ModuleManifest::name
EasyCo\Modules\ModuleManifest::version
EasyCo\Modules\ModuleManifest::releasedOn
EasyCo\Modules\ModuleManifest::requiresModuleApi
EasyCo\Modules\ModuleManifest::provider
EasyCo\Modules\ModuleManifest::migrationsPath
EasyCo\Modules\ModuleManifest::langPath
EasyCo\Modules\ModuleManifest::filamentPages
EasyCo\Modules\ModuleManifest::features
EasyCo\Modules\ModuleGate
EasyCo\Modules\ModuleGate::allows
EasyCo\Modules\ModuleGate::decide
EasyCo\Modules\GateDecision
EasyCo\Modules\GateReason
EasyCo\Modules\GateReason::ALLOWED
EasyCo\Modules\GateReason::NOT_INSTALLED
EasyCo\Modules\GateReason::DISABLED
EasyCo\Modules\GateReason::INCOMPATIBLE
EasyCo\Modules\GateReason::INVALID
EasyCo\Modules\GateReason::UNKNOWN_FEATURE
EasyCo\Modules\GateReason::LICENCE_MISSING
EasyCo\Modules\GateReason::LICENCE_INVALID
EasyCo\Modules\GateReason::LICENCE_DOMAIN_MISMATCH
EasyCo\Modules\GateReason::LICENCE_EXPIRED_FOR_VERSION
EasyCo\Modules\LicenceState
EasyCo\Modules\LicenceState::LICENSED
EasyCo\Modules\LicenceState::MISSING
EasyCo\Modules\LicenceState::INVALID
EasyCo\Modules\LicenceState::DOMAIN_MISMATCH
EasyCo\Modules\LicenceState::EXPIRED_FOR_VERSION
EasyCo\Modules\ModuleRegistry
EasyCo\Modules\ModuleRegistry::modules
EasyCo\Modules\ModuleRegistry::find
EasyCo\Modules\ModuleInfo
EasyCo\Modules\ModuleState
EasyCo\Modules\ModuleState::ACTIVE
EasyCo\Modules\ModuleState::DISABLED
EasyCo\Modules\ModuleState::INCOMPATIBLE
EasyCo\Modules\ModuleState::INVALID
EasyCo\Modules\ModuleSettings
EasyCo\Modules\ModuleSettings::isEnabled
EasyCo\Modules\ModuleSettings::setEnabled
EasyCo\Modules\ModulePoints
EasyCo\Modules\ModulePoints::provide
EasyCo\Modules\ModulePoints::isProvided
EasyCo\Modules\ModulePoints::usable
EasyCo\Modules\ModulePoints::ASSEMBLER
EasyCo\Modules\ModulePoints::PANEL

# --- Shipping: the courier registry and its contracts (package easyco/shipping) ---
EasyCo\Shipping\Carrier\CarrierRegistry
EasyCo\Shipping\Carrier\CarrierRegistry::register
EasyCo\Shipping\Carrier\CarrierRegistry::has
EasyCo\Shipping\Carrier\CarrierRegistry::find
EasyCo\Shipping\Carrier\CarrierRegistry::all
EasyCo\Shipping\Carrier\CarrierRegistry::providing
EasyCo\Shipping\Carrier\CarrierRegistry::addCapability
EasyCo\Shipping\Carrier\CarrierRegistration
EasyCo\Shipping\Carrier\CarrierRegistration::descriptorKey
EasyCo\Shipping\Carrier\CarrierRegistration::optionsKey
EasyCo\Shipping\Carrier\CarrierRegistration::vouchersKey
EasyCo\Shipping\Carrier\CarrierRegistration::sizesKey
EasyCo\Shipping\Carrier\CarrierRegistration::mapKey
EasyCo\Shipping\Carrier\CarrierRegistration::trackingKey
EasyCo\Shipping\Carrier\CarrierRegistration::assemblerKey
EasyCo\Shipping\Carrier\CarrierRegistration::panelKey
EasyCo\Shipping\Carrier\CarrierRegistration::provides
EasyCo\Shipping\Carrier\CarrierCapability
EasyCo\Shipping\Carrier\CarrierCapability::RATE
EasyCo\Shipping\Carrier\CarrierCapability::PICKUP
EasyCo\Shipping\Carrier\CarrierCapability::LABEL
EasyCo\Shipping\Carrier\CarrierCapability::containerKey
EasyCo\Shipping\Contracts\CourierDescriptor
EasyCo\Shipping\Contracts\ShipmentVoucherGateway
EasyCo\Shipping\Contracts\ShipmentVoucherGateway::create
EasyCo\Shipping\Contracts\ShipmentVoucherGateway::findByReference
EasyCo\Shipping\Contracts\ShipmentVoucherGateway::cancel
EasyCo\Shipping\Contracts\ShipmentVoucherGateway::label
EasyCo\Shipping\Contracts\ShipmentVoucherGateway::labelForReference
EasyCo\Shipping\Contracts\ShippingRateProvider
EasyCo\Shipping\Contracts\ShippingRateProvider::quote
EasyCo\Shipping\Contracts\CourierHttp
EasyCo\Shipping\Contracts\CourierHttp::postJson
EasyCo\Shipping\Contracts\CourierHttp::get
EasyCo\Shipping\Carrier\ShipmentRequest
EasyCo\Shipping\Carrier\ShipmentOutcome
EasyCo\Shipping\Carrier\CourierCredentials
EasyCo\Shipping\Carrier\CourierResponse
EasyCo\Shipping\Carrier\CourierResponse::successful
EasyCo\Shipping\Carrier\CourierResponse::json
EasyCo\Shipping\Carrier\ShippingContext
EasyCo\Shipping\Carrier\ShippingQuote
EasyCo\Shipping\Carrier\CallBudget
EasyCo\Shipping\Carrier\HttpCall
EasyCo\Shipping\Carrier\CourierEnvironment
EasyCo\Shipping\Carrier\CourierField
EasyCo\Shipping\Carrier\CourierOption

# --- Shipping and shipments, in the app layer ---
App\Couriers\CourierSettings
App\Couriers\CourierSettings::key
App\Couriers\CourierSettings::fieldKey
App\Couriers\CourierSettings::isEnabled
App\Couriers\CourierSettings::option
App\Couriers\CourierSettings::environment
App\Couriers\CourierSettings::plainValues
App\Couriers\CourierSettings::secretState
App\Couriers\CourierSettings::credentials
App\Couriers\CourierDirectory
App\Couriers\CourierDirectory::descriptor
App\Couriers\CourierDirectory::optionsOf
App\Couriers\CourierDirectory::optionOf
App\Couriers\CourierDirectory::option
App\Couriers\CourierDirectory::hasGateway
App\Couriers\CourierDirectory::waybillMode
App\Couriers\CourierDirectory::trackingUrl
App\Couriers\CourierDirectory::installed
App\Couriers\CourierDirectory::enabled
App\Couriers\CourierDirectory::isEnabled
App\Couriers\CourierDirectory::isCallable
App\Couriers\CourierDirectory::allowedHosts
App\Couriers\CourierDirectory::canonicalCode
App\Couriers\CourierDirectory::displayName
App\Shipments\ShipmentService
App\Shipments\ShipmentService::create
App\Shipments\ShipmentService::resolveUnknown
App\Shipments\ShipmentService::cancel
App\Shipments\ShipmentService::label
App\Shipments\ShipmentDraftAssembler
App\Shipments\ShipmentDraftAssembler::assemble
App\Shipments\PreparedShipment
App\Shipments\PreparedShipment::orderId
App\Shipments\PreparedShipment::orderRevision
App\Shipments\PreparedShipment::carrierCode
App\Shipments\PreparedShipment::toRequest
App\Shipments\PreparedShipment::toSpec
App\Shipments\ShipmentRefusedException
App\Shipments\ShipmentResult
App\Services\OrderTrackingRecorder
App\Services\OrderTrackingRecorder::record

# --- 1.3 (MOD-7a): what a courier module needs to build a gateway and an assembler ---
# the closed error codes, the shapes a gateway returns, the way it talks to a courier
EasyCo\Shipping\Carrier\ShipmentError
EasyCo\Shipping\Carrier\ShipmentError::NOT_CONFIGURED
EasyCo\Shipping\Carrier\ShipmentError::AUTH_FAILED
EasyCo\Shipping\Carrier\ShipmentError::COURIER_UNAVAILABLE
EasyCo\Shipping\Carrier\ShipmentError::ACCOUNT_DISABLED
EasyCo\Shipping\Carrier\ShipmentError::ACCOUNT_OVERDUE
EasyCo\Shipping\Carrier\ShipmentError::RATE_LIMITED
EasyCo\Shipping\Carrier\ShipmentError::PHONE_INVALID
EasyCo\Shipping\Carrier\ShipmentError::CURRENCY_UNSUPPORTED
EasyCo\Shipping\Carrier\ShipmentError::COD_NOT_ALLOWED
EasyCo\Shipping\Carrier\ShipmentError::LOCKER_UNAVAILABLE
EasyCo\Shipping\Carrier\ShipmentError::INVALID_ORIGIN
EasyCo\Shipping\Carrier\ShipmentError::REJECTED
EasyCo\Shipping\Carrier\ShipmentError::CANNOT_CANCEL
EasyCo\Shipping\Carrier\ShipmentError::UNKNOWN_OUTCOME
EasyCo\Shipping\Carrier\ShipmentError::LABEL_UNAVAILABLE
EasyCo\Shipping\Carrier\ShipmentOutcome::ok
EasyCo\Shipping\Carrier\ShipmentOutcome::failed
EasyCo\Shipping\Carrier\ShipmentOutcome::unknown
EasyCo\Shipping\Carrier\ShipmentOutcome::isOk
EasyCo\Shipping\Carrier\CreatedShipment
EasyCo\Shipping\Carrier\LabelDocument
EasyCo\Shipping\Carrier\LabelDocument::link
EasyCo\Shipping\Carrier\LabelDocument::isLink
EasyCo\Shipping\Carrier\CallKind
EasyCo\Shipping\Carrier\CallKind::SYNC
EasyCo\Shipping\Carrier\CallKind::ADMIN
EasyCo\Shipping\Carrier\CallKind::BACKGROUND
EasyCo\Shipping\Carrier\CallKind::timeoutSeconds
EasyCo\Shipping\Carrier\CallKind::maxResponseBytes
EasyCo\Shipping\Carrier\CourierRedactor
EasyCo\Shipping\Carrier\CourierRedactor::redact
EasyCo\Shipping\Carrier\CourierRedactor::KEYS
EasyCo\Shipping\Carrier\CourierRedactor::MASK
EasyCo\Shipping\Exceptions\CourierHttpException
EasyCo\Shipping\Exceptions\CourierHttpException::storedCode
EasyCo\Shipping\Exceptions\CourierHttpException::HOST_NOT_ALLOWED
EasyCo\Shipping\Exceptions\CourierHttpException::SCHEME_NOT_ALLOWED
EasyCo\Shipping\Exceptions\CourierHttpException::REDIRECT
EasyCo\Shipping\Exceptions\CourierHttpException::TOO_LARGE
EasyCo\Shipping\Exceptions\CourierHttpException::TIMEOUT
EasyCo\Shipping\Exceptions\CourierHttpException::CONNECTION
EasyCo\Shipping\Exceptions\CourierHttpException::UNAVAILABLE
EasyCo\Shipping\Exceptions\CourierHttpException::INVALID_REQUEST
EasyCo\Shipping\Exceptions\CourierHttpException::NOT_CONFIGURED
EasyCo\Shipping\Exceptions\CourierHttpException::AUTH_FAILED
EasyCo\Shipping\Exceptions\CourierHttpException::INVALID_RESPONSE
EasyCo\Shipping\Exceptions\CourierHttpException::COURIER_ERROR
EasyCo\Shipping\Exceptions\InvalidCarrierDataException
EasyCo\Shipping\Exceptions\InvalidCarrierDataException::field
# courier connection facts: hosts, paths and the way a call is signed, as the core's own descriptors state them
EasyCo\CourierEcont\EcontDescriptor::HOSTS
EasyCo\CourierEcont\EcontDescriptor::path
EasyCo\CourierEcont\EcontDescriptor::authHeaders
EasyCo\CourierSpeedy\SpeedyDescriptor::HOST
EasyCo\CourierSpeedy\SpeedyDescriptor::COUNTRY_ID
EasyCo\CourierSpeedy\SpeedyDescriptor::authBody
# the shipment spec a prepared shipment returns
EasyCo\Shipments\ShipmentSpec
EasyCo\Shipments\ShipmentParcelSpec
EasyCo\Shipments\Enums\DestinationKind
EasyCo\Shipments\Enums\DestinationKind::ADDRESS
EasyCo\Shipments\Enums\DestinationKind::OFFICE
EasyCo\Shipments\Enums\DestinationKind::LOCKER
EasyCo\Shipments\Enums\ShipmentPayer
EasyCo\Shipments\Enums\ShipmentPayer::SENDER
EasyCo\Shipments\Enums\ShipmentPayer::RECIPIENT
EasyCo\Shipments\Enums\ShipmentPayer::THIRD_PARTY
# the order, read by an assembler: exactly these getters
EasyCo\Order\Order
EasyCo\Order\Order::id
EasyCo\Order\Order::editRevision
EasyCo\Order\Order::currency
EasyCo\Order\Order::recipientFullName
EasyCo\Order\Order::recipientEmail
EasyCo\Order\Order::email
EasyCo\Order\Order::phone
EasyCo\Order\Order::country
EasyCo\Order\Order::settlement
EasyCo\Order\Order::city
EasyCo\Order\Order::postalCode
EasyCo\Order\Order::addressLine1
EasyCo\Order\Order::addressLine2
EasyCo\Order\Order::deliveryType
EasyCo\Order\Order::carrierCode
EasyCo\Order\Order::pickupPointReference
EasyCo\Order\Order::subtotal
EasyCo\Order\Order::parcelWeightGrams
EasyCo\Order\Enums\OrderDeliveryType
EasyCo\Order\Enums\OrderDeliveryType::STREET_ADDRESS
EasyCo\Order\Enums\OrderDeliveryType::PICKUP_POINT
# the rules of the core an assembler must not repeat
App\Services\PhoneNumbers
App\Services\PhoneNumbers::parse
App\Services\PhoneNumbers::e164
App\Services\PhoneParse
App\Shipments\CollectOnDelivery
App\Shipments\CollectOnDelivery::minor
App\Shipments\ShipmentRefusedException
App\Shipments\ShipmentResult::REFUSAL_NOT_CONFIGURED
App\Shipments\ShipmentResult::REFUSAL_PHONE_INVALID
App\Shipments\ShipmentResult::REFUSAL_COD_STATE_UNCLEAR
App\Shipments\ShipmentResult::REFUSAL_ORDER_INCOMPLETE
App\Shipments\ShipmentResult::REFUSAL_BAD_INPUT
# a module's own settings, the admin journal, the pickup-point lists, the permission of module pages
App\Settings\Contracts\SiteSettingsRepository
App\Settings\Contracts\SiteSettingsRepository::get
App\Settings\Contracts\SiteSettingsRepository::getMany
App\Settings\Contracts\SiteSettingsRepository::set
App\Settings\Contracts\SiteSettingsRepository::forget
App\Services\ActivityLogger
App\Services\ActivityLogger::logFieldChanged
App\Couriers\PickupPointLists
App\Couriers\PickupPointLists::settlements
App\Couriers\PickupPointLists::points
App\Couriers\PickupPointLists::one
App\Modules\ModuleAccess
App\Modules\ModuleAccess::canManage
# --- 1.4 (MOD-7b): an assembler that also builds address waybills ---
EasyCo\Modules\ModulePoints::ADDRESS_ORDERS

# --- Hooks ---
EasyCo\Extensibility\HookRegistry
EasyCo\Extensibility\HookRegistry::addAction
EasyCo\Extensibility\HookRegistry::addFilter
EasyCo\Extensibility\HookRegistry::doAction
EasyCo\Extensibility\HookRegistry::applyFilters
EasyCo\Extensibility\HookRegistry::hasListeners
App\Hooks\AfterCommit
App\Hooks\AfterCommit::fire
App\Hooks\HookEventContext
App\Hooks\HookEventContext::fromEvent
App\Hooks\HookEventContext::fromShipmentEvent
```

## 4. Notes

- **What a listed class promises** is its public signature and what its docblock says it does. A listed *value object* promises its public constructor and properties; a listed *enum* its cases.
- **Hook names** are not in this list: they are in the Hook Reference table of `extensibility-design-and-hooks.md`, which has its own change rule (a hook is added in the same change as its table row; removing or renaming one is a major step of `module_api` as well).
- **Extension points (1.2, MOD-4)** are in §5. They were added as a **minor** step: nothing that a `^1.0` or `^1.1` module relies on changed.
- **Licence (1.1).** `ModuleGate::allows($module, $feature)` / `decide()` now also checks the module's licence key, offline (`paid-modules-design.md` §3). For an installed, compatible, enabled module a feature listed in the manifest is allowed **only when the licence is `LICENSED`**; each other licence state has its own `GateReason::LICENCE_*` case. A module never reads, parses or stores a key and never compares a date: it asks the gate and nothing else. `LicenceState` is listed because the core's «Модули» page and a module's own admin text name its cases; the classes that do the checking (`LicenceVerifier`, `LicenceChecker`, `LicenceKey`) are private to the core.
- **What a module asks the gate for, and what it never does.** Ask the gate ONLY before a feature that needs a licence: **create a waybill, get a live price, record a new cost**. **Never** ask it before: **printing** a waybill that already exists, **cancelling** one, showing the **status or tracking** of existing shipments, or **reading the module's own data**. Those keep working in every licence state, for ever; a shop with a missing, invalid, wrong-host or expired key must still be able to print and cancel what it already created. A module that gates one of these is wrong, not strict.
- A module's **own tests** run against the core's module API test kit: `tests/Support/FakeModules.php` and `tests/Fixtures/Modules/FakeModule/` show a complete minimal module and every state the core can put it in.

## 5. Extension points of 1.2 (MOD-4)

Six points, all generic: none names a module, and with no module installed every one of them does what the core did before. A module reaches them from its provider (booted only while the module is installed, compatible and enabled), and ALWAYS through the manifest's `provider()`: a point declared by a module that is off, incompatible or invalid is never declared at all, so the core default runs.

**The rule for every point.** A module that throws inside a point never breaks the page or the checkout: the failure is logged and the core default is used. The one exception is a refusal the point is meant to make (`ShipmentRefusedException` from an assembler), which is the answer, exactly as the core's own refusals are.

**Which point asks the gate.** Only a point that **creates** something asks it, and the gate answers with the feature code the module declared: `ModulePoints::provide($module, $point, $subject, $feature)`. A point declared with a feature is usable only while `ModuleGate::allows($module, $feature)` is true; unlicensed (missing, invalid, wrong host, expired for this version) = not usable = the core default, no exception. A point declared with **no** feature is never gated. **Printing, cancelling and the status of something already created never go through a point that asks the gate.**

| ID | Point | Signature | Called when | Core default (no module / module off / unlicensed) | Gate feature |
|---|---|---|---|---|---|
| X1 | `CarrierRegistry::addCapability` | `addCapability(string $code, CarrierCapability $capability): void` | The module's provider boots, after the packages' own providers have registered the courier. Throws `CarrierRegistrationException` for an unknown code (the module's boot is then skipped and logged, the shop boots); a capability the courier already has changes nothing. | The courier keeps the capabilities it registered with (Econt, Speedy: `PICKUP`). | none: it is a declaration. What the capability SERVES (the container binding) is the module's, and print/cancel stay open (a bound gateway stays bound while the module is on). |
| X2 | Assembler per courier | interface `ShipmentDraftAssembler::assemble(Order $order, string $carrierCode, string $sizeCode, ?string $originRef, array $sender, string $prefix, array $input = []): PreparedShipment`. Bound under `CarrierRegistration::assemblerKey($code)` (a container key), declared with `ModulePoints::provide($module, ModulePoints::ASSEMBLER, $code, $feature)`. | `ShipmentService::create()`, once per click, before an attempt row exists. | `ShipmentRequestAssembler` (BOX NOW lockers), exactly as before. A module's draft that throws, is not a `PreparedShipment`, or cannot build its own request (`toRequest(1)`, `toSpec(1)`) is logged and the core's assembler is used. | **create** a waybill (the manifest's feature, e.g. `waybills.create`) |
| X3 | Panel per courier | a container key `CarrierRegistration::panelKey($code)` bound to a **Blade view name** (a string), declared with `ModulePoints::provide($module, ModulePoints::PANEL, $code, $feature)`. The view gets `$block` (the order block's data) and `$courier`; its inputs bind to the page's `voucherInput.*` (`wire:model="voucherInput.weight"`). Those values reach the assembler as `$input`; `$sizeCode` is `''`. | The order page draws the create form of a courier whose one-click mode applies. | The size buttons of the courier's `sizesKey` (BOX NOW). A name that is not a view, or a view that throws when drawn, falls back to the size buttons (logged). | **create** a waybill |
| X4 | Module registry and admin pages | (MOD-1) `ModuleManifest::filamentPages()`, `::migrationsPath()`, `::langPath()` | at boot | none | — |
| X5 | Fallback price + the method form's slot | the column `shipping_methods.fallback_minor` (nullable, minor units, CARRIER methods only; `ShippingMethod::setFallbackMinor()` / `fallbackMinor()`); the filter `shipping.method.form_fields` and the action `shipping.method.form_saved` (both in the Hook Reference). | The quote pipeline asks a CARRIER method's carrier: when the answer is not usable (error, over budget, invalid, no provider, no quote) AND the method has a fallback, the fallback is the price. The method form is editable for a CARRIER method only while some carrier provides `RATE`. | No fallback set = the method is unavailable with the carrier's reason, as before. No `RATE` provider = a carrier method is not editable (it can still be switched, copied, moved, deleted). The slot is empty. | **live price** is the module's own: its `ShippingRateProvider::quote()` asks the gate (`rates.live`) and answers «unavailable» when it says no, so the fallback applies and the checkout never stops. The core never asks it. |
| X6 | Hint lines | `App\Modules\ModuleHintLines` (core, private). Two places: the courier settings page's «Товарителници» choice (a helper line under it) and the order's «Номер на товарителница» field (the same line with a link to «Модули»). | The pages are drawn, for Econt and Speedy only. | The line is shown ONLY when no module provides one-click waybills for that courier (no gateway bound for it, no assembler declared) AND «Скрий подсказките за модули» is off. Never on the storefront; no banner, no notification. | none |

**A module's provider, in short** (what a 1.2 module does for a courier that already exists):

```php
$registry->addCapability('econt', CarrierCapability::LABEL);                               // X1
$app->bind(CarrierRegistration::vouchersKey('econt'), EcontGateway::class);                // the gateway
$app->bind(CarrierCapability::LABEL->containerKey('econt'), EcontGateway::class);
$app->bind(CarrierRegistration::assemblerKey('econt'), EcontAssembler::class);            // X2
$app->bind(CarrierRegistration::panelKey('econt'), fn () => 'courier-pro::panel');        // X3
$points->provide('courier-pro', ModulePoints::ASSEMBLER, 'econt', 'waybills.create');
$points->provide('courier-pro', ModulePoints::PANEL, 'econt', 'waybills.create');
Hook::filter('shipping.method.form_fields', fn (array $f): array => [...$f, /* components */]); // X5
```

**X3: `voucherInput` is untrusted browser input.** The values a panel's form holds (`voucherInput.*` on the order page) come straight from the browser. The core passes them **untouched** to the courier's assembler as `$input`: it does not check types, ranges, lengths or keys. The module's assembler **MUST validate every value** (type, range, length, allowed set; unknown keys ignored) before it uses any of them, and refuse with `ShipmentRefusedException` or `InvalidCarrierDataException` when one is wrong. The panel's own form checks are comfort, not protection.

**X3: when the panel is drawn.** The order page draws a module's panel in `ViewOrder::render()`, **before** the page's own view starts to render (`VoucherBlock::forOrderWithPanel()`). A panel view that throws is logged and the size buttons are drawn; it cannot disturb the rest of the page.

**Compatibility.** A module that asks for `^1.0` or `^1.1` still loads on 1.2 (nothing it uses changed); a module that uses a point of this section asks for `^1.2`.

## 6. Additions of 1.3 (MOD-7a)

All of them are **minor** additions (nothing that a `^1.0`, `^1.1` or `^1.2` module relies on changed). They are what a courier module needed to build a gateway and an assembler through the list alone (the module reported the classes it had to reach by other means).

- **The list.** The block «1.3» in §3. For `EasyCo\Order\Order` a module may use **exactly the getters listed**; the others stay private. `PickupPointLists` and `ActivityLogger` list only the methods named. «Courier connection facts» (`EcontDescriptor::HOSTS/path/authHeaders`, `SpeedyDescriptor::HOST/COUNTRY_ID/authBody`) are the hosts, paths and signing of the core's own descriptors: a module takes them from there, never writes a host itself.
- **The COD rule.** `CollectOnDelivery::minor($orderId)` (the amount to collect in minor units, or `null` for a prepaid order; throws `ShipmentRefusedException` `cod_state_unclear`). `ShipmentRequestAssembler` itself stays private.
- **A permission check for module pages.** `ModuleAccess::canManage()` is the «Модули» permission; a module's page uses it in its `canAccess()` and names no core page class.
- **A neutral refusal `bad_input`.** `ShipmentResult::REFUSAL_BAD_INPUT` («Невалидна стойност във формата за товарителница.»): a value of the module's panel (`voucherInput.*`) is not valid. It names no courier and no field.
- **Texts per courier.** The order block's sentences that named BOX NOW (`shipments.reason.*`, `notify.*`, `auto_cancel.*` and the block's own lines) now say `:courier` and show the name of the order's courier. What is BOX NOW's alone (the SMS line, the locker-order refusal) is shown for `boxnow` only.
- **What a panel gets.** `$block` now also has `orderId` (string) and `destination`: `['kind' => 'pickup_point'|'address', 'name', 'code', 'address']`, read-only, built while the create form is shown, otherwise `null`. It holds **no** phone and no e-mail; it is not a promise about the rest of `$block`, which stays private.
- **A label as a link.** A gateway may return `LabelDocument::link($url)` instead of bytes (a courier whose label lives on its own page). The core checks the link in `ShipmentService::label()`: its host must be one of the courier's **allowed hosts** for the stored environment (no user name, no other port); an `http` link is upgraded to `https` **only** for such a host; anything else is refused as `label_unavailable`. The order page's «Етикет» button then sends the browser to the link in the new tab. The link is never logged and never stored. A gateway that returns bytes works exactly as before (BOX NOW is unchanged).

**Compatibility.** A module that asks for `^1.0`–`^1.2` still loads on 1.3; a module that uses an addition of this section asks for `^1.3`.

## 7. Additions of 1.4 (MOD-7b)

A **minor** addition: nothing that a `^1.0`–`^1.3` module relies on changed, and a module that does not use it behaves exactly as before.

- **`ModulePoints::ADDRESS_ORDERS` (`'address_orders'`).** A module whose assembler (X2) can build a waybill for a **street-address** order, not only for an office or a locker, declares it next to X2, with the same feature:

  ```php
  $points->provide('courier-pro', ModulePoints::ASSEMBLER, 'econt', 'waybills.create');
  $points->provide('courier-pro', ModulePoints::ADDRESS_ORDERS, 'econt', 'waybills.create'); // 1.4
  ```

  The order page then offers the courier's one-click panel (X3, or the size buttons) for an address order **that has no live voucher yet**, while both points are usable (module active, feature licensed). Without the declaration, or while the module is off, incompatible or unlicensed, an address order shows the block only once a voucher is live on it (to print or cancel it), exactly as before. Printing and cancelling never depend on it. BOX NOW and any courier without such a module are unchanged.
- **A failing module assembler is journalled.** When a module's assembler throws something other than a refusal (X2 above), the core still falls back to its own assembler and now also writes **one** admin-journal entry (entity `order`, field `module_assembler_failed`): the module's code, the carrier code and the exception **class**. Never the message, a payload or a credential. (The journal obeys the shop's «activity log» switch.)

**Compatibility.** A module that asks for `^1.0`–`^1.3` still loads on 1.4; a module that declares `ADDRESS_ORDERS` asks for `^1.4`.
