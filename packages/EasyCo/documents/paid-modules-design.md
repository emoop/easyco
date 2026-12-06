# Paid modules and «Куриери Про» — design (MOD-0)

Status: design only, 2026-12-06. No code, no migration, no test is part of this task. Everything marked **(V)** was read in the code of this repository on this date; **(D)** is a decision taken here; **(?)** is not verified and must be checked before it is relied on.

---

## 0. In plain words (for the owner)

- The core of EasyCo stays free (MIT). A paid module is a separate, closed-source package that is added next to the core and plugs into it. The core never needs it; a shop without it works exactly as today.
- The first module is «Куриери Про». It adds what costs real work against the couriers' systems: waybills with one click for Econt and Speedy, live prices from the courier, the split of cash on delivery, and the record of what a delivery really cost the shop.
- A shop gets the module as a normal composer package from a private repository, with a licence key. **The admin never uploads PHP.** Installing and updating happen where the code is deployed (composer on the server, or the Docker build), not in the browser.
- The key is a signed text. It is checked **on the shop itself**, without the internet. If our server is down, nothing happens to a shop. If the key expires, the shop **keeps what it has** (what is installed keeps working, waybills can be printed and cancelled); it only stops receiving updates and the module's new features.
- Three things in the code differ from what the brief assumes, and they decide the first tasks (see §1): Econt and Speedy have no one-click code yet (nothing to move, everything is new); the core does not let a second package add a capability to an already registered courier; and the part of the core a module has to use lives in `app/`, not in packages, so it needs an explicit, small, versioned «module API».
- Before any sale: the lawyer confirms the licence texts (core MIT, modules closed), the accountant confirms VAT on digital sales, and the open questions in §12 are answered.

---

## 1. What the code says, and where it disagrees with the brief

| # | The brief / earlier docs say | The code says (V) | Consequence |
|---|---|---|---|
| 1 | The core keeps «manual entry of a waybill number for Econt and Speedy»; the module adds one-click for them | Right for manual entry (`couriers.<code>.waybills` = `manual`, `OrderTrackingRecorder`). But **no one-click code exists for Econt or Speedy**: `CourierEcontServiceProvider` and the Speedy one register only the `PICKUP` capability (`packages/EasyCo/CourierEcont/src/Providers/CourierEcontServiceProvider.php`). Only BOX NOW binds `LABEL` and `vouchers`. | Nothing to move out of the core for Econt/Speedy: the module is new code. The owner's shop has nothing to migrate (§8.5). |
| 2 | `courier-integration-design.md` §7.2, §7.3, §9.1, §12 put Econt/Speedy create/cancel/labels/quotes in the **core** (stages COUR-4, COUR-5) | Same: not built. | **This document supersedes those stages.** COUR-4 and COUR-5 move into the module (§11). The core packages `CourierEcont` / `CourierSpeedy` keep what they do today (point lists, settlements, checkout map, tracking link). The old doc gets a one-line pointer when MOD-1 is done (not edited now: this task writes one file). |
| 3 | The module attaches «through CarrierRegistration keys» | `CarrierRegistry::register()` **refuses a second registration of a code** (`alreadyRegistered`). A module cannot add `LABEL` to the already registered `econt` entry. The container keys are only half the contract: `CourierDirectory::hasGateway()` also needs the registration to **declare** `LABEL` (V: `app/Couriers/CourierDirectory.php:77`). | **Missing extension point #1:** `CarrierRegistry::addCapability(code, capability)` (§1.2). |
| 4 | The module uses the core's contracts | The parts a module must call or replace are in `app/` (namespace `App\`): `CourierDirectory`, `CourierSettings`, `ShipmentService`, `VoucherBlock`, `ShipmentRequestAssembler`, `OrderTrackingRecorder`, `AfterCommit`, `SenderProfile`. A composer package depending on `App\…` depends on the application skeleton, which has no version. | **Missing: a «module API»** = a short, written list of these classes plus rules about changing them (§1.3, §4). |
| 5 | «Create a waybill» is one flow | `ShipmentRequestAssembler` is **BOX NOW specific**: it reads `order_pickup_points`, accepts only `kind = locker`, expects a compartment size 1–3 (V: `app/Shipments/ShipmentRequestAssembler.php:38-47`). `VoucherBlock` draws size buttons. | **Missing #2:** an assembler per courier (named container key) and a per-courier panel in the order block (§1.2). |
| 6 | A «CARRIER» price mode exists | Kind `carrier` exists, with `CarrierQuoteCache`, `CarrierCallGuard` and a 3000 ms `CallBudget` (V, `courier-integration-design.md` §9.1). **A carrier-kind method is not editable in the core admin** (`ShippingMethodResource.php:147`) and is offered only when some carrier provides `RATE` (`:598`). The «fallback price» column (`fallback_minor`) is planned but **does not exist**. | The price modes ride on this pipeline (§8.3). A small generic core change adds the fallback and a place for module fields on a method (**Missing #3**). |
| 7 | «Waybills already created can still be printed» when the key is expired | `ShipmentService::label()` **asks the courier at print time and stores nothing** (V: `app/Shipments/ShipmentService.php:445`). | Printing and cancelling work only while the module (the gateway) is **installed and bound**. So an expired key must leave the gateway bound and its read/cancel calls allowed (§3.5). Uninstalling the module ends printing; the number and the tracking link stay (§8.4). |
| 8 | `HookRegistry` is the extension mechanism | True, and there are real facts to react to: `shipment.created`, `shipment.creation_failed`, `shipment.cancelled`, `order.tracking_recorded`, `order.placed`, `order.status_changed`; the filter `shipping.quotes` (V: Hook Reference). Rule 10: domain packages never call `Hook::`; only `app/` does. | The module is app-level code and may add listeners; it does **not** put Hooks inside the adapter classes. |
| 9 | Core versions constrain the module | The core is **not a composer package** (the root is the Laravel skeleton; the EasyCo packages are `@dev` path repositories with no versions; no version constant exists, `config/easyco.php` holds only operator switches). | A composer constraint cannot express «works with core 1.3». The module declares a core API range in its manifest, checked at boot (§4). A core version constant is introduced (MOD-1). |
| 10 | Install by composer | `install-and-hosting-direction.md` also targets **managed PHP hosting without a terminal** («zip/release with `vendor/`»). Production today is Docker/Coolify (`deploy-docker.md`). | For Docker the module is installed at **image build**. For a zip install the module ships as a release archive with its `vendor` part, placed on the server by the owner (FTP / file manager), not by the admin. See §3.3 and question Q6. |

### 1.1 What exists and is used as it is (V)

- `EasyCo\Shipping\Carrier\CarrierRegistration` — the named container keys `shipping.carrier.<code>.{descriptor|options|vouchers|sizes|map|tracking}`; `CarrierCapability::{RATE, PICKUP, LABEL}->containerKey($code)`.
- `ShipmentVoucherGateway` (create, findByReference, cancel, label, labelForReference; every call returns a closed `ShipmentOutcome`, none throws for a courier or network problem). `ShippingRateProvider::quote(ShippingContext, CallBudget)`.
- `CourierHttp` port and `AllowlistedCourierHttp`: the **only** way out to a courier; allowlist = hosts of the enabled couriers' current environment; no redirects; writes are never retried by the client (`courier-integration-design.md` §10.2).
- `CourierSettings`: keys `couriers.<code>.<env>.<field>`, secrets `Crypt::encryptString` and write-only in the form; `CourierCredentials` never printable.
- `Shipments` package: `Shipment` aggregate with states, idempotency, `unknown` outcome, `shipment_events`, parcels; `ShipmentService` (create, resolveUnknown, cancel, label).
- Checkout: `CheckoutMap` per courier, the quote pipeline with the handle that binds the final amount, the filter `shipping.quotes` (may remove a method or change an amount, never below 0).
- `HookRegistry` (actions are contained: a failing listener cannot break the caller), `AfterCommit` for after-commit firing.
- Filament panel with `discoverPages(app/Filament/Pages)` — only the app's folder (V: `app/Providers/Filament/*`).
- `composer.json` of every EasyCo package already uses `extra.laravel.providers` (Laravel package discovery).

### 1.2 Missing extension points the module needs (all small, all generic, none mentions a paid module)

| ID | What | Where | Why |
|---|---|---|---|
| X1 | `CarrierRegistry::addCapability(string $code, CarrierCapability $c)`: adds a capability to an **existing** registration; refuses an unknown code; idempotent | Shipping package | Module gives `econt` its `LABEL` and `RATE` (§1 #3) |
| X2 | `shipping.carrier.<code>.assembler` — an interface `ShipmentDraftAssembler` per courier, used by `VoucherBlock` / `ShipmentService` instead of the one BOX NOW assembler; BOX NOW's becomes the first implementation | `app/Shipments` + Shipping contracts | Econt/Speedy need weight, parcel count, office or address, COD split (§1 #5) |
| X3 | `shipping.carrier.<code>.panel` — a Blade view name (or small Livewire/Filament component class) per courier for the order block's form (sizes for BOX NOW; weight, parcels, options for Econt/Speedy) | `VoucherBlock` | The block draws BOX NOW's size buttons only |
| X4 | A **module registry** (§2): discovery, manifest, enabled flag, licence state, a place to contribute Filament pages and lang namespaces | new package `packages/EasyCo/Modules` + a few lines in `AdminPanelProvider` | No way for a package to add an admin page today |
| X5 | `fallback_minor` (nullable) on a method of kind `carrier`, and an editable method form for it; plus an optional extension slot on the method form for module fields | Shipping package + `ShippingMethodResource` | Fallback price; «Корекция»; price mode (§8.3) |
| X6 | A neutral line in the core where a feature is only in a module (§8.6) | Courier settings, order block | «Товарителница с един клик — модул Куриери Про» |

Everything else is reached through what exists: bindings, the registry, hooks, settings, the quote handle.

### 1.3 The «module API» (what a module may rely on)

A short file `packages/EasyCo/documents/module-api.md`, written in MOD-1, listing by name every class a module may use: the Shipping and Shipments contracts and value objects, `CourierDirectory`, `CourierSettings`, `ShipmentService`, `OrderTrackingRecorder`, `AfterCommit`, `HookEventContext`, `ModuleGate` (§2). Rules: a listed class changes its public signature only in a **major** step of the module API version (§4), and a test in the core fails if a listed class or method disappears. A class not on the list is private to the core, whatever its visibility.

---

## 2. Package shape of a paid module

### 2.1 Package and repository

- **Repository:** `easyco-pro/courier-pro` (private, closed). Never inside the MIT repository. Licence file `LICENSE` = our commercial licence (text from the lawyer, §12 Q1); `composer.json`: `"license": "proprietary"`.
- **Composer package:** `easyco-pro/courier-pro`, `"type": "easyco-module"`.
- **Requires:** `php ^8.3`, `ext-sodium`, `ext-json`, and the EasyCo packages it uses by **public name** (`easyco/shipping`, `easyco/shipments`, `easyco/extensibility`), with constraints once those are published as versioned packages; until then the module declares the core range in its manifest only (§4). It requires **no** GPL package (§9).
- **No composer scripts, no plugins** in the module (§7).
- Namespace `EasyCoPro\CourierPro\`. Folders: `src/`, `database/migrations/`, `lang/{bg,en}/`, `resources/views/`, `tests/`, `docs/`.

### 2.2 The manifest (how the core finds it)

`composer.json`:

```json
{
  "name": "easyco-pro/courier-pro",
  "type": "easyco-module",
  "license": "proprietary",
  "extra": {
    "easyco-module": {
      "code": "courier-pro",
      "manifest": "EasyCoPro\\CourierPro\\Manifest",
      "licence-key-id": "easyco-pro-1"
    }
  }
}
```

The core's `ModuleRegistry` reads **`Composer\InstalledVersions`** for packages of type `easyco-module` (no scanning of folders, no code from outside `vendor/`). It instantiates only the manifest class named there. The manifest is **tiny and side-effect free** (no queries, no bindings):

```php
interface ModuleManifest {
    public function code(): string;                    // 'courier-pro'
    public function name(): string;                    // «Куриери Про»
    public function version(): string;                 // semver of the module
    public function releasedOn(): string;              // 'YYYY-MM-DD', baked in at release (§3.4)
    public function requiresModuleApi(): string;       // '^1.0'
    public function provider(): string;                // service provider class, booted only when the gate allows
    public function migrationsPath(): string;
    public function langPath(): string;
    public function filamentPages(): array;            // Filament page classes
    public function features(): array;                 // closed list of codes the gate can switch: 'waybills.create', 'rates.live', 'cod.split', 'costs.record', …
}
```

Why not plain Laravel auto-discovery: discovery would run the provider even when the module is disabled, unlicensed or incompatible. The module has **no** `extra.laravel.providers` entry; the core decides.

### 2.3 How it registers its parts (real extension points)

`ModuleRegistry::boot()` (called from `AppServiceProvider`, after the packages' providers, the same reason `CourierBoxNowServiceProvider` registers in `boot()`), for every installed module whose API range fits (§4) and which is **enabled**:

1. `loadMigrationsFrom(migrationsPath())` — always when installed, **not** gated by the licence (the tables must exist for a frozen shop to read its own data).
2. `loadTranslationsFrom(langPath(), 'courier-pro')` — keys `courier-pro::…`, bg and en.
3. Registers the module's service provider (its `register()`/`boot()` do the bindings below).
4. Adds the module's Filament pages to the panel (X4).

Inside the module's provider:

| Part | How | Existing point (V) |
|---|---|---|
| Econt / Speedy waybills | `$app->bind(CarrierRegistration::vouchersKey('econt'), EcontGateway::class)`, the same class under `CarrierCapability::LABEL->containerKey('econt')` (as `CourierBoxNowServiceProvider` does); `CarrierRegistry::addCapability('econt', LABEL)` | bindings exist; `addCapability` = X1 |
| Live prices | bind `CarrierCapability::RATE->containerKey('econt')` to a `ShippingRateProvider`; `addCapability('econt', RATE)` | pipeline exists; X1, X5 |
| Parcel form | `shipping.carrier.econt.assembler`, `…panel` | X2, X3 |
| Sizes / options | `sizesKey`, `optionsKey` — Econt already has options (`waybills`, `cod_accounting`) | exist |
| Reactions | `HookRegistry::addAction('shipment.created', …)` etc.; the listener validates and **dispatches a queued job** (rule R5 of §15.13.3) | exist |
| Quote adjustment | not used when the provider path is enough; `shipping.quotes` filter is the fallback for a method that is not of kind `carrier` | filter exists |
| Courier hosts | declared by the courier descriptor; the module adds no host the core does not know. Its `EcontDescriptor` hosts for the waybill API are already in the allowlist of the **enabled** courier | `AllowlistedCourierHttp` |

The module never calls `Hook::` from its domain classes (rule 10); only its provider/listener layer does.

### 2.4 Its own data

- **Migrations**, prefix `cpro_` on every table, names short (rule 5), explicit index names, run by the normal `php artisan migrate` (in Docker the `app` container runs migrations on start, V: `deploy-docker.md`). Uninstalling never rolls back (data stays; see §2.7).
- **Settings:** site-settings keys `modules.courier-pro.*` (plain) and `modules.courier-pro.secret.*` (encrypted with `Crypt`, write-only in the form, the `CourierSettings` pattern). Courier credentials are **not** duplicated: the module uses the core's `couriers.<code>.<env>.<field>` through `CourierSettings`.
- **Tables (outline, final in MOD-8 / COUR tasks):** `cpro_costs` (shipment id string, estimate minor, final minor, currency, source, recorded_at), `cpro_method_price` (method id, mode, correction type and value, receiver-pays flag), `cpro_quote_log` (short-lived, no personal data; optional). References to core records are **by id string, never by foreign key into another package's table** (rule 9 spirit); a real unique constraint wherever it states an invariant (rule 2), e.g. one cost row per shipment and kind.

### 2.5 Admin

- «Настройки → Модули» (core, §3.6): the list of modules and keys.
- The module's own pages register through X4: «Куриери Про» (modes per method, sender defaults for Econt/Speedy, test-connection buttons, the cost report). Every page goes through the domain layer; no raw Eloquent writes from an admin resource (CLAUDE.md, admin UI rule).
- The module adds fields to the **existing** pages only through X5/X3 slots, never by patching a core view.

### 2.6 Lang and tests

- `lang/bg` and `lang/en`, namespaced `courier-pro::`; a test fails if a key exists in one language only.
- `tests/` in the module repository, PHPUnit, runs against a checked-out core of the supported range (CI job «module against core N and N-1»). Courier calls are tested with a fake `CourierHttp` and recorded demo responses, as the BOX NOW adapter is (V). A contract test asserts that the module still registers and gates correctly against the core's module API test kit (MOD-1).
- The module's tests never use real credentials.

### 2.7 Enabled and disabled

Three independent switches, in this order of strength:

| State | How | Effect |
|---|---|---|
| **Not installed** | package absent | the core shows its neutral hint (§8.6); nothing else changes |
| **Installed, disabled** | «Модули» toggle `modules.courier-pro.enabled = 0` | migrations and lang loaded; **no** bindings, pages or listeners; the core behaves as if the module were absent; data kept |
| **Installed, enabled** | toggle on (default after install) | parts register; the licence state decides what works (§3.5) |

Disabling is allowed at any time, even with waybills created: those shipments keep their numbers and tracking links, but printing and cancelling at the courier stop (finding #7) until the module is enabled again. The toggle says so before it is switched off.

---

## 3. Licence key

### 3.1 Format (D)

A key is two base64url parts joined by a dot: `payload.signature`.

```json
{
  "v": 1,
  "kid": "easyco-pro-1",          // which of our public keys signs it (rotation)
  "lic": "01J…",                 // opaque licence id (ULID); no personal data
  "module": "courier-pro",
  "edition": "standard",         // 'standard' | 'internal' | 'dev'
  "domains": ["shop.example.bg"],   // exact hosts; «www.» is ignored; a leading «*.» means subdomains
  "iat": "2026-12-06",
  "updates_until": "2027-12-06"   // the last release date this key covers
}
```

- Signature: **Ed25519** over the exact payload bytes, with PHP's built-in `sodium_crypto_sign_verify_detached` (`ext-sodium`, which is part of PHP 8.3; the module requires it, §2.1).
- The **private key lives only with the owner**, offline, never in any repository, `.env` or server; the issuing tool is a small command in a **separate private tooling repository** (not in the core, not in the module). The core and the module hold only **public keys** (a list by `kid`, so a key can be rotated and an old one retired).
- No customer name, e-mail or address in the key. The link from `lic` to the customer is in our sales records (§6).
- A key for the owner's shop: edition `internal`, domains of the owner's shops, issued by hand (decision 4).
- A key for local work: edition `dev`, domains `localhost`, `*.test` — **never sold**; the verifier accepts `dev` only for hosts that are not public domains (question Q3).

### 3.2 Where it is stored

`site_settings` key `modules.courier-pro.licence`, **encrypted** with `Crypt` (APP_KEY) and write-only in the form: the page shows the key id, edition, domains, date and a masked tail, never the whole text. A changed APP_KEY makes it unreadable: the page then says «ключът не може да се прочете — въведете го отново», exactly like `CourierSecretUnreadableException` does for courier passwords (V). The key is not a password for composer (§3.3), so a leaked key lets nobody download the code.

### 3.3 Two separate credentials

1. **The licence key** (above): proves the right to run and to receive updates; checked in the shop; never sent to a third party.
2. **The repository access** (composer credentials, `auth.json` or a build secret): lets the deployment download the code. It is issued per customer by the distribution service (§4) and **expires or is switched off when the updates year ends** — that is what stops updates, not code in the shop. In Docker/Coolify it is a build secret; it is not written into the image.

### 3.4 Offline check, and what «expiry» means

The check runs on the shop, with no network:

1. Read the key; decode; the `kid` must be in the list of public keys; the signature must verify. Else state **invalid**.
2. `module` equals this module. Else **invalid**.
3. The shop's host (from `config('app.url')`, normalised: lower case, no port, no `www.`) matches one of `domains`. Else **domain mismatch**.
4. `updates_until` is a date. The module's `releasedOn()` (baked in at release) is compared with it:
   - `releasedOn <= updates_until` → **licensed**: this version of the module is covered **for ever** (the «perpetual fallback» model);
   - `releasedOn > updates_until` → **expired for this version** (the shop updated past its year, or the repository gave it code it should not have).
5. The state is computed from the key text and a constant; it is cached for the request and re-computed after a key change. No query to our server.

So «expiry» never switches off a version the shop already has: it only means **newer versions are not covered**. A shop that stops paying simply stays on its last covered version.

### 3.5 Behaviour per state (exact)

Legend: ✅ works, ⛔ stops, ➖ n/a. «Frozen» = the module is bound and readable, but creates nothing new.

| Capability | Licensed | **Missing** key | **Invalid** key | **Domain mismatch** | **Expired for this version** | **Our server down** |
|---|---|---|---|---|---|---|
| Storefront, checkout, orders, payments (core) | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| Fixed delivery price, free-above threshold, points, map, BOX NOW (core) | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| Manual waybill number (core) | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| **Live price from the courier** at checkout | ✅ | ⛔ → the method's **fallback / fixed price** is used; checkout never stops | same | same | ✅ (this version keeps working) | ✅ (the check is offline) |
| Mode «За сметка на получателя» at checkout | ✅ | ⛔ → fixed price | same | same | ✅ | ✅ |
| **Create** a waybill | ✅ | ⛔ | ⛔ | ⛔ | ⛔ for a version **newer** than the covered one; ✅ on a covered version (rule §3.4) | ✅ |
| **Print** a waybill already created | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| **Cancel** a waybill already created | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| Status / tracking of existing waybills, cost already recorded | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ |
| Record of **new** cost estimates / finals | ✅ | ⛔ | ⛔ | ⛔ | version rule | ✅ |
| Admin pages of the module | ✅ | read-only with the licence form | same | same | read-only | ✅ |
| Updates (composer) | ✅ in the year | by repository access | n/a | n/a | ⛔ (access ended) | ✅ (not related) |
| Admin notice | none | one quiet line on the «Модули» page | same + reason | same + the host it expected | same + date | none |

Rules behind the table:

- **Print and cancel are never licence-gated.** The gateway stays bound while the module is installed and enabled. They only need the courier's own credentials (core settings).
- **Nothing in the checkout calls our server.** A frozen module changes the price to the fallback and nothing else; a customer never sees a licence word.
- **A frozen shop never loses an order, a price or a number.**
- In a mismatch state the module does **not** try to guess (e.g. a copy of the shop on a staging domain): it shows the expected and the actual host so the owner can ask for a key for the second domain.
- Hidden facts that must not happen: no feature check may sit inside a database transaction or a request path that the customer waits for, other than reading the cached state.

### 3.6 «Модули» page (core, built in MOD-3)

«Настройки → Модули» lists every installed module:

| Column | Content |
|---|---|
| Name, version, released | from the manifest |
| Core module API | fits / does not fit (§4) |
| Switch | enabled / disabled |
| Key | key id, edition, domains, «обновления до …», masked tail; a «Въведи ключ» field (write-only) |
| Status | Licensed / Missing / Invalid / Domain mismatch / Expired for this version, with one plain sentence about what it means (§3.5) |
| Help | link to the module's page; «Скрий подсказките за модули» switch (§8.6) |

The page needs a permission of its own (the staff-access domain, V: `staff-access-domain-design.md`); a key change is written to the activity journal as «changed», never with the value (the `couriers` rule, V).

### 3.7 Online check: none at the start (D)

No phone-home in the first versions. Renewal = a new key text pasted in the page. Reasons: a down server must never matter; the product is cheap; revocation of a leaked key is not worth a dependency. If ever added (later task, MOD-9): at most **once a week**, a background job, sending only the key id and the module version, accepting only a **signed** answer (`{lic, updates_until}` replacing the key text), with a 5 s timeout, no retry storms, and every failure ignored silently.

---

## 4. Distribution, updates and compatibility

### 4.1 Distribution options

Costs are rough and **(?) must be re-checked on the vendor sites before a decision**; I could not verify current prices from the repository.

| Option | What it is | Cost (?) | Effort | Needs from the owner |
|---|---|---|---|---|
| A. **Private Git repository + a deploy token** (e.g. GitHub private repo, a `vcs` repository entry in the shop's composer) | One token per customer is awkward; fine for the owner's own shop and a handful of testers | free | very low | a GitHub account/org |
| B. **Satis / private composer repository on our server** (static `packages.json` + zips behind nginx basic auth, one htpasswd entry per customer, switched off when the year ends) | Full control; no vendor; we generate the entries and the keys together | server we already pay for | medium: a build job, auth, backups, TLS, monitoring | a small server / subdomain, 1–2 days of setup, ongoing care |
| C. **Private Packagist** | Hosted composer repository with per-customer tokens and a customer management UI | monthly fee, from tens of euro (?) | low | a card, the vendor account |
| D. **Hosted licensing + distribution** (Anystack, Lemon Squeezy, Keygen, Paddle…) | Sells, issues licences and (some) serves a composer repository authenticated by the licence key | a percentage per sale and/or a monthly plan (?). Some are the **merchant of record** and handle EU VAT | low to medium: webhook to issue our own Ed25519 key, or adopt the vendor's key format | account, tax information, vendor terms to read |

### 4.2 Recommendation (D)

1. **Start with A** for the owner's own shop and the first testers (decision 4: no real payments yet). One private repository, one deploy token, one hand-issued key.
2. **Before the first sale, choose between C and D**, not B: running our own repository is a service we would have to keep alive for a €10–20 yearly product. D is the likely end state because a merchant of record also removes the VAT work of §6; but it must be able to deliver **our** signed key (webhook → our issuer), otherwise the offline check of §3 does not apply. This is question Q2.
3. B stays as the fallback if both are rejected.

### 4.3 Updates

- Updates are `composer update easyco-pro/courier-pro` (or a new Docker build) with the repository access of §3.3. The repository access ends with the updates year, so no check inside the shop is needed to stop updates.
- Migrations run on the next `migrate` as for any package.
- The module has a **changelog** and a `releasedOn()` per version; both are in the manifest.

### 4.4 Compatibility between core and module

Because the core is not a composer package (finding #9), compatibility is declared and checked in the shop:

- The core gets **a version file** `config/easyco.php` → `'version' => '1.0.0'` and `'module_api' => '1.0'` (MOD-1). Semver for the module API: **major** = a listed class or contract changed incompatibly; **minor** = additions.
- The module manifest declares `requiresModuleApi() = '^1.0'`.
- At boot the registry compares. If the core's module API does **not** satisfy the module's range, the module is **not registered** (state «несъвместим»); the core logs one line, the «Модули» page says «модулът изисква по-нова/по-стара версия на ядрото», and the shop keeps working without the module's features (a frozen-like state with the gateway **not** bound — printing existing waybills is then not possible, which is why a core update that breaks the API is a major step, announced, and the module is released first).
- **Core updated, module not:** if the API range still fits, nothing changes. If not, see above; the owner is told on the page.
- **Module updated, core not:** the module's range simply does not fit; it is not registered; composer is not involved at all.
- The core's CI keeps a **module API test kit**: a fake module that uses every listed class; it fails when the API is broken. The module's CI runs against core N and N-1.
- The composer `require` of the module lists only the **public EasyCo packages** once they are versioned; until then it lists none and relies on the manifest check.

---

## 5. Security

1. **The code is trusted because of where it comes from:** our private repository, reached with credentials we issued. Nothing downloads, evaluates or `include`s code from a licence server, from the admin, or from a key. The key is **data**: a signed JSON that the verifier parses with `json_decode` into a closed set of fields; unknown fields are ignored; nothing in it is ever executed, used as a path, a class name or a query.
2. **No PHP upload in the admin** (platform rule). The admin cannot install, replace or edit a module; it can only toggle, and paste a key.
3. **The key never grants admin rights.** It has no role, no account, no permission; the licence state is read-only information. The «Модули» page needs the staff permission of §3.6.
4. **Secrets never in logs.** The licence text, the courier credentials, tokens and Authorization headers are redacted by the same redactor as courier snapshots (V: `courier-integration-design.md` §10.4); a test greps a failing-request log for the key text. The licence is shown masked. Courier credentials are used only through `CourierCredentials` (not printable).
5. **Outbound traffic stays through `CourierHttp`** (allowlist, https only, no redirects, caps, no retried writes). The module declares no host the core's allowlist does not know and makes no call of its own to our server (§3.7).
6. **Supply chain:** the module has no composer scripts or plugins; `composer install --no-scripts` is possible for it; the repository access token is read-only and per customer; the release build is reproducible and signed by a git tag; dependencies of the module are limited to what the core already has plus nothing else without review (§9).
7. **Failure containment:** the module's listeners run inside the registry's try/catch; a failing module can never undo a fact (V: actions are contained).
8. **Personal data:** the module sends the courier what a waybill needs (name, phone, address) as BOX NOW does today; request snapshots follow the same retention and GDPR rules (V: `courier-integration-design.md` §11). No personal data in the licence, in a cost row's logs, or in anything sent to us.
9. **Test and production credentials are separate keys** (V) — unchanged.

---

## 6. Sales (outline only, later)

- **Purchase page** on our own site: price, what is included (the year of updates and support), what happens at the end (§3.4 — nothing stops), terms, refund text.
- **Payment and automatic key:** the payment provider's webhook → our issuer (private tooling) → an e-mail with the key and the repository access. Needs a decision between D and C (§4.2).
- **Domains:** the buyer enters the shop host at purchase; one more host costs extra or needs a second key (Q4).
- **Invoice:** an invoice per sale from the seller of record.
- **VAT on digital sales in the EU:** to be checked with the accountant — OSS (the One Stop Shop) registration, VAT of the buyer's country for consumers, reverse charge for a valid VAT number of a business; whether a merchant of record changes who is the seller. **Not decided here.**
- **Refunds:** the EU withdrawal right for digital content, and the right to waive it when delivery starts with the buyer's consent, to be written with the lawyer; the key is revoked only by not renewing (no online revocation, §3.7).
- **Renewal:** the repository access is extended and a new key text with a later `updates_until` is sent.
- **Support:** one channel, response time stated, what is not supported (courier outages, wrong courier credentials).

---

## 7. Where each point of the brief is answered

| Brief item | Section |
|---|---|
| Package shape, registration, migrations, settings, admin, lang, tests, enable/disable | §2 |
| Licence key: format, storage, offline check, online check, «Модули» page, every state | §3 |
| Distribution options, cost, recommendation | §4.1–4.2 |
| Updates and compatibility | §4.3–4.4 |
| Security | §5 |
| Sales (outline) | §6 |
| «Куриери Про» split, price modes, COD split, cost record, hints, owner's shop | §8 |
| Dependency licences | §9 |
| Stages | §11 |
| Open questions | §12 |
| Extension points: which exist, which are missing | §1.1, §1.2 |

---

## 8. «Куриери Про» in detail

### 8.1 Free forever in the core (decision 2, and V)

Point lists and their sync (`SyncCourierPointsJob`, `PickupPointSyncer`), the checkout map (`CheckoutMaps`, `EcontCheckoutMap`, `SpeedyCheckoutMap`, `BoxNowCheckoutMap`), fixed prices of the kinds `flat`, `free`, `per_class` and the free-above threshold, **BOX NOW vouchers with one click** (`BoxNowGateway`, `ShipmentService`, `VoucherBlock`), **manual entry** of a waybill number for Econt and Speedy (`OrderTrackingRecorder`), tracking links (`EcontTrackingLink`, `SpeedyTrackingLink`), the courier credentials page «Куриери» with the secrets vault, the `Shipments` aggregate and its history, the hooks.

### 8.2 What the module adds

| Feature | Notes |
|---|---|
| **Econt waybill:** create, print, cancel | `LabelService.createLabel` (`validate` before `create` when staff presses «Промени»), `deleteLabels`, the label PDF; demo host first (V: `courier-integration-design.md` §7.2) |
| **Speedy waybill:** create, print, cancel | `POST shipment`, `print`, `shipment/cancel` (V: §7.3) |
| **Order block for Econt/Speedy** | weight, parcel count, delivery to office / address (from the order), sender profile, open-before-payment (`payAfterAccept` / `payAfterTest`; Speedy `obpd`), via X2/X3 |
| **Live prices** | `quote()` = Econt `createLabel mode=calculate`, Speedy `calculate`; through the existing cache, guard and budget |
| **Price modes** | see §8.3 |
| **COD split** | see §8.4 |
| **Delivery cost record** | see §8.5 |
| **Later:** bulk waybills (`createLabels`, a «Пратки» bulk action), polling of statuses (`getShipmentStatuses`, Speedy `track`) | stages COUR-7, COUR-8 |

### 8.3 Price modes (owner's pricing decisions)

Per shipping method, three modes:

| Mode | Where it lives | Behaviour |
|---|---|---|
| **«Твърда»** | core (`flat`, `free`, `per_class`) | unchanged |
| **«От куриера»** + optional **«Корекция»** | module; method of kind `carrier` | price = the courier's answer (via `RATE`) ± a correction (a fixed amount, or a percentage). The core's free-above threshold still applies (V: allowed on `carrier` kind). **Fallback:** the method's own fallback price (X5) when the courier does not answer inside the budget; the customer is never left without a price. |
| **«За сметка на получателя»** | module | the customer is shown **no delivery price** and pays the courier at delivery. The provider returns a zero-amount quote carrying a flag; the order records the mode so the waybill puts the **courier service payer = RECIPIENT** |

- BOX NOW: **fixed only** (the module refuses the other modes for it; BOX NOW has no live rate).
- The checkout never calls a courier inside the order transaction; it uses the quote **handle** bound earlier (V). A courier outage shows the fallback price and is logged once per minute at most.
- The mode, the correction and the fallback are stored in `cpro_method_price` (module) and the generic `fallback_minor` (core, X5). When the module is absent, a method of kind `carrier` is not offered (V: `ShippingMethodResource.php:598`), exactly as today.

### 8.4 Cash on delivery split

The customer sees products + the **fixed** delivery price and pays exactly that (the owner's example: blouse 45 €, delivery 5 €, total 50 €); the shop pays the courier's real price; a re-weighing by the courier is the shop's cost, never the customer's.

| Courier | Mapping (D) | Verified? |
|---|---|---|
| **Econt** | `cdAmount` = products (45), `paymentReceiverAmount` = the fixed delivery shown to the customer (5), `paymentSenderMethod` pays the rest; the courier collects 50 and the shop pays the real tariff | field names are from Econt's documentation (V in `courier-integration-design.md` §7.2 as «D»); the receiver-amount behaviour to be **confirmed with the Econt demo account** (COUR-4a) |
| **Speedy** | likely: COD amount = total (50), `payment.courierServicePayer = SENDER`, `fiscalReceiptItems` listing the products and the delivery | **not confirmed**: no fixed receiver amount was found. Confirm with a Speedy test account (COUR-4b) before building; until then COD split is **off** for Speedy and the module says so |

- The amount comes from the order's records (lines + delivery), not from the COD payment alone: `ShipmentRequestAssembler` today reads the pending COD payment amount and excludes delivery from the declared value (V). The module's assembler (X2) reads both and refuses an order whose parts do not add up to the COD payment (`cod_state_unclear`, as today).
- An edited order (voids and re-issues the COD payment, V) is re-read at waybill creation, never cached.
- Records of who pays what are written to the shipment snapshot (redacted of credentials).

### 8.5 What the delivery cost the shop

- At waybill creation the courier answers with a price (Econt `totalPrice`, Speedy's `price` in the response, (?) verify): saved as the **estimate** (`cpro_costs`, `kind = estimate`).
- Later, the courier's **final** amount (after re-weighing, extra services) from the status or report call: a **new row** `kind = final`, never an overwrite of the estimate (the append-only rule of CLAUDE.md §4 in spirit). An order shows «Цена за доставка (приблизително)» and then the final one.
- A small report: per month, delivery paid by customers vs paid to couriers.
- `shipment.status_changed` and `shipment.cod_remitted` are the reserved hooks of §15.13.5; the module fires nothing into the core for cost; it keeps the figures itself and exposes a **module-level** hook `courier-pro.cost.recorded` (named in the module's own Hook Reference; added in the same commit, rule 10).

### 8.6 What the core shows when the module is not installed (no nagging)

Exactly two places, both text, both only where the feature would be:

1. «Куриери» settings page, the «Товарителници» choice of Econt and Speedy: «С един клик» is shown **disabled**, with the line «Товарителница с един клик — модул Куриери Про».
2. The order page, in the tracking-number field of an order delivered by Econt or Speedy in manual mode: one muted line under it, the same sentence, a link to the «Модули» page.

Never: a banner, a dashboard card, a pop-up, an e-mail, a notification, anything in the storefront, anything repeating. One switch «Скрий подсказките за модули» on the «Модули» page hides both. The hints are plain translated strings in the core (no network, no module code).

### 8.7 Migration path for the owner's shop

1. Today's shop has `couriers.econt.*` and `couriers.speedy.*` credentials (core) and possibly the stored `waybills = one_click` (it **reads as manual** while no gateway exists, V: `CourierDirectory::waybillMode`). Nothing is converted.
2. Install the module (§2), run migrations, paste the hand-issued key (edition `internal`).
3. The stored `one_click` choice becomes effective automatically when the gateway appears; staff can switch it back.
4. Existing orders keep their manual tracking numbers; existing BOX NOW shipments are untouched.
5. Rollback = disable or remove the module; data tables stay.

---

## 9. Dependency licences (for the owner, before publishing the core)

Read from `composer.lock` and `package-lock.json` of this repository on 2026-12-06; I did **not** open the individual `LICENSE` files of the vendor folders.

**Composer (production and dev together, 166 packages):** 130 are MIT or MIT-compatible (MIT 130 incl. dev, BSD-3-Clause 30, Apache-2.0 2, one dual `MIT | Apache-2.0`: `chillerlan/php-qrcode`). Packages whose licence is **not** plain MIT/BSD/Apache-2.0:

| Package | Declared licence | Pulled in by | Assessment |
|---|---|---|---|
| `nette/php-generator` 4.2.2 | `BSD-3-Clause`, `GPL-2.0-only`, `GPL-3.0-only` | `filament/support` | **OR choice**: usable under BSD-3-Clause; we must record that we use it under BSD-3 |
| `nette/schema` 1.3.6 | same triple | `league/config` | same |
| `nette/utils` 4.1.5 | same triple | the two above | same |

No package is GPL **only**.

**npm (`package-lock.json`):**

| Package | Licence | Scope | Assessment |
|---|---|---|---|
| `@fontsource/*`, `@fontsource-variable/*` (Inter, Lora, Manrope, Cormorant Garamond, Montserrat) | OFL-1.1 | dev dependency, but **the font files are copied to `public/fonts` and served** (V: `scripts/copy-storefront-fonts.mjs`) | SIL OFL allows bundling and redistribution with software; the fonts cannot be sold alone and the OFL text must travel with them. Not GPL. Keep the licence files in `public/fonts` |
| `lightningcss*` | MPL-2.0 | dev, build tool, not shipped | file-level copyleft; no obligation for our code |
| `tslib` | 0BSD | dev | permissive |
| `type-fest` | `MIT OR CC0-1.0` | optional | permissive |
| ISC (7), Apache-2.0 (5), BSD-3 (1) | permissive | | fine |

Also to settle before publishing the core: **there is no `LICENSE` file at the repository root** (V; each package's `composer.json` says `MIT`, the root says `MIT`). A `LICENSE` file, copyright holder name, and a note about the third-party licences above must be added by the owner/lawyer — not part of this task.

**For paid modules:** the same rule — no GPL package, no «GPL-only» dependency, and `composer licenses` / an npm licence report in the module's CI that fails on `GPL`/`AGPL`/`SSPL` in a hard dependency. A module adds **no** new third-party dependency without review; Ed25519 uses PHP's built-in sodium.

---

## 10. Platform constraints, and how each is kept

| Constraint | Kept by |
|---|---|
| No PHP uploaded through the admin | §2.7, §5 (2): the admin toggles and pastes a key only |
| Paid module = composer package from a private repository; updates by composer with the same access | §2.1, §3.3, §4 |
| The core never depends on a paid module | the registry is in the core and knows no module by name; the hints are plain strings (§8.6); X1–X6 are generic (§1.2) |
| A licence server that is down never stops a shop | §3.4, §3.5, §3.7: no network in any check |
| An invalid or expired key stops only updates and new features | §3.5 table |
| No GPL in the core or in a paid module | §9 |

---

## 11. Stages (each one small enough for one review)

«Needs» names what the owner or a third party must supply. A stage lists what it **must not touch**.

| Stage | Goal | Targeted tests | Needs / must not touch |
|---|---|---|---|
| **MOD-1 Module mechanism** | New package `packages/EasyCo/Modules`: `ModuleManifest`, `ModuleRegistry` (reads `InstalledVersions`, boots enabled & compatible modules), `ModuleGate`, the core `version` and `module_api` constants, `module-api.md` with the first list; the Filament panel hook (X4) | a fake module: discovered, booted, skipped when disabled, skipped when the API range does not fit; no provider runs when disabled; the module API test kit | no licence logic yet; must not touch the courier code |
| **MOD-2 Licence verifier** | `LicenceVerifier` (Ed25519, sodium), `LicenceKey` value object, the key list by `kid`, the state enum (§3.5), encrypted storage, the cache; **a separate private tool** to issue keys (not in this repository) | valid / bad signature / unknown kid / wrong module / domain mismatch / expired-for-version / missing; the key never in a log or exception; domain normalisation | the issuing tool and the private key stay outside; no network |
| **MOD-3 «Модули» page** | The core page: list, toggle, key form (write-only), status sentences, permission, journal entry, «Скрий подсказките» switch | page shows each state; non-permitted staff refused; journal has no key text | uses MOD-1/2 only |
| **MOD-4 Extension points** | X1 `CarrierRegistry::addCapability`; X2 assembler per courier (BOX NOW first, behaviour unchanged); X3 panel per courier; X5 `fallback_minor` + editable carrier method; X6 the two neutral hint lines | the BOX NOW flow is byte-for-byte as before (pin); a fake courier uses X1–X3; the hints appear only when the module is absent and the switch is off | no Econt/Speedy API code; migration for `fallback_minor` run against the real dev DB (CLAUDE.md) |
| **MOD-5 Module skeleton** | The private repository `easyco-pro/courier-pro` with manifest, empty provider, lang, one migration `cpro_…`, one page, tests; installed in the owner's shop through option A with a hand-issued `internal` key | registers; states per §3.5 end to end on a real shop; disabling returns the shop to today | needs the private repo, a token, a key |
| **COUR-4a Econt waybills** | `EcontGateway` (create / cancel / label), `EcontAssembler`, the order-block panel; demo account | recorded responses; the lost-answer `unknown` path; idempotency; COD mapping on demo | **needs the Econt demo account and its credentials** |
| **COUR-4b Speedy waybills** | the same for Speedy | same | **needs a Speedy test account** |
| **COUR-5a Live prices** | the `RATE` providers, cache and budget, the fallback, the «Корекция» | outage → fallback; budget respected; correction maths in whole minor units | uses COUR-4 credentials |
| **COUR-5b Price modes** | «За сметка на получателя»; the mode stored on the order; `courierServicePayer` | modes per method; BOX NOW refuses them | |
| **COUR-5c COD split** | Econt split; Speedy split only after confirmation | blouse 45 + delivery 5 = 50, shop pays the courier; re-weighing leaves the customer's amount unchanged | **Speedy confirmation by test account (Q7)** |
| **COUR-6 Cost record** | `cpro_costs`, estimate and final, order display, monthly report, the module hook | append-only; final never overwrites estimate | |
| **MOD-6 Distribution** | choose C or D (§4.2); set up the repository access per customer; the build job; release checklist | an install from zero on a clean server | **needs the owner's decision Q2** |
| **COUR-7 Bulk waybills** | `createLabels`, a bulk action on «Пратки» | partial failures per order | |
| **COUR-8 Tracking** | Econt / Speedy status polling → `shipment.status_changed` | de-duplication by event key | the hook is reserved in §15.13.5 |
| **MOD-7 Licence tooling for sales** | webhook → issuer → e-mail with key; renewal flow | in the private tooling repository | needs Q2, Q3, accountant (§6) |
| **MOD-8 (optional) Weekly signed refresh** | §3.7 | a down server changes nothing | only if the owner wants it |

Order: MOD-1 → 2 → 3 → 4 → 5, then COUR-4a → 5a → 5b → 5c → 6 (COUR-4b parallel when the Speedy account exists), then MOD-6, COUR-7, COUR-8, MOD-7. Nothing here is built before the lawyer's confirmation of §12 Q1 **for the first sale**; the owner's own shop can start at MOD-5.

---

## 12. Open questions for the owner

1. **Lawyer:** the MIT core + closed modules model, the wording of our commercial licence, the withdrawal-right text for digital goods, copyright holder name for the `LICENSE` file. Required before the core is published and before the first sale.
2. **Distribution and sales vendor:** A for now, then C or D? D (a merchant of record) removes the VAT work but must be able to issue **our** key. Which do you prefer to evaluate first?
3. **Dev and test keys:** may a `dev` edition (localhost, `*.test`) be given to a partner developer for free?
4. **Domains per key:** one shop domain per key, or a staging copy included?
5. **The year:** does support (answering questions) end with the updates year, or is it separate?
6. **Hosting without a terminal:** is a release zip with `vendor/` installed by FTP an acceptable delivery for those shops, or is the module only for Docker/SSH shops at the start?
7. **Test accounts:** can you obtain the Econt demo account and a Speedy test account, and confirm with Speedy how a fixed delivery amount paid by the receiver is expressed (§8.4)?
8. **«За сметка на получателя»:** how should the checkout word it? The core cannot rename a method in the quote (V: the `shipping.quotes` filter refuses renames); the method's own name written by the merchant is the simplest.
9. **Expiry model:** is «perpetual fallback» (the installed version keeps working for ever, only newer versions need the year) what you want, or should a version stop creating new waybills after a grace period?
10. **Courier terms:** do Econt's and Speedy's API terms allow a paid integration to be resold? To be read before the first sale.

---

*No secrets are in this document: keys, tokens and passwords appear only as names of settings, never as values.*
