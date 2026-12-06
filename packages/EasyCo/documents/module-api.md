# Module API

*(MOD-1; the design is `paid-modules-design.md` §1.3, §4.4. This file is generic: it names no module.)*

A **module** is a composer package of type `easyco-module` that plugs into the core through a manifest (`EasyCo\Modules\ModuleManifest`). This file lists **every class a module may rely on**. Anything not listed here is **private to the core**, whatever its visibility: it may change or disappear in any release, and a module that uses it has no claim.

## 1. The version

The core states its module API version in `config/easyco.php`:

| Key | Meaning |
|---|---|
| `version` | the core's own release (`1.0.0`) |
| `module_api` | the version of **this file** (`1.1`) |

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

# --- Shipping: the courier registry and its contracts (package easyco/shipping) ---
EasyCo\Shipping\Carrier\CarrierRegistry
EasyCo\Shipping\Carrier\CarrierRegistry::register
EasyCo\Shipping\Carrier\CarrierRegistry::has
EasyCo\Shipping\Carrier\CarrierRegistry::find
EasyCo\Shipping\Carrier\CarrierRegistry::all
EasyCo\Shipping\Carrier\CarrierRegistry::providing
EasyCo\Shipping\Carrier\CarrierRegistration
EasyCo\Shipping\Carrier\CarrierRegistration::descriptorKey
EasyCo\Shipping\Carrier\CarrierRegistration::optionsKey
EasyCo\Shipping\Carrier\CarrierRegistration::vouchersKey
EasyCo\Shipping\Carrier\CarrierRegistration::sizesKey
EasyCo\Shipping\Carrier\CarrierRegistration::mapKey
EasyCo\Shipping\Carrier\CarrierRegistration::trackingKey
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
App\Services\OrderTrackingRecorder
App\Services\OrderTrackingRecorder::record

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
- **Extension points that do not exist yet** (a second capability on an existing courier, a shipment-request assembler per courier, a per-courier panel, a method-level fallback price, the neutral hint lines: `paid-modules-design.md` §1.2) join this list when they are built (MOD-4), as a **minor** step.
- **Licence (1.1).** `ModuleGate::allows($module, $feature)` / `decide()` now also checks the module's licence key, offline (`paid-modules-design.md` §3). For an installed, compatible, enabled module a feature listed in the manifest is allowed **only when the licence is `LICENSED`**; each other licence state has its own `GateReason::LICENCE_*` case. A module never reads, parses or stores a key and never compares a date: it asks the gate and nothing else. `LicenceState` is listed because the core's «Модули» page and a module's own admin text name its cases; the classes that do the checking (`LicenceVerifier`, `LicenceChecker`, `LicenceKey`) are private to the core.
- **What a module asks the gate for, and what it never does.** Ask the gate ONLY before a feature that needs a licence: **create a waybill, get a live price, record a new cost**. **Never** ask it before: **printing** a waybill that already exists, **cancelling** one, showing the **status or tracking** of existing shipments, or **reading the module's own data**. Those keep working in every licence state, for ever; a shop with a missing, invalid, wrong-host or expired key must still be able to print and cancel what it already created. A module that gates one of these is wrong, not strict.
- A module's **own tests** run against the core's module API test kit: `tests/Support/FakeModules.php` and `tests/Fixtures/Modules/FakeModule/` show a complete minimal module and every state the core can put it in.
