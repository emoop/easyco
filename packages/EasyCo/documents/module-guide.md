# Module guide

*(MOD-GUIDE. For someone who writes a module for EasyCo. Step by step; [module-api.md](module-api.md) is the reference and wins where the two differ. The guide names no particular module and quotes nothing private. The test `tests/Feature/Modules/ModuleGuideTest.php` reads this file: every core class and member it names in code is in the list of module-api.md §3, every `ec-` class it uses is in the panel kit, every rule id of the check it mentions exists, and the skeleton passes the check.)*

A module adds an ability to a shop without touching the core. The core stays free and complete without it; a shop without the module works as before. What a module may rely on is **a list** (module-api.md §3). Everything else is private to the core, however public it looks, and may change in any release. This guide shows how to build a module inside that list, what the core checks of what you hand back, and how to ship it.

| You want to | Go to |
|---|---|
| know what a module is and how the core treats it | §1 |
| start a module | §2 (copy `examples/module-skeleton/`) |
| plug into a point (waybill, panel, rates, map, a page, settings) | §3 |
| know what you must not do, and why | §4 |
| style a panel | §5 |
| test and check a module | §6 |
| release and install it | §7, §8 |

---

## 1. What a module is

**A composer package of type `easyco-module`.** Its `composer.json` says so and names the module and its manifest:

```json
{
    "name": "example/skeleton-module",
    "type": "easyco-module",
    "autoload": { "psr-4": { "Example\\Skeleton\\": "src/" } },
    "extra": { "easyco-module": { "code": "skeleton", "manifest": "Example\\Skeleton\\Manifest" } }
}
```

The core does not scan folders and knows no module by name. It asks composer which installed packages have the type `easyco-module`, reads `extra.easyco-module` of each, and builds the manifest class with no arguments. The manifest class must be under a PSR-4 path of the package's own `composer.json` (the check reads it from there).

**The manifest** is a class that implements `ModuleManifest`. It is read before the core knows whether the module may run at all, so it is **side-effect free**: no query, no binding, no file write, no network. Ten answers, each checked when the core loads it (a wrong one makes the module `invalid`, below):

| Answer | Rule |
|---|---|
| `code()` | lower-case words joined by hyphens, at most 40 characters, equal to `extra.easyco-module.code` |
| `name()` | not empty; shown to the merchant |
| `version()` | a semantic version `1.2.3` (§7) |
| `releasedOn()` | a real date `YYYY-MM-DD`, written in at release time |
| `requiresModuleApi()` | a range of the module API: `^1.7`, `~1.7` or `1.7` (§7) |
| `provider()` | a service provider class that exists |
| `migrationsPath()` | an absolute folder that exists, or `''` for none |
| `langPath()` | an absolute folder that exists (with `bg/` and `en/`), or `''` |
| `filamentPages()` | Filament page classes that exist, or `[]` |
| `features()` | feature codes like `waybills.create`, the closed list the licence gate can switch; `[]` for a free module |

**The four states.** What the core does with a module depends on `ModuleState`:

| State | When | What runs |
|---|---|---|
| `ModuleState::ACTIVE` | installed, the range fits, the merchant has it switched on (the default after install) | migrations, texts, the provider, the pages, every point it declared |
| `ModuleState::DISABLED` | the merchant switched it off on «Модули» | migrations and texts only: its data and words stay readable. No provider, no pages, no point: the core default runs |
| `ModuleState::INCOMPATIBLE` | `requiresModuleApi()` does not fit the core's `module_api` | **nothing** of it: one log line, the shop works as before |
| `ModuleState::INVALID` | no `composer.json` at the install path, no `extra.easyco-module`, a manifest class that does not exist, does not implement `ModuleManifest` or throws, a code that differs from composer's or that another module already uses, or a wrong answer of the table above | **nothing** of it |

The switch is the merchant's. A module never flips its own switch (`ModuleSettings::setEnabled` is in the list because the page uses it, not because a module may).

**What the «Модули» page shows** (Settings → Modules; it needs the permission «Модули»). One card per installed module: its name, version, release date and package; whether it is compatible (when not: «incompatible — needs ^1.7, the core is 1.5», and the line that nothing of it runs); whether it is switched on, with the button to switch it on or off (switching off asks first and says what stays); its licence (key id, edition, domains, how long updates are covered, and the state in words) with the field for the key, shown once and never again; for an invalid module the reason, e.g. «The module cannot be loaded: …». And, since module API 1.9, the **conflict lines**: when two modules claim the same point for the same courier, the first registered keeps it and the second one's card says, in the staff member's language, «Conflict (waybill panel, <courier>): the seat is already taken by the module “<holder>”. This module is not registered for it and will not be used there.» The module stays installed and enabled; only that point is not used (module-api.md §13.2).

---

## 2. Start from the skeleton

Copy `examples/module-skeleton/` out of the core and rename it. It is complete and small, and `php artisan easyco:check-module` finds nothing in it.

```
my-module/
├── composer.json                    type easyco-module, the code, the manifest class, PSR-4
├── CHANGELOG.md                     first heading = the version
├── README.md
├── phpunit.xml
├── src/
│   ├── Manifest.php                 the ten answers
│   └── SkeletonServiceProvider.php  what the module binds and declares
├── resources/
│   ├── lang/{bg,en}/messages.php    the module's own words, namespace = the module's code
│   └── views/panel.blade.php        a panel on the kit
├── database/migrations/             only when the module has tables (the manifest points here)
└── tests/                           bootstrap.php and the test class
```

**Names.** Four names have to agree, and a test of the skeleton keeps them so:

| Name | Where | Rule |
|---|---|---|
| package | `composer.json` `name` | `vendor/name`, yours |
| module code | `composer.json` `extra.easyco-module.code`, `Manifest::code()` | lower-case with hyphens; it is also the lang namespace, the prefix of your settings (`modules.<code>.*`) and the module's name in every point it declares |
| namespace | `autoload.psr-4`, every file | yours; the manifest class sits under the PSR-4 path |
| view namespace | `loadViewsFrom(…, '<code>')`, the view name `<code>::panel` | the same word as the module code, so a view is never confused with another module's |

**The manifest.** Constants for the facts that change with a release, so a test and the changelog can read them:

```php
use EasyCo\Modules\ModuleManifest;

final class Manifest implements ModuleManifest
{
    public const VERSION = '1.0.0';
    public const MODULE_API = '^1.7';

    public function requiresModuleApi(): string
    {
        return self::MODULE_API; // a literal or a constant of this class: easyco:check-module reads it without running the module
    }

    // … code(), name(), version(), releasedOn(), provider(), migrationsPath(), langPath(), filamentPages(), features()
}
```

**The provider.** Booted only while the module is active. It loads the views, binds what the module brings under the core's named container keys, and **declares** it as a point; the core never uses a binding that is not declared.

```php
use EasyCo\Modules\ModulePoints;
use EasyCo\Shipping\Carrier\CarrierRegistration;
use Illuminate\Support\ServiceProvider;

final class SkeletonServiceProvider extends ServiceProvider
{
    public const COURIER = 'example'; // your own courier's code, written once, here

    public function boot(): void
    {
        $this->loadViewsFrom(dirname(__DIR__).'/resources/views', 'skeleton');
        $this->app->bind(CarrierRegistration::panelKey(self::COURIER), static fn (): string => 'skeleton::panel');
        $this->app->bind(CarrierRegistration::panelDefaultsKey(self::COURIER), static fn (): array => ['pack' => 'box']);
        $points = $this->app->make(ModulePoints::class);
        $points->provide('skeleton', ModulePoints::PANEL, self::COURIER);
    }
}
```

**Texts.** `resources/lang/bg/` and `resources/lang/en/`, the same keys in both (the skeleton's test fails when a key is in one only). The core loads them under the module's code: `__('skeleton::messages.panel.weight')`. A panel is in the admin, so Bulgarian admin texts use «ти».

**Views.** `loadViewsFrom($path, '<code>')` in the provider. A panel view is Blade, but what it prints is cut down by the core (§5). A module never edits or overrides a view of the core.

**Tables.** Only your own, with a prefix you choose (the skeleton has none). Put the migrations in the folder `migrationsPath()` names; the core registers it with the migrator for an installed, compatible module even while it is switched off, and runs them with the shop's next `php artisan migrate`. Give every index and foreign key an explicit short name (MySQL's identifier limit is 64 characters). Never alter or drop a core table (§4).

**Try it locally.** The module lives in its own folder next to the core; install it with the module list (§7) and a `path` repository:

```
set EASYCO_MODULES=[{"package":"example/skeleton-module","constraint":"dev-main","repository":{"type":"path","url":"../my-module"}}]
php scripts/install-modules.php
php artisan config:clear
```

(PowerShell: `$env:EASYCO_MODULES='[…]'`.) A plain `composer install` takes it out of `vendor/` again; the installer never changes the core's `composer.json` or `composer.lock`.

---

## 3. Where a module plugs in

Every point below does what the core did before when no module provides it, when the module is off, incompatible or unlicensed, and when the module throws: the failure is logged and the core default is used. The one exception is a refusal the point is **meant** to make (a `ShipmentRefusedException` from an assembler): that is the answer. Only a point that **creates** something asks the licence gate; printing, cancelling and showing the status of something already created never do (module-api.md §4).

| Point | You bind | Declared with | The core hands you | The core checks of what you hand back |
|---|---|---|---|---|
| **Assembler** (X2) | a `ShipmentDraftAssembler` under `CarrierRegistration::assemblerKey($code)` | `ModulePoints::provide($module, ModulePoints::ASSEMBLER, $code, $feature)` | the order (the listed getters only), the courier, the size, the sender, the panel's `$input` | the draft is compared with the core's own reading of the order **before any lock, row or courier call**: order, courier, cash on delivery, the recipient's phone (module-api.md §8.2); a mismatch is a named refusal, nothing is sent. A draft that throws or is not a `PreparedShipment` falls back to the core's assembler and writes one journal entry (class only) |
| **Panel** (X3) | a Blade view name under `CarrierRegistration::panelKey($code)`; optionally an array of defaults under `CarrierRegistration::panelDefaultsKey($code)` | `ModulePoints::provide($module, ModulePoints::PANEL, $code, $feature)` | `$block` (an allow-list, module-api.md §8.5, §10) and `$courier` | the HTML is rebuilt from an allow-list and the kit's classes (§5); the defaults are checked key by key (module-api.md §12.2) |
| **Address orders** | nothing more than the assembler | `ModulePoints::provide($module, ModulePoints::ADDRESS_ORDERS, $code, $feature)` | the order page then offers the panel for a street-address order too | as the assembler (module-api.md §7) |
| **Rates** | a `ShippingRateProvider` under `CarrierCapability::RATE->containerKey($code)` | the courier's capability (`CarrierRegistry::addCapability` for a courier that exists) | `quote(ShippingContext, CallBudget)` | each quote's currency and an amount from 0 up to nine integer digits and the currency's decimals; a quote above is left out, and none left means «no quote» (the method's fallback price, if the merchant set one). Honour the budget; no database; return quotes in the context's currency only (module-api.md §11) |
| **Pickup catalogue** | a catalogue under `CarrierCapability::PICKUP->containerKey($code)` | the courier's capability | the credentials and the country for the nightly sync | each point: no control or bidirectional character, every text inside its column, a Bulgarian four-digit postcode or none; a bad point is skipped and counted, the run is marked partial (module-api.md §11) |
| **Checkout map** | a map under `CarrierRegistration::mapKey($code)` | none | `url($context)` | the origin is `https://host[:port]` and `origin()` does not throw; the url is https on that origin, no user, no whitespace. Otherwise no map for that courier (module-api.md §11) |
| **Tracking link** | a link builder under `CarrierRegistration::trackingKey($code)` | none | the tracking number | https, no user, port 443, a host the courier's descriptor declares. Any other page is not printed and the number stays plain text (module-api.md §11) |
| **Module pages** | Filament page classes in `filamentPages()` | the manifest | — | the core's own door around every page: «Модули» by default, or the one permission your manifest names with `ModulePagePermission::pagePermission`; the page's `canAccess()` can only narrow (module-api.md §8.1) |
| **Settings** | your keys through `ModuleSettings::get`, `set`, `forget` | — | the core's settings, read only, through `SiteSettingsReader::get` and `getMany` | only keys `modules.<code>.<name>` of your own module; another namespace, another module's key, `enabled` and `licence` are refused and nothing is written (module-api.md §8.6) |

**The contracts of the pickup catalogue, the map and the tracking link** are the interfaces the three container keys expect. In module API 1.9 they are **not in the list**, nor are the value objects the catalogue returns, so `easyco:check-module` reports a module that names them as `api.class`. They are described in module-api.md §11 by what the core checks; until the list names them, a module that needs one asks for it to be listed (a minor step) before it relies on it.

**What every point gets wrong most often**

- The panel's values (`voucherInput.*`) are **untrusted browser input**. The core passes them untouched. Your assembler checks type, range, length and allowed set of every value, ignores unknown keys, and refuses with the closed code `ShipmentResult::REFUSAL_BAD_INPUT`.
- The draft is built from the **order**, not from the panel: the order's id, the courier code, `CollectOnDelivery::minor` for the amount to collect, the order's phone. Facts that come from the panel are rejected by the draft check (module-api.md §8.2).
- A tracking number a gateway answers is inside `TrackingNumber`'s rule (4 to 64 letters, digits and hyphens); a created shipment names the courier that was asked (module-api.md §8.3, §11). Do not strip characters to make a number fit.
- A gateway talks to a courier only through `CourierHttp` with a `HttpCall::read` or `HttpCall::write`, to the hosts the courier's own descriptor states, and keeps secrets out of messages (module-api.md §6).

**A refusal that names the field** (module API 1.8):

```php
use App\Shipments\ShipmentRefusedException;
use App\Shipments\ShipmentResult;

throw ShipmentRefusedException::forField(ShipmentResult::REFUSAL_BAD_INPUT, 'weight', 'Weight (grams)');
```

Staff see the core's sentence around your label: «Check the field “Weight (grams)”.» The key must be one your panel really binds (`wire:model="voucherInput.weight"`) and match `[a-z][a-z0-9_]{0,31}`; the label is plain text of at most 60 characters. A field that does not pass is ignored and the refusal is shown as its code says (module-api.md §12.1).

**Settings, with the fence:**

```php
use App\Settings\Contracts\SiteSettingsReader;
use EasyCo\Modules\ModuleSettings;

final class Notes
{
    public function __construct(private readonly ModuleSettings $settings, private readonly SiteSettingsReader $core) {}

    public function save(string $text): void
    {
        $this->settings->set('skeleton', 'modules.skeleton.note', $text); // your own key: written
    }

    public function shopSetting(string $key): ?string
    {
        return $this->core->get($key); // a core setting: read only, there is no way to write it
    }
}
```

**The licence gate, only before creating something:**

```php
use EasyCo\Modules\ModuleGate;

final class Create
{
    public function __construct(private readonly ModuleGate $gate) {}

    public function may(): bool
    {
        return $this->gate->allows('skeleton', 'waybills.create'); // never before printing, cancelling or showing a status
    }
}
```

A feature code you ask for is one your manifest lists in `features()`. A free module lists none and declares its points with no feature, so the gate is never asked.

**Hooks.** A module may listen to the core's hooks through `HookRegistry::addAction` and `addFilter`. The core checks what a filter listener returns (a text for a column is plain text and fits it; sections of an export and media-usage providers can be added to, never removed); a return it refuses is discarded and one line is logged. See the Hook Reference of `extensibility-design-and-hooks.md`, and [validation-architecture.md](validation-architecture.md) §3.3c.

**What the core checks, in one place:** [validation-architecture.md](validation-architecture.md) §3.3a (rates, pickup points, map, tracking link, create answer), §3.3b (the panel's refusal label and defaults), §3.3c (what a filter returns) and §3.3d (one module per point).

---

## 4. The rules

Each one has its reason, and the check or the core enforces it.

| Rule | Why | Enforced by |
|---|---|---|
| **Use only the listed classes and members** (module-api.md §3). Everything else is private, however public. | A private class changes in a patch release; a listed one only in a major step. A module that uses a private one has no claim and breaks silently. | `easyco:check-module` (`api.class`, `api.member`); the core's list test |
| **Write your own settings only through `ModuleSettings`**, keys `modules.<code>.*`; read the core's through `SiteSettingsReader`. | A settings writer that takes any key could change courier credentials or the admin's own settings. | the settings fence (`not_own_key`, `reserved`, `bad_key`) |
| **Never read or write a core table directly**; use the listed class that owns the value. Your own tables carry your own prefix. | The core's tables change without a major step, and its invariants (history, foreign keys, one owner per value) live in its code, not in the table. | `easyco:check-module` (`table.write`, `table.schema`, `table.read`) |
| **No personal data in a panel.** It gets the allow-list of module-api.md §8.5 and nothing else; do not reach for a name, a phone or an address by another way. | The panel is printed in an admin session, and a module is PHP in the shop's process: the fence is the API. The core's own part of the block shows the recipient to staff. | the allow-list; the rules above |
| **Panel HTML is plain markup and the `ec-` kit** (§5). No `<style>`, no Alpine (`x-*`, `@click`, `:attr`), no `button`, no `form`, no event handler, no `wire:` except `wire:model` on `voucherInput.<name>`. | The core rebuilds the panel from an allow-list and drops the rest, so a panel built from Filament or Alpine components loses its behaviour silently. The create action is the core's. | `easyco:check-module` (`panel.style`, `panel.element`, `panel.alpine`, `panel.handler`, `panel.class`, `panel.wire`); the core's sanitiser at run time |
| **Refuse with a closed code, and name the field with `forField()`.** Write no sentence and no markup of your own. | Nothing a module wrote reaches staff unescaped or unreviewed: the notice is the core's own words around a short plain label. | `ShipmentResult` codes; the label check |
| **Give panel defaults through `CarrierRegistration::panelDefaultsKey()`.** | The field's value lives in the page's `voucherInput`, not in the HTML; only the core can seed it without overwriting what staff chose or cleared. | the defaults check (module-api.md §12.2) |
| **One module per point.** If two modules should serve one courier, one of them must not provide that point. | The first registered module keeps the seat; the core does not merge, and a second claim is refused, logged and shown on «Модули». | `ModulePoints::provide`; the conflict line |
| **No courier-code literals.** Take a courier's code from its descriptor's constant (`EcontDescriptor::CODE` is listed; ask for the others to be) and your own courier's code from your own descriptor, written once. | A string written in ten places is mistyped in one; and a module that writes a core courier's code is easy to confuse with that courier's own code in a refusal or a binding. | review; module-api.md §11 |
| **Validate every panel value in the assembler**, as if the panel did not exist. | `voucherInput` comes from the browser. The form's own checks are comfort. | review; module-api.md §5 |
| **Do not repeat a rule the core owns**: a phone (`PhoneNumbers::parse`), the amount to collect (`CollectOnDelivery::minor`), a tracking number (`TrackingNumber::isValid`). Call the owner. | Two copies of a rule drift apart; the core checks the draft against its own copy anyway. | [validation-architecture.md](validation-architecture.md) §3; the draft check |
| **Ask the gate only before creating**; never before printing, cancelling, or showing a status. | A shop with a missing or expired key must still print and cancel what it already created. A module that gates these is wrong, not strict. | review; module-api.md §4 |

### Before you write a rule

Look the question up in [rule-index.md](rule-index.md): one line per question, with the door to call. If a door exists, call it and do not write the check again. A module may call only the doors below (all in the list of module-api.md §3, which `easyco:check-module` reads); the other lines of the index are the core's own.

- a phone number: `PhoneNumbers::parse`
- a courier code: `CourierDirectory::canonicalCode`
- a tracking number: `TrackingNumber::isValid`; recording one on an order: `OrderTrackingRecorder::record`
- the amount to collect on delivery: `CollectOnDelivery::minor`
- your own settings: `ModuleSettings`
- a refusal that names a field: `ShipmentRefusedException::forField`
- a default value in the panel: `CarrierRegistration::panelDefaultsKey`
- one courier point, one module: `ModulePoints::provide`

If the rule you need is not here, ask for its door to be added to the list; do not copy it.

---

## 5. The panel kit

A panel is a small form drawn in the narrow column of the order page. The core gives it a stylesheet and a fixed set of classes, scoped under a wrapper it puts around the panel; a module writes plain HTML with these classes and ships no CSS and no JavaScript.

**The classes** are the table of module-api.md §9.1 (the one source; a test keeps it equal to the stylesheet and to the sanitiser's list). Not retyped here. In short: a grid and a row (`ec-panel-grid`, `ec-row`), a label and a field (`ec-label`, `ec-field`, `ec-field--short`), a group of options (`ec-choice-group`, `ec-choice`, `ec-choice__desc`), a hint, an information box and a warning (`ec-hint`, `ec-info`, `ec-warning`), a tooltip (`ec-tip`, `ec-tip__text`) and a link that looks like a button (`ec-button`, `ec-button--primary`). Any other class token is dropped and the element stays.

**Rules of thumb.** An explanation is a tip, not a paragraph under the field; only a warning that must always be seen stays visible. One column. Put a tip next to its label, not inside it. A button is a link: the create action is the core's.

Three small examples (the skeleton's panel has the field with the tip). Each one is checked by the guide's test with `easyco:check-module`.

A select with a hint:

```html
<div class="ec-panel-grid">
  <div class="ec-row">
    <label class="ec-label" for="ec-service">Service</label>
    <select class="ec-field" id="ec-service" wire:model.live="voucherInput.service">
      <option value="standard">Standard</option>
      <option value="express">Express</option>
    </select>
    <span class="ec-hint">Express is priced higher.</span>
  </div>
</div>
```

A checkbox with a description under its text:

```html
<fieldset class="ec-choice-group">
  <legend class="ec-label">Extras</legend>
  <label class="ec-choice">
    <input type="checkbox" wire:model.live="voucherInput.fragile">
    <span>Fragile</span>
    <span class="ec-choice__desc">The parcel is marked as fragile.</span>
  </label>
</fieldset>
```

A warning and a link that looks like a button:

```html
<p class="ec-warning"><strong>No sender profile.</strong> <span>Fill it in first.</span></p>
<a class="ec-button ec-button--primary" href="/admin/couriers">Open the courier settings</a>
```

---

## 6. Testing a module

**Run against a core checkout.** The module's tests use the core's `vendor/` for PHPUnit and for the listed classes, and add the module's own `src/` to the autoloader; nothing of the core changes. The skeleton shows it: `tests/bootstrap.php` finds the core through the environment variable `EASYCO_CORE` (a checkout with its `vendor/` installed), or two folders above the module when the module sits in `examples/`.

```
EASYCO_CORE=/path/to/core php /path/to/core/vendor/bin/phpunit -c phpunit.xml
```

Run the module's tests against the core of the module API you ask for and the one before it (`^1.7` means the oldest and the newest 1.x you support).

**What the skeleton's test keeps true** (copy the idea, it needs no database): the manifest agrees with `composer.json`; the first heading of `CHANGELOG.md` is the version; `bg` and `en` have the same keys; and the core's check passes.

**The core's own checks you can reuse.** They are in the core's repository; read them as examples and copy the pattern.

| What | Where |
|---|---|
| a complete minimal module and every state the core can put it in (active, off, incompatible, invalid), with a helper that installs it into a registry | `tests/Support/FakeModules.php`, `tests/Fixtures/Modules/FakeModule/` (module-api.md §4 names it as the kit a module's own tests run against) |
| one module that passes the check, one that fails each rule | `tests/Fixtures/CheckModule/Clean`, `tests/Fixtures/CheckModule/Broken` |
| what a panel keeps and loses | `tests/Feature/Modules/ModulePanelKitTest.php`, `ModulePanelOutputTest.php` |
| a refusal that names a field, and the panel defaults | `tests/Feature/Shipments/ModulePanelFieldRefusalTest.php` |
| the surface the list promises | `tests/Feature/Modules/ModuleApiListTest.php` |

**`php artisan easyco:check-module <path>`.** A static check you run before every release, from the core's folder, on the module's folder (the one that holds `composer.json`). It **never loads or runs the module**: it reads the PHP tokens of `src/` and `database/`, the Blade views, and `composer.json`.

- **What it checks.** The rule ids, each with `file:line` and a sentence (the table is module-api.md §13.3): the classes and members you use are listed (`api.class`, `api.member`); no direct write, schema change or read of a core table (`table.write`, `table.schema`, `table.read`); the panel views stay inside the kit (`panel.style`, `panel.element`, `panel.alpine`, `panel.handler`, `panel.class`, `panel.wire`, and `panel.view-missing` for a bound view that is not there); the manifest's range parses and fits this core (`manifest.api-range`); and `composer.json` has the type (`composer.type`).
- **Exit codes.** `0` no finding; `1` at least one finding; `2` the path is not a folder.
- **`--json`** prints one document: `ok`, `errors`, `module_api`, `checked` (counts of PHP files, view files and panel views) and `findings`, each `{rule, severity, file, line, message}`. A finding of severity `note` is information the static check could not verify (a class built by a Blade expression, a receiver whose type it cannot tell) and never fails the check.

```
php artisan easyco:check-module ../my-module
php artisan easyco:check-module ../my-module --json
```

**What a pass means.** It is not a certificate. The check cannot see a name built from pieces, a call through the container by a string, a Blade expression, or what the module does at run time. The core still checks everything you hand back (§3), and the review of a package and its licence are the fence for one that comes from outside.

---

## 7. Versions and releases

**The module's version** is a semantic version, `MAJOR.MINOR.PATCH`, in `Manifest::VERSION`. A patch fixes inside the module; a minor adds without breaking what a shop has configured; a major changes or removes what a shop relied on (a setting, a table, a behaviour). Write the release date in `releasedOn()` when you release: a licence covers the releases up to a date and compares with it.

**`requiresModuleApi()`.** Ask for the lowest module API that has everything you use, as a caret range: `^1.7` fits 1.7 and every later 1.x, and not 2.0. Use a tilde only to hold a module to one minor, and an exact `1.7` almost never. The additions of each minor step are in module-api.md (§5 for 1.2, §9 for the kit in 1.6, §10 for `parcelWeightGrams` in 1.7, §12 for `forField` and panel defaults in 1.8, §13 for the members named in 1.9): a module that uses one asks for that minor, so that an older core refuses to load it instead of surprising its author. When the core moves to a new major, modules are released against it first (module-api.md §2).

**A release, in git.** One change, one tag:

1. The first heading of `CHANGELOG.md` is the new version, the tag is `v<VERSION>` on the commit that holds it (`## 1.1.0 - 2026-12-18` and `v1.1.0`).
2. `Manifest::VERSION` and `releasedOn()` say the same.
3. **A tag is never moved.** A version that was installed anywhere is a fact; a moved tag makes an exact pin mean two different codes. A bad release is fixed by the next one.

**Installing on a server** (generic; the full procedure is [deploy-docker.md](deploy-docker.md) §7a). The core does not change its own `composer.json`; a build step reads **the module list**, a JSON variable:

```json
[{"package":"<vendor>/<name>","constraint":"1.1.0","repository":{"type":"vcs","url":"https://<host>/<owner>/<repo>.git"}}]
```

- **The constraint is an exact version** (`1.1.0`), never `^1.0` or `dev-main`. The image build caches the install step by the text of that variable; a range or a branch is the same text for the next release, so the build reuses the cached step and ships the **old** module while saying it installed the new one. An exact version changes the text and forces the install again.
- **The access token** for a private repository is **only a build secret**: a read-only token for that one repository, given to the build as a secret (or, where the platform cannot, as the one build argument deploy-docker.md §7a names, never a runtime variable). It is not in the module list, not in the repository, not in a log and not in an image layer. Written in this guide as `<token>`.
- **The licence's public key** is **runtime configuration**, the variable `EASYCO_LICENCE_PUBLIC_KEYS` (`{"<key id>":"<base64 public key>"}`), on at runtime and not needed at build. Without it no licence is valid. The merchant pastes the **licence key** (never the signing secret) on «Модули».
- After a deploy: `php artisan migrate` for the module's tables, `php artisan config:clear`, and restart the queue workers (`php artisan queue:restart`), which keep the code they booted with.
- Back to core-only: a plain `composer install` takes the module out of `vendor/`; its tables and settings stay.

---

## 8. A release checklist

1. `php artisan easyco:check-module <path>` prints no finding (exit 0), against the core you ask for **and** the one before it.
2. The module's own tests pass against both.
3. `requiresModuleApi()` is the lowest range that has everything the release uses (§7).
4. `Manifest::VERSION` is raised by what changed (patch, minor, major), and `releasedOn()` is today.
5. The first heading of `CHANGELOG.md` is that version, with what changed for a merchant in plain words.
6. `bg` and `en` have the same keys; admin texts say «ти».
7. A migration only adds to the module's own tables; every index and foreign key has an explicit short name.
8. No courier-code literal, no private class, no table of the core, no setting that is not `modules.<code>.*`.
9. Every point is declared with the feature that guards what it **creates**, and none guards printing, cancelling or a status.
10. A panel uses the kit only, binds only `voucherInput.*`, and its assembler validates every value.
11. No secret, token, host of a real shop or real name in the repository, the changelog or a test.
12. Commit; tag `v<VERSION>` on that commit; push the tag. Never move or delete a tag.
13. On the server: the module list names the **exact** version; the token is a build secret; the licence public key is runtime configuration.
14. After the deploy: «Модули» shows the module compatible and switched on, `migrate` ran, the workers were restarted.
