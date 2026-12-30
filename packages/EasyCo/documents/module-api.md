# Module API

*(MOD-1, extended in MOD-2 (1.1), MOD-4 (1.2), MOD-7a (1.3), MOD-7b (1.4), SEC-5d (1.5, the boundary: §8), VAL-2a (1.6, the panel styling kit: §9) VAL-2b (1.7, the parcel weight in the panel: §10) VAL-2d (1.8, a refusal names the field, defaults for the panel fields: §12) and VAL-2e (1.9, listed members, one module per point: §13) and COUR-4c (1.10, the three courier codes: §14) and COUR-4e (1.11, the rows behind the amount to collect: §15) and PAY-2 (1.12, an online payment not received; nothing is prepaid until paid: §16); the design is `paid-modules-design.md` §1.3, §4.4. This file is generic: it names no module.)*

A **module** is a composer package of type `easyco-module` that plugs into the core through a manifest (`EasyCo\Modules\ModuleManifest`). This file lists **every class a module may rely on**. Anything not listed here is **private to the core**, whatever its visibility: it may change or disappear in any release, and a module that uses it has no claim.

## 1. The version

The core states its module API version in `config/easyco.php`:

| Key | Meaning |
|---|---|
| `version` | the core's own release (`1.0.0`) |
| `module_api` | the version of **this file** (`1.12`) |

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
5. A module reaches the core through: the classes below, the container keys of the carrier registry (`CarrierRegistration::*Key()`), hooks (`HookRegistry`), site settings through `ModuleSettings` (**only** the module's own keys, `modules.<code>.*`; the core's settings are read through `SiteSettingsReader`, read only), and its own tables (prefix chosen by the module). A module never writes a core setting.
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
EasyCo\Shipping\Carrier\CarrierRegistration::panelDefaultsKey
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
App\Couriers\CourierDirectory::BOXNOW
App\Couriers\CourierDirectory::ECONT
App\Couriers\CourierDirectory::SPEEDY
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
# PhoneParse is, since VAL-3, an alias of EasyCo\Values\PhoneNumber: the four public properties (e164, region, type, isFixedLine) are unchanged
App\Services\PhoneParse
App\Shipments\CollectOnDelivery
App\Shipments\CollectOnDelivery::minor
# --- 1.11 (COUR-4e): the rows behind that amount (§15) ---
App\Shipments\CollectOnDeliveryRows
App\Shipments\CollectOnDeliveryRows::forOrder
App\Shipments\CollectOnDeliveryRow
App\Shipments\CollectOnDeliveryRowKind
App\Shipments\CollectOnDeliveryRowKind::GOODS
App\Shipments\CollectOnDeliveryRowKind::DELIVERY
App\Shipments\ShipmentResult::REFUSAL_COD_ROWS_MISMATCH

# --- 1.12 (PAY-2): an online payment that has not been received (§16) ---
App\Shipments\ShipmentResult::REFUSAL_ONLINE_PAYMENT_UNPAID
App\Shipments\ShipmentRefusedException
App\Shipments\ShipmentRefusedException::forField
App\Shipments\ShipmentResult::REFUSAL_NOT_CONFIGURED
App\Shipments\ShipmentResult::REFUSAL_PHONE_INVALID
App\Shipments\ShipmentResult::REFUSAL_COD_STATE_UNCLEAR
App\Shipments\ShipmentResult::REFUSAL_ORDER_INCOMPLETE
App\Shipments\ShipmentResult::REFUSAL_BAD_INPUT
# the admin journal, the pickup-point lists, the permission of module pages (the settings: see 1.5 below)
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

# --- 1.5 (SEC-5d): the module boundary. SiteSettingsRepository is NO LONGER in this list (§8) ---
# settings: a module's own keys, written through ModuleSettings; the core's settings, read through the read-only reader
EasyCo\Modules\ModuleSettings::get
EasyCo\Modules\ModuleSettings::set
EasyCo\Modules\ModuleSettings::forget
EasyCo\Modules\ModuleSettingRefused
EasyCo\Modules\ModuleSettingRefused::NOT_OWN_KEY
EasyCo\Modules\ModuleSettingRefused::RESERVED
EasyCo\Modules\ModuleSettingRefused::BAD_KEY
App\Settings\Contracts\SiteSettingsReader
App\Settings\Contracts\SiteSettingsReader::get
App\Settings\Contracts\SiteSettingsReader::getMany
# the permission the module's pages need, when it is not «Модули»
EasyCo\Modules\ModulePagePermission
EasyCo\Modules\ModulePagePermission::pagePermission
# THE rule for a tracking number, and the refusal a gateway's number may meet
EasyCo\Shipping\Carrier\TrackingNumber
EasyCo\Shipping\Carrier\TrackingNumber::isValid
EasyCo\Shipping\Carrier\TrackingNumber::normalise
EasyCo\Shipping\Carrier\TrackingNumber::PATTERN
EasyCo\Shipping\Carrier\TrackingNumber::MIN_LENGTH
EasyCo\Shipping\Carrier\TrackingNumber::MAX_LENGTH
EasyCo\Shipping\Carrier\ShipmentError::TRACKING_NUMBER_INVALID
# the refusals of a draft the core checked against its own reading of the order
App\Shipments\ShipmentResult::REFUSAL_DRAFT_ORDER_MISMATCH
App\Shipments\ShipmentResult::REFUSAL_DRAFT_CARRIER_MISMATCH
App\Shipments\ShipmentResult::REFUSAL_DRAFT_COD_MISMATCH
App\Shipments\ShipmentResult::REFUSAL_DRAFT_PHONE_MISMATCH

# --- 1.9 (VAL-2e): what a courier module's source already used, now stated (§13) ---
EasyCo\CourierEcont\EcontDescriptor::CODE
EasyCo\Shipping\Carrier\CourierCredentials::environment
EasyCo\Shipping\Carrier\HttpCall::read
EasyCo\Shipping\Carrier\HttpCall::write
EasyCo\Shipping\Exceptions\CourierHttpException::closedCode
EasyCo\Shipping\Exceptions\CourierHttpException::httpStatus
EasyCo\Shipping\Carrier\ShipmentRequest::isPickupPoint
EasyCo\Pricing\Currency::code
EasyCo\Pricing\Money::minorValue
EasyCo\Modules\GateDecision::allowed
EasyCo\Modules\GateDecision::reason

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

- **What a listed class promises** is its public signature and what its docblock says it does. A listed *value object* promises its public constructor and properties; a listed *enum* its cases. A bare class line promises exactly that and no method or class constant of it (§13.1).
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
| X3 | Panel per courier | a container key `CarrierRegistration::panelKey($code)` bound to a **Blade view name** (a string), declared with `ModulePoints::provide($module, ModulePoints::PANEL, $code, $feature)`. The view gets `$block` (the allow-listed part of the order block, §8) and `$courier`; its inputs bind to the page's `voucherInput.*` (`wire:model="voucherInput.weight"`). Those values reach the assembler as `$input`; `$sizeCode` is `''`. | The order page draws the create form of a courier whose one-click mode applies. | The size buttons of the courier's `sizesKey` (BOX NOW). A name that is not a view, or a view that throws when drawn, falls back to the size buttons (logged). | **create** a waybill |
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
- **The COD rule.** `CollectOnDelivery::minor($orderId)` (the amount to collect in minor units, or `null` for a prepaid order; throws `ShipmentRefusedException` `cod_state_unclear`; since 1.12 an order that is not paid yet and pays nothing on delivery is refused, never `null`: §16). `ShipmentRequestAssembler` itself stays private.
- **A permission check for module pages.** `ModuleAccess::canManage()` is the «Модули» permission; a module's page uses it in its `canAccess()` and names no core page class.
- **A neutral refusal `bad_input`.** `ShipmentResult::REFUSAL_BAD_INPUT` («Невалидна стойност във формата за товарителница.»): a value of the module's panel (`voucherInput.*`) is not valid. It names no courier and no field.
- **Texts per courier.** The order block's sentences that named BOX NOW (`shipments.reason.*`, `notify.*`, `auto_cancel.*` and the block's own lines) now say `:courier` and show the name of the order's courier. What is BOX NOW's alone (the SMS line, the locker-order refusal) is shown for `boxnow` only.
- **What a panel gets.** `$block` now also has `orderId` (string) and `destination`: `['kind' => 'pickup_point'|'address', 'name', 'code', 'address']`, read-only, built while the create form is shown, otherwise `null`. It holds **no** phone and no e-mail. *(1.5 narrowed this: the panel gets only the keys of §8, and for a street-address order `destination` is `['kind' => 'address', 'name' => null, 'code' => null, 'address' => null]`.)*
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

## 8. Additions and changes of 1.5 (SEC-5d: the module boundary)

A module is PHP running in the shop's own process, so the boundary is kept by the API: what a module is **given**, what the core **checks again** on what it hands back, and tests that pin both. 1.5 closes the places where a module could reach more than it was meant to. Most of it is a **minor** addition; three points narrow what a module could do before (marked **narrowed**): a module that stayed inside this document is not affected, one that did not must change as written below.

> **Version note (for the owner).** Rule 3 of §2 says that removing a line from the list is a major step. 1.5 removes the `SiteSettingsRepository` lines (the settings change below) and is still numbered `1.5`, not `2.0`, because a `2.0` would make every installed `^1.x` module incompatible at deploy time before its author could change anything. A module that never used `SiteSettingsRepository` is untouched; one that did must move to `ModuleSettings` / `SiteSettingsReader` (below), and its authors are told with this release. If the strict reading of rule 3 is wanted, raise `config('easyco.module_api')` to `2.0.0` and this file's header in the same change.

### 8.1 Module pages: who may open them

The core wraps **every** page a manifest lists in `filamentPages()` with its own check, on mount and on every later request of the page. The page's own `canAccess()` is still asked (Filament does it) but it can only **narrow**: a page that says «yes» to everyone does not open itself to staff the core's check refuses.

- **Default:** the staff member holds the permission «Модули» (`MODULES_MANAGE`).
- **Another permission:** a manifest that also implements `EasyCo\Modules\ModulePagePermission` names the one permission its pages need, by its value (`pagePermission(): string`, e.g. `'order_manage'`); that permission then decides **instead of** `MODULES_MANAGE`.
- **An unknown permission** (not a value of the core's `Permission` vocabulary) makes the module **invalid** at load (`manifest_broken`, with the permission named in the reason on the «Модули» page); its pages are not added to the panel.
- Only pages of **active** modules are in the panel and under this check. A page registered by any other means than `filamentPages()` is outside the API and not covered.
- The navigation link of a page is still drawn for every panel user; opening it is refused (403). A module that wants the link hidden says so in `canAccess()` (narrowing is allowed).

**What a module author must do:** nothing for the default. A module whose pages should be open to staff without «Модули» adds `implements ModulePagePermission` to its manifest and names the permission. Do not rely on `canAccess()` to open a page.

### 8.2 The waybill path: what the core takes from the order, not from the module

`ShipmentService::create()` runs `App\Shipments\ShipmentDraftVerifier` on **every** draft, module or core, **before** any lock, row or courier call. The draft is the module's work; these facts are the core's reading of the order and must agree:

| What | The core compares the draft with | Refusal (`ShipmentResult`) |
|---|---|---|
| the order | the order that was clicked (draft, request and spec) | `draft_order_mismatch` |
| the courier | the courier clicked, canonical code (`CourierDirectory::canonicalCode`), lower-case | `draft_carrier_mismatch` |
| the cash on delivery | `CollectOnDelivery::minor($orderId)`, and the order's currency; the request and the spec must agree | `draft_cod_mismatch` |
| the recipient's phone | the order's phone, parsed by `PhoneNumbers::parse` with the order's country: the request's phone must be the **same number** (national or international form both pass) and a valid mobile; the core's rule, not a second one | `draft_phone_mismatch` (the order's own phone is not a mobile: `phone_invalid`) |

A mismatch is a named refusal: nothing is locked, written or sent. The request that is sent is the one the verifier returns. `$voucherInput` stays the module's input (still untrusted, X3); the verifier only ensures that the facts above do not come from it. `ViewOrder::createVoucher()` also checks that the form is shown for the order by the same rule as the page (`VoucherBlock::appliesTo()` and `showForm`): an order the page does not offer a voucher for (e.g. a street-address order of a module that does not declare `ADDRESS_ORDERS`) is refused before the module is asked.

**What a module author must do:** build the draft from the order as the assembler does today (`orderId`, the courier code, `CollectOnDelivery::minor`, the order's phone). A draft that follows the document passes unchanged.

### 8.3 THE rule for a tracking number

`EasyCo\Shipping\Carrier\TrackingNumber` is the one rule, for a number typed by staff, answered by a courier's gateway or passed by a module: **4 to 64 characters, letters, digits and hyphens** (`TrackingNumber::PATTERN`). 64 is the width of the narrowest column that stores a number (`shipments.tracking_number`, `shipment_parcels.tracking_number`); `orders.tracking_number` is wider (255) and not the limit.

- `CreatedShipment` and `ShipmentLabel` refuse a number outside it (`InvalidCarrierDataException`).
- A number a courier answers with that fails the rule makes the attempt **failed** with `ShipmentError::TRACKING_NUMBER_INVALID` (`tracking_number_invalid`): no exception reaches staff, the shipment is never left «requesting». The courier may already have created a parcel: staff check with the courier before they try again.
- `OrderTrackingRecorder::record()` applies it to every source, and **checks the right of the one who acts** (§8.4).

**What a module author must do:** a gateway returns tracking numbers inside the rule. A courier whose numbers are outside it (an underscore, a space, longer than 64) cannot be used as a tracking number and the attempt is recorded as failed; tell the core's maintainers rather than strip characters in the module.

### 8.4 `OrderTrackingRecorder::record()` and who acts

`record(string $orderId, ?string $number, string $source, DateTimeImmutable $at, ?string $shipmentId = null, ?int $actingStaffId = null)`. It refuses (`TrackingRecordRefusedException`, reason `not_permitted`) unless the **acting** staff member holds `ORDER_MANAGE`. The actor is `$actingStaffId` when it is given, otherwise the staff member signed in to the panel; **no actor = refusal** (fail-closed). A system source (the gateway answering after a staff action, a queued job) carries the id of the staff member who started it: `ShipmentService` passes the `$staffId` of `create()` / `resolveUnknown()` / `cancel()` on to the recorder. A module that calls `record()` itself passes `$actingStaffId` from the click it is serving.

### 8.5 What a module's panel (X3) gets and what of its HTML is printed (**narrowed**)

The view gets `$block` and `$courier`, and `$block` has **only** these keys (an allow-list, `VoucherBlock::PANEL_KEYS`):

| Key | Content |
|---|---|
| `orderId` | the order's id |
| `courier`, `courierName` | the courier code and its display name |
| `state` | `none`, `requesting`, `requesting_stale`, `created`, `failed`, `unknown`, `cancel_requested`, `cancelled` |
| `attempt` | the number of the latest attempt, or `null` |
| `showForm` | whether the create form is shown now |
| `sizes` | the courier's size choices |
| `collect` | `['kind' => 'cod'|'prepaid'|'unclear', 'minor' => ?int, 'currency' => ?string]` |
| `destination` | for an office or a locker: `['kind' => 'pickup_point', 'name', 'code', 'address']` of the **place**; for a street-address order only `['kind' => 'address', 'name' => null, 'code' => null, 'address' => null]`; `null` while no form is shown |
| `parcelWeightGrams` | *(1.7)* the order's parcel weight in grams, an `int`, or `null` when the order has none; read while the create form is shown, otherwise `null` |

**Not** in it any more: the recipient's name and phone, the sender's profile, the shipment, its history, the reasons and the address of a person. A panel that needs a value of the order reads nothing of the person: it shows the destination and the amount; the core's own part of the block (printed beside the panel) shows the recipient to staff.

The panel's HTML is **sanitised, not escaped**: a panel is a form, so its markup has to survive. `VoucherBlock::renderPanel()` runs it through the **panel profile** of the core's HTML sanitiser (`ModulePanelSanitizer`, a profile of `DescriptionSanitizer`) before the page prints it. Kept: `div span p br strong em b i small ul ol li h3 h4`, tables, `label fieldset legend input select option optgroup textarea a`, the attributes `class` (**from 1.6 only the kit's classes: §9**), `title`, `data-*`, the form attributes (`id for name type value placeholder min max step maxlength minlength rows cols checked selected disabled readonly required`), and **`wire:model` only when it binds `voucherInput.<name>`** (modifiers `.live .blur .lazy .number .boolean .debounce .throttle` are kept). Removed: `script style iframe form button svg img`, every other element, every event handler (`on*`), `style`, every other `wire:` and Alpine attribute (`wire:click`, `x-data`, `@click` …), and any `href` that is not `https:`, `mailto:` or a relative link (the core's rule for links everywhere). An `input` keeps only the types `text number tel email date time checkbox radio`. So a panel built from Filament or Alpine components **loses their behaviour**; a plain form bound to `voucherInput.*` keeps working. A panel whose HTML is nothing after this is no panel (the size buttons are drawn).

### 8.6 Settings: a module writes only its own keys (**narrowed**)

`App\Settings\Contracts\SiteSettingsRepository` is **not** part of the module API any more (it accepted any key, so it could change `couriers.*`, `admin.*` and credentials). A module uses:

- **`EasyCo\Modules\ModuleSettings::get/set/forget(string $code, string $key[, string $value])`** for its own settings. `$key` is the whole key `modules.<code>.<name>`, with the module's **own** code; `<name>` is lower-case words, digits and underscores in dot-separated levels, 100 characters at most. Refused with `ModuleSettingRefused` (`reason` `not_own_key`, `reserved` or `bad_key`): any key of another namespace (`couriers.*`, `admin.*`), another module's key, the core's `modules.hints.*`, a short name, and the reserved first levels `enabled` (the merchant's switch) and `licence` (the licence key). Nothing is written when it refuses.
- **`App\Settings\Contracts\SiteSettingsReader::get/getMany`** to **read** a core setting. It has no `set` and no `forget`, and the object behind it is not a `SiteSettingsRepository`.

**What a module author must change:** replace `SiteSettingsRepository::set/forget` of the module's own keys with `ModuleSettings::set/forget($code, 'modules.<code>.<name>', …)`, and `SiteSettingsRepository::get/getMany` of anything else with `SiteSettingsReader`. A module that wrote a core key has no replacement: the core does not accept it.

**Limits (stated plainly).** A module is PHP in the shop's process. The fence is the API, the contract and the tests of this repository; it is not a sandbox. A package installed from outside that reaches into the container (`app(...)`), the database facade or a class that is not in §3 is outside this document («Anything not listed here is private to the core», at the top of this file) and is not stopped by it: only what the licence, the review of the package and the operating system allow. `ModuleSettings::setEnabled()` stays in the list (the «Модули» page uses it); a module that flips its own switch there is a bug of the module, not a feature.

### 8.7 Compatibility of 1.5

A module that asks for `^1.0`–`^1.4` still loads on 1.5. A module that uses an addition above asks for `^1.5`. Narrowed behaviour (§8.5 data, §8.6 settings, §8.3 tracking numbers outside the rule) applies to every module from the moment the core is 1.5, whatever it asks for.

## 9. Additions of 1.6 (VAL-2a: the panel styling kit)

A **minor** addition. Since 1.5 the sanitiser removes every `<style>` and every `style` attribute, so a module's panel arrived on the order page **unstyled** (inputs without a border, long explanations as full paragraphs). 1.6 gives the panel a small stylesheet of the **core's**: a fixed set of `ec-` classes, scoped under the wrapper the core puts around the panel, with Filament's colour variables (light and dark), a compact 13 px look and one column (the panel sits in the narrow side column of the order page). A module writes plain HTML with these classes; it ships no CSS and needs no JavaScript.

### 9.1 Panel styling

**The classes.** The list lives in one place, `App\Modules\ModulePanelSanitizer::CLASSES`; a test checks it against the stylesheet (`public/css/admin/module-panel.css`) and against this table, both ways.

| Class | Use |
|---|---|
| `ec-panel-grid` | the panel's outer container: one column, small gap between its rows |
| `ec-row` | one field of the form: its label (and tip) on top, the control under it |
| `ec-label` | the text of a field (`label`, `legend`) |
| `ec-field` | a text, number, tel, email, date or time `input`, a `select` or a `textarea`: bordered, compact, full width |
| `ec-field--short` | with `ec-field`: a short control (a number), 7 rem wide |
| `ec-choice-group` | a `fieldset` of radio buttons or checkboxes, one under the other |
| `ec-choice` | one option: a `label` that holds the `input` and its text |
| `ec-choice__desc` | small muted text under the text of ONE option, inside that option's `label` |
| `ec-hint` | one small muted line (a unit, an example); anything longer is a tip |
| `ec-info` | an information box |
| `ec-warning` | a warning the staff member must see (the box stays visible: use it for little) |
| `ec-tip` | the focusable "i" icon of a tooltip (hover, keyboard focus, tap) |
| `ec-tip__text` | the tooltip's text, inside the `ec-tip`; shown only while the icon is hovered or focused |
| `ec-button` | a **link** (`a`) that looks like a button; a `button` element is not allowed in a panel, the create action is the core's |
| `ec-button--primary` | with `ec-button`: the main action's colour |

**What the sanitiser does with it.**

- `class` keeps **only** these tokens; an unknown token (a core class, a Tailwind or Filament class, a misspelling) is dropped and the element stays. If no token is left, the attribute goes. *(Before 1.6 any class of safe characters survived; none of the core's rules was written for a module, so a class of the core, such as the order block's `vb-*`, was never part of the API.)*
- Three attributes exist for the tooltip, each kept **only** in the form shown here: `tabindex="0"` on an `ec-tip`; `role="tooltip"` and an `id` on an `ec-tip__text`; `aria-describedby` on an `ec-tip` or on a control. An `id` of a tip and every id in `aria-describedby` is `ec-` followed by up to 60 letters, digits, `_` or `-` (the prefix keeps it off the page's own ids); at most four ids. A control's own `id` stays as in §8.5.
- Nothing else changes: no `style`, no `on*`, no Alpine, no `wire:` except `wire:model` on `voucherInput.*`.

**Examples** (one per pattern). Put a tip **next to** its label, not inside it: a tap on a label moves the focus to the field and would close the tooltip.

A field with a tip:

```html
<div class="ec-panel-grid">
  <div class="ec-row">
    <div>
      <label class="ec-label" for="ec-weight">Weight (kg)</label>
      <span class="ec-tip" tabindex="0" aria-describedby="ec-weight-tip"><span class="ec-tip__text" role="tooltip" id="ec-weight-tip">The weight of the whole parcel; the courier prices it.</span></span>
    </div>
    <input class="ec-field ec-field--short" type="number" id="ec-weight" min="0" step="0.1" wire:model.blur="voucherInput.weight" aria-describedby="ec-weight-tip">
    <span class="ec-hint">kg</span>
  </div>
</div>
```

A radio group with a description under an option:

```html
<fieldset class="ec-choice-group">
  <legend class="ec-label">Service</legend>
  <label class="ec-choice">
    <input type="radio" name="service" value="standard" wire:model.live="voucherInput.service">
    <span>Standard</span>
    <span class="ec-choice__desc">Next working day, to the chosen office.</span>
  </label>
  <label class="ec-choice">
    <input type="radio" name="service" value="express" wire:model.live="voucherInput.service">
    <span>Express</span>
    <span class="ec-choice__desc">Same day in the city; the price is higher.</span>
  </label>
</fieldset>
```

An information box, a warning, and a link that looks like a button:

```html
<p class="ec-info">The waybill is created for the office chosen in the order.</p>
<p class="ec-warning"><strong>No sender profile.</strong> <span>Fill in the sender's data in the courier settings first.</span></p>
<a class="ec-button ec-button--primary" href="/admin/couriers">Courier settings</a>
```

**Rules of thumb.** An explanation is a tip, not a paragraph under the field; only a warning that must always be seen stays visible (`ec-warning`). Keep the panel to one column: it is drawn in a column about a quarter of the screen wide.

### 9.2 Compatibility of 1.6

A module that asks for `^1.0`–`^1.5` still loads on 1.6. A module that uses the kit asks for `^1.6`: on an older core the classes do nothing (the panel is plain, as in 1.5). The class narrowing in §9.1 applies to every module from the moment the core is 1.6.

## 10. Additions of 1.7 (VAL-2b: the parcel weight in the panel)

A **minor** addition. A module's panel (X3) could not show the order's weight, so a courier's panel could not offer it or ask for it when it is missing. `$block` now has one more key, in the allow-list of §8.5:

| Key | Type | Meaning |
|---|---|---|
| `parcelWeightGrams` | `?int` | the order's parcel weight in **grams** (`Order::parcelWeightGrams()`, the value the core's own assembler reads), or `null` |

- `null` means **the order has no weight**. The core does not fill it with a default: its own assembler uses 1000 g for an unknown weight, and that default is the core assembler's alone. A module decides for itself what to do: show an empty field and ask for the weight, or refuse. The weight a person types is a value of the module's own panel (`voucherInput.*`), checked by the module and, as before, by the core on what the module returns.
- It is not personal data. Like `destination`, it is filled only while the create form is shown (`showForm`); otherwise it is `null`.

### 10.1 Compatibility of 1.7

A module that asks for `^1.0`–`^1.6` still loads on 1.7 and does not see a difference: a view that does not read the key is unaffected. A module whose panel reads `parcelWeightGrams` asks for `^1.7`; on an older core the key is absent, so read it as `$block['parcelWeightGrams'] ?? null`.

## 11. What the core checks of what a module or a courier hands back (VAL-2c: no change of the API)

Nothing in the list changed, so `module_api` stayed **1.7** in VAL-2c: these are rules the core now enforces on values that already had a documented shape. In each case the bad value is refused **for that one item**, logged (class, code and reason only: never an amount, a text or personal data), and the rest goes on. A module is never the cause of a failed page.

| Point | What the core checks | What the customer or staff see |
|---|---|---|
| A rate provider's quote (`ShippingRateProvider::quote()`) | the currency, and an amount from `0` up to `MoneyInput::maxMinor(currency)` (nine integer digits and the currency's decimals: 999 999 999.99 for the euro). A quote above it is left out of the answer; if none is left the method has «no quote» (its fallback price, if the merchant set one) | the method is not offered in that quote; the others are |
| The `shipping.quotes` filter | as before, and an amount above the same bound: that method is not offered in this quote | the method is missing from the list |
| A pickup catalogue's points (`PickupPointCatalogue::allPoints()`) | for each point: no control or bidirectional character in any text, and every text within its column (`PickupPointRepository::MAX_*`: reference 64, external id 64, courier type 16, name 255, settlement 120, address 255). A **postcode** that is not a Bulgarian one (four digits) or is wider than its column (12) is the exception: it is dropped and the point is kept with no postcode | a point that fails a check is skipped and counted in the run (`partial`); a bad postcode only removes the postcode (counted in the log); the rest of the list is stored |
| A courier's checkout map (`CheckoutMap::origin()` / `url()`) | `origin()` is `https://host[:port]` and does not throw; `url()` is https on that origin with no user and no whitespace | no map for that courier: the list is shown |
| A courier's tracking page (`TrackingLink::trackingUrl()`) | https, no user, port 443, and a host the courier declares: a host of its descriptor's `hosts()`, the parent domain of one, or `www.` on that parent. A page on any other host is not printed | the number is shown as plain text |
| A gateway's create answer (`CreatedShipment::$carrierCode`) | equals the courier that was asked | the attempt is recorded as failed (`carrier_code_mismatch`), nothing is created or live, and staff may try again; check the courier's own page for a voucher first |

The three courier codes are written once in the core (`CourierDirectory::BOXNOW`, `ECONT`, `SPEEDY`); a module uses its own code from its own descriptor.

## 12. Additions of 1.8 (VAL-2d: a refusal names the field; defaults for the panel fields)

Two **minor** additions for a courier module's panel (X3). Nothing that a `^1.0`–`^1.7` module relies on changed.

### 12.1 A refusal can name the field

Until 1.7 a module's assembler could refuse a panel value only with a closed code (`bad_input`: «Невалидна стойност във формата за товарителница.»), so staff did not know **which** field to look at. Now a refusal may carry ONE field of the module's own panel and the label the panel calls it by:

```php
throw ShipmentRefusedException::forField(ShipmentResult::REFUSAL_BAD_INPUT, 'weight', 'Weight (grams)');
// the same as: new ShipmentRefusedException(ShipmentResult::REFUSAL_BAD_INPUT, 'weight', 'Weight (grams)')
```

Staff see the core's wording around the module's label: «Проверете полето „Weight (grams)“.» / «Check the field “Weight (grams)”.» (the notice says only this; use it with `bad_input`). The module writes **no other text**: no sentence, no markup.

What the core checks (`App\Shipments\RefusedField`); a refusal whose field does not pass is shown **as its code says** (as in 1.7), and only a closed reason is logged (`key_invalid`, `label_invalid`, `key_not_bound`; never the key or the label):

| Part | Rule |
|---|---|
| `$field` | a `voucherInput` key: `[a-z][a-z0-9_]{0,31}`, and **a key the panel really binds** (`wire:model="voucherInput.<key>"` in the panel the core drew) |
| `$label` | plain text (`PlainText`: no control or bidirectional character), not blank, at most **60** characters |

The label is shown as text (escaped): `<b>` stays the characters `<b>`. After a refusal that names a valid field, the core puts `aria-invalid="true"` on the panel's inputs bound to that key and draws them with a red border (`.ec-panel [aria-invalid="true"]` in the kit's stylesheet). A module cannot set the attribute itself (the sanitiser still drops every `aria-*` it does not allow); the mark lasts for that render, until the next action.

### 12.2 Default values for the panel fields

A module may declare the values its panel's fields start with, in a container key beside the panel's own:

```php
$app->bind(CarrierRegistration::panelKey('econt'), fn () => 'courier-pro::panel');                 // X3, as before
$app->bind(CarrierRegistration::panelDefaultsKey('econt'), fn () => ['pay_after' => 'none', 'insure' => true, 'copies' => 1]);   // 1.8
```

**Why there.** The panel point has the shape `ModulePoints::provide($module, PANEL, $code, $feature)`; a fifth argument would change a listed signature and the manifest would put a courier's UI facts far from the view they belong to. A container key beside `panelKey()` is how X3 already says «this is my panel», needs no manifest change, is read only while the panel is usable and drawn (module active, licence for creating a waybill, the view really drawn), and costs nothing for a module that declares none.

**What the core does.** When the create form is shown it puts a default into `voucherInput` for each key that is **still unset**. A value staff chose is never overwritten, not on a re-render, not after a refused create, not when staff cleared the field (an empty value is a value). After a voucher is created `voucherInput` is emptied as before, and a later form is seeded again.

**What the core checks** (`App\Shipments\PanelDefaults`), per key; what fails is **ignored** (the rest stands) and logged by closed reason only (`key_invalid`, `value_invalid`, `too_many_keys`, `not_an_array`, `declaration_threw`; never a key or a value):

| Part | Rule |
|---|---|
| the declaration | an array, at most **20** keys (the rest are ignored) |
| key | `[a-z][a-z0-9_]{0,31}` |
| value | an `int`, a `bool`, or a plain-text string (`PlainText`) of at most **100** characters. A float, an array, an object, `null` or a longer or non-plain string is ignored |

**The module still validates everything.** The core seeds; it does not vouch. `voucherInput` is still untrusted browser input (X3): the assembler checks every value it receives, defaults included.

### 12.3 Compatibility of 1.8

A module that asks for `^1.0`–`^1.7` still loads on 1.8 and sees no difference: a refusal without a field, and a panel without a declaration, behave as in 1.7. A module that uses `forField()` or `panelDefaultsKey()` asks for `^1.8`; on an older core `forField()` does not exist (use `new ShipmentRefusedException($code)` there) and the defaults key is ignored.

## 13. Additions of 1.9 (VAL-2e: the list says what modules use; one module per point; the check command)

Three things, all **minor**: nothing that a `^1.0`–`^1.8` module relies on changed.

### 13.1 Members the list now names

Reading the source of a real courier module against this list found members it used that were never written down (they existed, they worked, they were not promised). Each is now a line of the list, so it is a promise from 1.9: it keeps its name, its type and its meaning until the next major step.

| Member | What it is for |
|---|---|
| `EcontDescriptor::CODE` | the code of that courier, to write in the module's own descriptor and registration instead of a string |
| `CourierCredentials::environment()` | the `CourierEnvironment` (live or test) the credentials are for |
| `HttpCall::read()`, `HttpCall::write()` | the two ways to describe an outbound call: a read may be repeated by the client, a write never is |
| `CourierHttpException::closedCode`, `::httpStatus` | the closed reason of a failed call and its HTTP status; a message from the other side is not in them |
| `ShipmentRequest::isPickupPoint()` | whether the destination is a pick-up point (an office or a locker) and not a street address |
| `Currency::code()`, `Money::minorValue()` | the currency code and the amount in minor units, to put into a request (never to compute a price: that stays the core's) |
| `GateDecision::allowed`, `::reason` | what `ModuleGate::decide()` answered |

**What a bare class line promises (made explicit).** A line with only a class name promises the class, its public constructor, its **public properties** and, for an enum, its cases. A **method** or a **class constant** needs its own `Class::member` line. A member the class does not have is promised by nobody, even on a listed class. The lines above are the methods and constants that were used without one.

**Not added, on purpose.** A member that is only reachable through an internal (a repository, a persistence class, a private helper) is not listed because a module happened to call it: the module uses the listed door instead (the settings through `ModuleSettings`, the gate through `ModuleGate`, an amount through `Money`). The courier descriptors of the other two couriers have the same `CODE` constant; they are listed when a module needs one.

### 13.2 One module per point

A point is `(point, courier)`: the assembler, the panel and the address orders of one courier (§5). Before 1.9, when two installed modules both provided the same point for the same courier, the one booted last silently replaced the first, and its container bindings overwrote the first's, so the first module's licence would have guarded the second module's code.

From 1.9 it is deterministic:

- **The first registered module keeps the point.** "First" is the order the registry boots them, which is the order of the installed list.
- **A second claim is refused.** The point is not registered for it, and the bindings it made for that point (the assembler, the panel view, the panel defaults) are put back to the keeper's when its provider has finished booting. Its other points, and every point of a different courier, are not affected.
- **The refusal is logged by codes only**: the module code, the point, the courier and the holder's code. Never a value from either module.
- **It is shown on «Модули»** on the second module's card, in the staff member's language: which seat, which courier, and who holds it. The module stays installed and enabled; only the point is not used.
- **The same module claiming the same point twice is a no-op**, not a conflict.

**Limits to know.** The core restores `bind()` / `singleton()` bindings of the keys it knows (the assembler, the panel and the panel defaults of a courier), after the second module's provider has finished: a module that reads the container inside its own `register()` may still see its own binding there. A value put in with `instance()` is not restored. If two modules should share a courier, one of them must not provide that point; the core does not merge.

### 13.3 `php artisan easyco:check-module <path>`

A static check an author runs before release. It **never loads or runs the module's code**: it reads the files (the PHP tokens of `src/` and `database/`, the Blade views, `composer.json`). `--json` prints the findings as JSON; the exit code is `0` when there is no finding, `1` when there is at least one, `2` when the path is not a folder.

Each finding has a rule id, `file:line` and a sentence. The rules:

| Rule | Fails when |
|---|---|
| `api.class` | the module uses a class of the core that this list does not name |
| `api.member` | the module uses a method, constant, property or enum case of a core class that this list does not name (§13.1) |
| `table.write` | a direct write (query builder, raw SQL or a model) to a table the core creates |
| `table.schema` | a schema change (`Schema::table`, `create`, `drop`, `rename`, a DDL string) on a core table |
| `table.read` | a direct read of a core table with the query builder (read through a listed class) |
| `panel.style` | a `<style>` element or a `style` attribute in a panel view |
| `panel.element` | an element the panel profile drops: `button`, `form`, `script`, `iframe`, `img`, `svg` and the others of §8.5 |
| `panel.alpine` | an Alpine attribute: `x-*`, `@event` or `:attribute` |
| `panel.handler` | an event handler attribute such as `onclick` |
| `panel.class` | a class outside `ModulePanelSanitizer::CLASSES` (§9.1) |
| `panel.wire` | a `wire:model` that is not bound to `voucherInput.<name>`, or any other `wire:` attribute |
| `panel.view-missing` | a panel view the provider binds is not found in the module |
| `manifest.api-range` | the manifest's `requiresModuleApi()` is not a range, does not fit this core's `module_api`, or cannot be read from the file |
| `composer.type` | `composer.json` is missing or its `type` is not `easyco-module` |

**What a pass means.** It is not a certificate. The check cannot see a name built from pieces, a call through the container by a string, a Blade expression, or what the module does at run time; a receiver whose type it cannot tell (an `object` or an untyped parameter) is matched by the member's name against the listed classes and, if nothing fits, is mentioned as a note and never as a finding. The core still checks everything a module hands back (`validation-architecture.md` §3.3a, §3.3b), and the review and the licence stay the fence for a package from outside.

### 13.4 Compatibility of 1.9

A module that asks for `^1.0`–`^1.8` still loads on 1.9. The newly listed members existed before; a module that uses one asks for `^1.9` so that an older core, where the list did not promise it, refuses to load it instead of surprising its author. A module that gave two modules the same point (§13.2) now loses the second one's point where it used to lose the first's: the list order decides, and «Модули» says so.

### 13.5 Hook returns (no change of the API)

What a filter listener **returns** is checked by the core before it goes on (`validation-architecture.md` §3.3c): a text for a column has to be plain text and fit it; the sections of a personal-data export and the media-usage providers can be added to or filled, never removed; the express-checkout partials are a list of view names (a name that is not one is skipped). A return the core refuses is discarded: the value from before that listener goes on, and one line is logged with the hook name and a closed reason (never the value). The hook signatures in the Hook Reference did not change.

The filters a module is most likely to listen to, and what is accepted of each:

| Filter | Accepted | Otherwise |
|---|---|---|
| `catalog.variation.barcode` | a plain-text string of at most 255 characters (the column), or `null` / `''` for «no barcode» | the value from before the listener |
| `privacy.export.sections` | every section that was there, each still with a string `title` and an array `data`; new sections may be added | the sections from before the listener, plus the listener's new well-shaped ones |
| `media.usages` | every provider that was there; providers may be added | the providers from before the listener |

VAL-4b accepts `null` for a barcode and keeps a listener's new export sections where it used to drop them: nothing that was allowed is refused now, so `module_api` did not change.

## 14. Additions of 1.10 (COUR-4c: the courier codes; what the waybill mode decides)

**Minor**: one addition to the list, nothing removed or changed. A module that asks for `^1.0`–`^1.9` loads on 1.10 as before; one that uses the constants asks for `^1.10`.

| Member | What it is for |
|---|---|
| `CourierDirectory::BOXNOW`, `::ECONT`, `::SPEEDY` | the three integrated couriers' codes, so that a module never writes one as a string |

**A change of behaviour, not of the API.** `CourierDirectory::waybillMode()` answers as before, but the core now lets it decide only whether a **new** waybill may be created. An existing waybill is shown, and is printed, looked up and cancelled through its own courier's gateway, in either mode. The order block is therefore drawn for a live waybill of a courier in manual mode too: without a create form, so a module's panel (X3) is not drawn there.

## 15. Additions of 1.11 (COUR-4e: the rows behind the amount to collect)

**Minor**: additions only. A module that asks for `^1.0`–`^1.10` loads on 1.11 as before; one that uses the rows asks for `^1.11`.

`CollectOnDeliveryRows::forOrder(Order $order)`, for a courier that lists what the money is for. It returns `null` for a prepaid order, otherwise a list of `CollectOnDeliveryRow` (readonly):

| Property | What it holds |
|---|---|
| `kind` | `CollectOnDeliveryRowKind::GOODS` or `::DELIVERY` |
| `name` | the line's stored product name; `null` for the delivery row (the module words it) |
| `quantity` | the units still on the order; 1 for delivery |
| `totalMinor` | the whole row in minor units of the order's currency, tax included, after every discount; it may be 0 |

The rows add up to `CollectOnDelivery::minor($orderId)` exactly. Refusals (`ShipmentRefusedException`): `cod_state_unclear` (the amount's own) and `cod_rows_mismatch`, when the rows do not add up or a line cannot be stated (an old line with no stored name or net amount). Nothing is adjusted to fit. **The core stores no VAT group per line**: a module that needs one has its own setting.

## 16. Additions of 1.12 (PAY-2: how a method's money arrives)

**Minor**: one addition to the list, and one rule made stricter. A module that asks for `^1.0`–`^1.11` loads on 1.12 as before; one that names the new refusal asks for `^1.12`.

| Member | What it is for |
|---|---|
| `ShipmentResult::REFUSAL_ONLINE_PAYMENT_UNPAID` (`online_payment_unpaid`) | `ShipmentService::create()`: the order is paid online and the money has not arrived |

**A stricter answer.** `CollectOnDelivery::minor($orderId)` returns `null` only when a payment is settled or the order has no payment row. An unpaid order that pays nothing on delivery (a bank transfer not yet received, an online payment not yet received) is refused with the existing `cod_state_unclear`; it used to answer `null`. `CollectOnDeliveryRows::forOrder()` refuses with it. A module that already handles the refusal needs no change.
