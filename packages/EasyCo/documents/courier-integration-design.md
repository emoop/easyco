# Courier Integration Design — Econt, Speedy, BOX NOW: pickup points, the checkout picker, shipments and waybills

**Status:** DESIGN ONLY (COUR-0, 2026-11-25). Nothing here is built. No code, migration or test was written for it.
**COUR-0.1 (2026-11-25):** the architect's corrections and the owner's answers to Q1–Q8 are applied in place (§13.1 now lists decisions; launch = 1a → 1b → 2a → 2b → 3a).
**Builds on:** `shipping-domain-design.md` §6 (the three carrier contracts, `CarrierRegistry`, `CarrierCallGuard`, the label idempotency obligation §6.4), §9.1.6 (the pickup-point data contract), §9.3.6–9.3.7 (the pickup kind and the `PickupKindSource` seam built for this stage), `order-lifecycle-design.md` (the six statuses, `OrderStatusChanger`), `mail-design.md` §6.4 (the shipped mail, M3), `security-p8d.md` (`CspSources`, `SecurityHeaders`), `mail-design.md` §2 (the encrypted write-only secret pattern), `acc-4-gdpr-design.md` (anonymisation), `storefront-cache-contract.md`.
**Supersedes:** shipping §9.1.11 **O7** ("bind the pickup `carrier_code` to a method's courier in the courier-map design"), decided here in §3.2.
**Origin:** the architect's brief COUR-0 (2026-11-25), built from the owner's two WordPress plugins (the owner's own «Custom Speedy & Econt Office Lookup» v3.4 and the official BOX NOW plugin v3.0.0), the couriers' public documentation and the owner's decisions.

**Markers.** **V** = verified by reading the repo (file given). **D** = verified in the courier's public documentation on 2026-11-25. **P** = observed in production (the owner's live WooCommerce shop), still to be checked against the courier's docs. **(verify)** = not confirmed; it is either a question to the courier (§13.2) or must be checked by the coder against a test account before the stage that needs it. **I** = my inference or recommendation.

**Not a port.** The plugins are examples of function and flow. The BOX NOW plugin is GPLv2: **no code from it enters EasyCo**. Every adapter is written from the couriers' API documentation. The coder of COUR-3 works from this document and BOX NOW's docs, not from the plugin's source.

---

## 0. In plain words (for the owner)

- **Each courier is an extension that is switched off until you switch it on**, separately for Econt, Speedy and BOX NOW, on a new admin page «Куриери». A shop with a courier switched off has no cost from it: no nightly download, no script in the checkout, no request to the courier.
- **Offices and lockers are kept in our own database** and refreshed every night (plus a «Обнови сега» button). The checkout never asks the courier live. So it is fast, and it keeps working when a courier's site is down.
- **In the checkout the customer chooses the settlement, then the office or locker from a list.** Next to the list is a button «Избери от картата», which opens the courier's own map. The map is loaded only when the button is pressed. On a phone it fills the screen. The choice from the map comes back into the same list.
  - **Speedy's map:** we first try Speedy's official map (widget v2, over https). If it does not work in a real browser, Speedy has the list only until Speedy answers. We do not build our own map.
- **What the customer picked is checked on our side when the order is placed:** the office must exist, be open and belong to that courier and that kind (office or locker). Its name and address come from our list, not from what the browser sends.
- **Waybills («товарителници») work as in your shop today.** On the order page, the BOX NOW block shows the locker and the warehouse and three buttons «Създай ваучер (Малко / Средно / Голямо)». One click creates the voucher. Then a green button with the voucher number opens the label, and a red one cancels it. «Промени» lets you change the locker, warehouse, weight and (for a prepaid order) the number of parcels. Econt and Speedy get one button «Създай товарителница» with the same pattern. Many orders at once are possible from the orders list. A double click never creates two waybills. **Nothing is created automatically:** you create every voucher by hand, as today.
- **Order of work:**
  - **Launch:** the courier base and the BOX NOW lockers, then the settlements and the Econt / Speedy offices, then the checkout picker, then the maps, then BOX NOW vouchers (create, print, cancel, bulk), so BOX NOW works as today and the customer can choose an Econt or Speedy office.
  - **Right after launch:** BOX NOW's automatic statuses (webhooks).
  - **After that:** Econt and Speedy waybills, then automatic statuses and tracking links, then live prices from the courier and the cash-on-delivery reconciliation.
- **What I could not confirm and must ask the couriers** (§13.2):
  - Speedy: how its map hands back the chosen office (we test v2 ourselves first).
  - Econt asks integrators to use a «custom» map address, and does not say how to get one.
  - BOX NOW's webhook signature scheme.

---

## 1. What the code says, and where it disagrees with the brief

| # | The brief says | The code says (V) | Consequence in this design |
|---|---|---|---|
| 1 | "a courier-integration contract (interface) with three adapters" (§6.1) | **The contracts already exist** in `packages/EasyCo/Shipping/src/Contracts`: `ShippingRateProvider::quote(ShippingContext, CallBudget)`, `PickupPointProvider::pickupPointsIn(country, settlement, CallBudget)`, `ShipmentLabelProvider::createLabel(ShipmentRequest)`, plus `CarrierRegistry`/`CarrierRegistration`/`CarrierCapability` (named container keys `shipping.carrier.<code>.<rate\|pickup\|label>`), `app/Services/ShippingProviderResolver.php`, `app/Services/CarrierCallGuard.php` and the idempotency obligation (shipping §6.4). They have zero implementations. | This design **extends** them rather than adding a parallel set (§2.2). `PickupPointProvider` is a *live, per-settlement* call. That contradicts the owner's rule that the checkout reads only a local table, so it is replaced by a *catalogue* contract used by the nightly sync. It has no implementation, so nothing breaks. |
| 2 | "the P8 design's `CspSources` registry", a CSP `frame-src` "on the checkout only" | The document is `security-p8d.md`. `App\Security\Csp\CspSources` is **one process-wide registry** for every storefront page, and the CSP is sent **report-only**. `SecurityHeaders` also sends **`Permissions-Policy: … geolocation=() …`**, which is **enforced** on every storefront page, the checkout included (`app/Storefront/Support/SecurityHeaders.php:27`). | (a) `CspSources` gains a **route-scoped** source set so a map origin is added to the checkout only (§4.6). (b) **Without a change, the couriers' «use my location» cannot work inside their iframes**, whatever `allow="geolocation"` says: a page with `geolocation=()` cannot delegate it. The checkout gets its own Permissions-Policy that delegates geolocation to the enabled map origins only (§4.6). |
| 3 | "outbound HTTP guard / allowlist", "`security-ideas` item 7 (SSRF: one HTTP client with a host allowlist)" | **No such client exists.** The only outbound call in `app/` is `VarnishPurger` (`Http::timeout()`). `security-ideas-2026-10-25.md` is named in `roadmap-v1.md` but **is not in the repo**. | COUR-1 builds the one client (§10.2). It is the first one; it becomes the pattern. |
| 4 | the method model has "courier + delivery type" | `shipping_methods.courier` is **free text** (a display/grouping name, stage 5f). `shipping_methods.carrier_code` exists but the domain allows it **only for kind `CARRIER`** (`ShippingMethod.php:376`, `carrierCodeNotAllowed`). The storefront sends the courier's **display name** as the order's `carrier_code` (`resources/js/storefront-checkout.js:1535`). `addresses.carrier_code` is free text ≤ 255. | §3.2: `carrier_code` becomes "the integrated courier" on **any** kind (an invariant relaxed, existing tests listed). For an integrated method the server, never the client, writes the order's `carrier_code`. |
| 5 | "the order stores a shipping snapshot (check its fields)" | `orders` carry `shipping_minor`, `shipping_method_name`, `shipping_method_code` (= method id), `shipping_courier`, `shipping_delivery_type`, `shipping_service_code`, `delivery_type` (`street_address\|pickup_point`), `carrier_code`, `pickup_point_reference`, `pickup_point_name`, `pickup_point_address`, `pickup_point_kind`, `settlement`, `parcel_weight_grams` (MEAS-1, `2026_11_13_000001`), **`tracking_number` (a column no app code writes today**: shown in the admin and the account area only; it is **not a field of the `Order` aggregate**: `packages/EasyCo/Order/src` never mentions it. It was added for order-editing-design §3 E6, which also added `OrderEventType::TRACKING_RECORDED`, still without a writer), `recipient_email` (ACC-3c: delivery mails only). The same fields are in `order_placement_snapshots`. | **No new order column is needed for COUR-1…3.** `tracking_number` gets its one writer, an app-layer `OrderTrackingRecorder` (§6.6). |
| 6 | the order becomes «completed» (BOX NOW plugin auto-create) | EasyCo has **no «completed»**: `placed, confirmed, shipped, delivered, cancelled, refunded` (`OrderStatus.php`). `OrderStatusChanger::ship()` takes no tracking number. | Moot: **no auto-create** (Q3, decided). Vouchers are created by hand (§6.4). |
| 7 | "M3 status mails" | **M3 is not built.** Only the confirmation mail exists. `OrderMailRecipients::DELIVERY_MAILS = ['order.shipped', 'order.tracking']` reserves the keys. | The tracking link is provided by the adapter (§8.3). The mail itself stays M3's. |
| 8 | "Postcode → region lookup exists (find the dataset)" | `resources/data/bg-postcodes.php` (GeoNames, CC BY 4.0, **4359 postcodes**, `postcode → [[settlement, admin1 region code]]`) read by `App\Support\BgPostcodes` (with `normalise()`: prefix strip and Latin transliteration). **No municipality**, and several settlements may share one postcode. | Reused as the settlement backbone (§3.3). Same-name settlements are told apart by postcode + region, never by name alone. |
| 9 | "settings storage; encrypted like the other secrets" | V: `mail.smtp.password` is `Crypt::encryptString` in `site_settings`, **write-only** in the form, dropped from the Livewire snapshot in `dehydrate()`, "saved / unreadable" state from `MailConfigurator::secretState()`, no value in the journal (`app/Filament/Pages/Settings/MailSettings.php`, `mail-design.md` §2.1). | The courier credentials use exactly this pattern (§10.1). |
| 10 | "the «needs attention» list" | V: `App\NeedsAttention\NeedsAttentionSource`, sources tagged in `AppServiceProvider.php:110`. | Three new sources (§6.8, §3.5). |
| 11 | label idempotency | Shipping §6.4 obliges a label provider to use a carrier-side idempotency key **or** a lookup by our reference, **else refuse to run**. None of the three APIs is documented to offer either for creation (verify). | Strictly read, §6.4 would forbid all three adapters. §6.3 replaces it with an equally safe rule: the attempt is written *before* the call, never retried automatically, and an unknown outcome is resolved by staff. **§6.4 must be amended when COUR-3 is built**; this is flagged, not silently changed. |

---

## 2. Architecture

### 2.1 Where it lives

| Layer | Where | What |
|---|---|---|
| Courier-neutral contracts and value objects | `packages/EasyCo/Shipping` (exists) | `CarrierRegistry`, the contracts of §2.2, `PickupPoint` (extended), `CourierHttp` (a port: the adapters' only way out) |
| **Shipments domain** (new package) | `packages/EasyCo/Shipments` | `Shipment` (aggregate), `Parcel`, `ShipmentStatus`, `ShipmentEvent`, repository contracts, `Persistence/Eloquent`. Pure PHP (rule 1). It references the order **by id string** (rule 9), never by importing `Order`. This is the owner's queued idea: "waybills, not invoices". |
| One package per courier | `packages/EasyCo/CourierBoxNow`, `packages/EasyCo/CourierEcont`, `packages/EasyCo/CourierSpeedy` | The adapters: request building, response mapping, the map payload parser, status mapping, hosts, tracking URL. They depend on `Shipping` (+ `Shipments` contracts) **only**, and call out only through `CourierHttp`. No Laravel facade, no settings read, no Hook. So each can be unit-tested with a fake `CourierHttp` and recorded responses. |
| App glue | `app/Couriers/` | `CourierSettings` (+ credentials vault), `AllowlistedCourierHttp` (the `CourierHttp` implementation), the sync command and job, the point / settlement readers, the checkout endpoints, `ShipmentService`, the webhook controller, the status poller, needs-attention sources. Filament: the «Куриери» settings page, the order-page actions, the bulk action, the «Пратки» list. |

**Why per-courier packages and not `app/Couriers/BoxNow`** (I): the owner wants "an extension". A package with its own service provider is the unit that can be left out of a build entirely, and the precedent is `EasyCo\Payment`'s adapters. The cost is three `composer.json` files and path repositories, as for every other EasyCo package.

### 2.2 The contracts (sketch; the existing ones change only where noted)

```php
// Shipping package. REPLACES PickupPointProvider (no implementation exists; it was live per settlement).
interface PickupPointCatalogue                       // capability key: shipping.carrier.<code>.pickup
{
    /** Every point the courier lists for the country, for the nightly sync. Never called by the checkout. */
    public function allPoints(CourierCredentials $credentials, string $countryCode): PickupPointBatch;
    /** The courier's settlements (Speedy sites, Econt cities); BOX NOW returns an empty list. */
    public function settlements(CourierCredentials $credentials, string $countryCode): array;
}

// Shipping package. WIDENS ShipmentLabelProvider (createLabel only) into the full waybill lifecycle.
interface ShipmentGateway                            // capability key: shipping.carrier.<code>.label
{
    public function create(ShipmentRequest $request, CourierCredentials $credentials): CreatedShipment;
    public function cancel(string $externalId, CourierCredentials $credentials): void;
    /** One PDF for one or many shipments of this courier (merged when the courier can; see §6.5). */
    public function labels(array $externalIds, LabelFormat $format, CourierCredentials $credentials): LabelDocument;
    /** @return list<CarrierStatusEvent> — polling couriers only; BOX NOW answers by webhook. */
    public function track(array $externalIds, CourierCredentials $credentials): array;
    public function trackingUrl(string $trackingNumber): ?string;
}

// Shipping package. The adapters' ONLY way to the network (implemented in app/ by AllowlistedCourierHttp, §10.2).
interface CourierHttp
{
    public function postJson(string $host, string $path, array $body, HttpCall $call): CourierResponse;
    public function get(string $host, string $path, array $query, HttpCall $call): CourierResponse;
}
```

- `ShippingRateProvider` **is unchanged** (live quotes, stage COUR-5 §9).
- `ShipmentRequest` (exists) gains the fields a real courier needs: parcels (`count`, `weightGrams`, `size` code), the origin reference (warehouse, office or address id), the payer, `declaredValueMinor`, `options` (open-before-payment, SMS), recipient e-mail. It loses nothing (§6.6 of the shipping doc already foresaw this).
- `PickupPoint` (exists) gains `kind` (`office|locker`), `code`, `postcode`, `latitude`/`longitude`, `courierSettlementRef` (Speedy `siteId`, Econt `city.id`) and `features` (card/cash COD, open-before-payment allowed). Already proposed in shipping §6.6 item 6.
- `CourierCredentials` is a value object built in `app/` from the vault at call time, **never** logged, never in an exception message (its `__toString` / `__debugInfo` hide every field).
- **The registry:** each courier package registers one `CarrierRegistration` (code, name, capabilities) in its service provider. Registration means *installed*, not *enabled*. **Enabled** is `couriers.<code>.enabled` in site settings (default **off**). `ShippingProviderResolver` treats an installed-but-disabled courier exactly as unknown (`not_configured`), so a disabled courier is unreachable from every path.

### 2.3 Core vs adapter

| Concern | Core (app + Shipping + Shipments) | Adapter (courier package) |
|---|---|---|
| Points cache | tables, sync job, diff, deactivation, circuit breaker, admin report | fetch and map one courier's list |
| Settlement mapping | the national backbone, the join rules, the ambiguity report | the courier's settlement ids and postcodes |
| Checkout picker | endpoints, list UI, dialog, CSP / Permissions-Policy, `postMessage` gate, server validation | map URL builder, map payload parser (`parseMapMessage(array): ?string` → external id or null), map origin |
| Shipments | aggregate, idempotency, locks, states, bulk, label storage, order effects, permissions, audit | request mapping, response mapping, error mapping to closed codes, label bytes |
| Status | event store, de-duplication, mapping to `ShipmentStatus`, scheduling, webhook endpoint | event mapping table, webhook signature verification |
| Security | HTTP allowlist, timeouts, retries, logging, secrets vault | declares its hosts per environment |

---

## 3. Pickup points and settlements

### 3.1 Tables (Shipping package; names short on purpose, rule 5)

**`shipping_pickup_points`** — one row per courier point, never hard-deleted (a point that disappears is deactivated: orders and shipments name it by reference, and the admin must still read what it was).

| Column | Type | Note |
|---|---|---|
| `id` | bigint PK | |
| `carrier_code` | varchar(32) | `ShippingCode` charset (`boxnow`, `econt`, `speedy`) |
| `external_ref` | varchar(64) | **the identifier the courier's shipment API takes** (§3.2 table) |
| `external_id` | varchar(64) NULL | the courier's internal id when it differs from the reference (Econt `id` vs `code`) |
| `kind` | varchar(10) | `office` \| `locker`, CHECK |
| `courier_type` | varchar(16) | raw: Speedy `OFFICE`/`APT`, Econt `office`/`aps`/`mps` (verify field), BOX NOW `apm` |
| `name` | varchar(255) | |
| `settlement_id` | FK NULL → `shipping_settlements` | NULL = not mapped (reported, still listed under the courier's own settlement name) |
| `settlement_name` | varchar(120) | as the courier spells it (display + fallback) |
| `postcode` | varchar(12) NULL | |
| `address_line` | varchar(255) | |
| `latitude`, `longitude` | decimal(9,6) NULL | |
| `features` | json NULL | e.g. `{"cod_cash":true,"cod_card":false,"obpd":true,"max_weight_g":…}` |
| `opening_hours` | json NULL | display only |
| `is_active` | bool | |
| `first_seen_at`, `synced_at`, `deactivated_at` | timestamps | |

Unique `spp_carrier_ref_uq (carrier_code, external_ref)`. Index `spp_lookup_idx (carrier_code, kind, is_active, settlement_id)`.

**`shipping_settlements`** — the courier-neutral list the customer searches.

| Column | Note |
|---|---|
| `id`, `country_code` (2), `name` (120), `name_key` (120, `BgPostcodes::normalise()`: lower case, prefix-free, Latin) | |
| `region_code` (8) | GeoNames admin1 (`SOF`, `PDV`, …), the region names from `App\Support\BgRegions` |
| `postcodes` | json list (Sofia has many) |
| `speedy_site_id`, `econt_city_id` | bigint NULL each: the courier's settlement id when matched |
| `source` | `postcodes` \| `courier` (a courier settlement that matched nothing becomes its own row, flagged) |

Unique `ss_identity_uq (country_code, region_code, name_key)`, plus a split rule (§3.3).

**`courier_sync_runs`** (app): carrier, started/finished, outcome (`ok|partial|failed|refused_shrink`), counts (seen, new, changed, deactivated, unmapped), error code. It is the admin's sync report and the needs-attention source. No personal data.

**Size (I, to be measured in COUR-1):** low thousands of points per courier (offices plus lockers in Bulgaria), so under ~10,000 rows and a few MB in all. Settlements: ~5,000 rows (4,359 postcodes, grouped). The checkout's queries are indexed lookups of a few hundred rows at most.

### 3.2 What `pickup_point_reference` holds, per courier

| Courier | Reference = | Why | Kind from |
|---|---|---|---|
| BOX NOW | locker id (`boxnowLockerId`; the locker list's id field) | `destination.locationId` in `delivery-requests` | always `locker` |
| Econt | office **code** (`code`) | `receiverOfficeCode` in `LabelService` (D). The office locator returns `{id, code, name, address}` (D). | the office's type field: `aps`/`mps` → `locker`, else `office` (verify the field name in `getOffices`) |
| Speedy | office **id** | `recipient.pickupOfficeId` (D) | `type`: `APT` → `locker`, `OFFICE` → `office` (D: `location/office` filters `officeType` `["OFFICE"]` / `["APT"]`, `api_examples.php`) |

**Decision (closes O7 of shipping §9.1.11):** `shipping_methods.carrier_code` becomes **"the integrated courier of this method"**, allowed on **every** kind, and still required for `CARRIER`. When it is set and the courier is enabled:
- the checkout shows the picker for that method's pickup kinds;
- the order's `carrier_code` is **the method's** code, written by the server; a client value is ignored for an integrated method;
- `pickup_point_reference` is required.

A method with no `carrier_code`, or whose courier is disabled, behaves **exactly as today**: free text, `pickup_point_address`. The admin method form gets a Select «Интеграция с куриер» listing enabled couriers only, empty by default. The free-text `courier` (the group name) stays: it is display. **Existing-test impact:** the tests that assert `carrierCodeNotAllowed` for FLAT / FREE / PER_CLASS change expectation. They are listed in COUR-2's report, never adjusted silently.

### 3.3 Settlement mapping

The owner's plugin joined a national postcode file with the couriers' lists and collapsed Sofia to 1000. Its weak point was matching by name + postcode only. The rules here:

1. **Backbone:** `BgPostcodes` rows grouped by `(region_code, name_key)`, one settlement each, with all its postcodes. "Град София" with dozens of postcodes is one row (the plugin's collapse, done generally).
2. **Speedy sites** (`location/site` for country 100; verify the path and its `postCode`, `region`, `municipality` fields) and **Econt cities** (`getCities` for `BGR`: `id`, `name`, `postCode`, `regionName`; D for the service, verify the fields) are matched in this order:
   - (a) the courier's postcode is in the row's postcodes **and** `name_key` equals → match;
   - (b) else, `name_key` and region equal, and exactly one row → match;
   - (c) else **no match**: a `source = courier` row is created and reported.
   **Never fuzzy, never by name alone across regions.**
3. **Split rule:** if one backbone row matches **two different** Speedy site ids (or two Econt city ids), it really is two settlements that share a name in one region. The row is split by postcode and the split is reported.
4. **BOX NOW lockers** carry a postcode and a city name (verify in `apms_bg-BG.json`) and are mapped to a settlement with the same rules (a), (b). Unmapped lockers are still selectable under their own city name.
5. Points are mapped to settlements through the courier's own settlement id (Speedy `siteId`, Econt `city.id`), not through their address text.

The checkout's settlement search shows `Name (обл. X)` whenever two rows share a name, so the customer can tell them apart. The admin sync report lists unmapped and split rows. **I:** this has no effect on zone matching (§4 of the shipping doc), which still uses the settlement **name** through `SettlementNameNormalizer`.

### 3.4 Sync

- **Command** `couriers:sync {carrier?} {--settlements}`. It is scheduled **nightly at 03:40** (`routes/console.php`, next to the existing 02:10–03:20 jobs), `withoutOverlapping()`, **only for enabled couriers**: a disabled courier is not scheduled at all. Admin «Обнови сега» dispatches the same job for one courier (permission `shipping_manage`, at most once per 5 minutes per courier).
- **Steps per courier:**
  1. Fetch everything through `CourierHttp` (BOX NOW: the public locker JSON, no credentials; Econt: `getOffices` with `countryCode: BGR`, **no credentials** (P: the owner's plugin calls it so on production; verify against the docs); Speedy: `location/office` with `countryId: 100` (D: it also filters `siteId`, `name`, `officeType`, `officeFeatures`; `https://services.speedy.bg/api/api_examples.php`), credentials). A response over the size cap (§10.2) is refused.
  2. Validate each item into a `PickupPoint`. A malformed item is skipped and counted, and never stops the run.
  3. **Circuit breaker:** if the valid count is under **80 %** of the currently active count, the run is `refused_shrink`. Nothing is deactivated, and it is reported. A courier that returns a truncated or empty list must never empty the checkout.
  4. Upsert by `(carrier_code, external_ref)`, in chunks of 500, in short transactions. Rows not seen are deactivated (`is_active = 0`, `deactivated_at`).
  5. Record the run; purge the cache tags of the public read endpoints (§4.3).
- **Failure:** keep the last good data (the table is only changed by a successful run). After **2 consecutive failed nights**, or the last success being older than **48 h**, the courier appears in «Нуждае се от внимание» (`CourierSyncStaleSource`): one row per courier, not one per night. The checkout keeps working on the old list. An office closed in the meantime is caught when the waybill is created (§6.4).
- **Settlements** are rebuilt with `--settlements`, weekly (Sunday 04:00) and on the first enable. They change rarely.

### 3.5 What the sync never does

It never deletes a point or a settlement row. It never calls a courier from a web request. It never writes a file per request (the owner's plugin's `csl_cache_city` AJAX writer). It never stores credentials in the run record.

---

## 4. Checkout

### 4.1 Fit with the existing method model (no twin methods)

The courier is the method's `carrier_code` (§3.2). Where it goes (address / office / locker) is still the method's scope and the customer's kind choice (5g, `destination_scope`, `pickup_point_kind`). The free-from threshold and its kinds are unchanged. **One method «Еконт» with scope `any` serves address, office and locker.** The picker appears only for the pickup kinds of a method whose courier is integrated and enabled.

The quote response gains, per method, `integration: {carrier: "econt", map: true|false} | null`. It is additive, and the `shipping.quotes` filter may not change it (`changed_field`, as for the other row facts).

### 4.2 The picker (UX)

```
Доставка:  (•) Еконт   ( ) Speedy   ( ) BOX NOW
Къде:      [ До офис ▾ ]                        ← the existing kind dropdown (C1b)

Населено място  [ Плов|                    ]    ← combobox, settlements with points of THIS courier and kind
                  Пловдив (обл. Пловдив)
                  Пловдивци (обл. Смолян)

Офис            [ Търси по име или адрес   ]    ← filter box over the list below
                ( ) Пловдив Тракия — ул. …       ← radio list (≤ 8 visible, scrolls), or a native <select>
                ( ) Пловдив Център — бул. …         under 30 points
                [ Избери от картата ]            ← only when the courier's map is enabled
Избрано: Еконт офис «Пловдив Тракия», ул. …     ← aria-live summary
```

- **Settlement first** (the owner's current flow).
  - The combobox searches `name_key` by prefix (Cyrillic or Latin input, through the same `normalise()`). It returns 10 results, and only settlements that have an **active** point of the chosen courier **and** kind (Q5, decided).
  - When a street address was typed earlier, its city preselects the settlement if it matches exactly one row.
- **The list is the primary control:** fully keyboard- and screen-reader-usable, with the filter box narrowing it live. The map is an optional accelerator, never the only way.
- **Phone:** one column; the list is a native `<select>` on narrow screens if the count is ≤ 30 (the OS picker is the best phone UI), and the radio list with the filter box otherwise.
- **Choosing a point re-quotes** with the point's settlement (already required: "quote again after the customer chooses a point", shipping §6.8), because the settlement can move the zone and the price. The existing changed-price confirmation (C1b rule A) applies.
- **Without an integration** (method without `carrier_code`, or the courier disabled): the existing free-text field «Офис или автомат» exactly as today.

#### Предварително попълнено населено място (COUR-2a.5)

The picker needs a **resolved settlement** (one of our `shipping_settlements` ids). Only choosing a suggestion made one, so a place that was already in the field as TEXT (a saved address, the browser's autofill, a restored page) showed no offices, and the customer had to "delete one letter" to wake the search. Found by the owner on the dev site, 2026-11-27.

**The rule (one function, `ensurePlaceResolved` in `storefront-checkout.js`):** whenever the list picker is needed (an integrated courier's office or locker is chosen) and the place field has text but no resolved settlement, resolve it **once** through the settlements endpoint the field already uses (`kind` + `carrier` + `q=<the text>`; no new endpoint, no new parameter).

- **Match.** The name must be the same place name (the same comparison key as `BgPostcodes::normalise()`: case, a leading «гр.» / «с.», Bulgarian transliteration, so «гр. Харманли» and «Harmanli» are one place). A single place with that name is a confident match, also when the saved postcode is missing. When several places carry the name, the **postcode** decides, then the **region** («обл. Хасково»). Still more than one: **no guess**.
- **One confident match** is chosen as if the customer had chosen it: the hidden settlement id is set (`data-settlement-id` on the field), the text, the postcode and the region the form already holds are **kept** (an empty postcode or region is filled from the place, never overwritten), the real quote runs once, then the offices show. The place's region and postcode are shown under the field («обл. Хасково, 6450»), also for an office or a locker, where the postcode field itself is not shown.
- **Several or none:** nothing is chosen; the suggestion list opens for the typed text and one hint stands under the field and in the office area: «Изберете населеното място от списъка, за да видите офисите.»
- **Never twice.** A place that is chosen or resolved is not resolved again; the same (text, postcode, method) is not tried again. Editing the text drops the resolved place and its offices at once (`sync`).
- **The triggers, one code path:** (1) the destination changing (page load with a courier and type already chosen, the customer switching courier or type: `toggleDestination`); (2) a saved street address filling the form (`placeTextSet`); (3) a `change` event of the field (browser autofill, a text left behind); (4) the page shown again from the history (`pageshow`). A prefilled city is resolved on load. The failures of the rule are the failures of the field: a failing endpoint leaves the plain text field.
- **Postcode.** For a delivery to an address the postcode is **required** (marked, checked in the script and on the server; Bulgaria: four digits, any other country: non-empty, no format invented). An office or a locker is not asked for it and is sent without it: its postcode is the point's own place (the order's pick-up snapshot). A saved street address without a postcode opens for editing, never goes out as its id, and the server refuses it with the same error.
- **Not done:** the saved city is **not** rendered into the page by the server. `/checkout` is a cookie-free shell (no session, `private, no-store`); who is signed in and the saved addresses reach the page only through `GET /api/account/me` and `GET /api/addresses`. Making the field independent of script timing is done by the rule above (it runs on the state, whenever the values are there), not by rendering personal data into the shell.

#### COUR-2a.6: the courier's code, an honest empty answer, two-word places

- **An office or locker destination carries the courier's CODE.** For a method with an integration the order stores `econt` / `speedy` / `boxnow`; a plain courier name (no integration) is stored as typed, no code is invented. ONE mapping: `CourierDirectory::canonicalCode()` (the code, or the display name in bg or en, compared by `nameKey()`: case and spacing ignored). `GET /api/addresses` also answers the code for an old stored row. The migration `2026_11_29_000001` converted stored display names.
- **An empty settlements answer says why.** `GET /api/shipping/settlements`, only when `data` is empty, adds `meta.place_exists` (the text IS a known settlement: its exact name or one of its postcodes, whatever the courier and kind; a prefix is not a place yet) and, for a courier + kind search, `meta.other_kinds` (the kinds the courier does offer there). No extra query for a non-empty answer; `data` keeps its shape. The page says: «В Харманли няма автомати на Еконт. Изберете офис или друго населено място.» / «Еконт няма офиси и автомати в Харманли. Изберете друг куриер или друго населено място.» / (place not found) the old text; in the field and, after an automatic resolve, in the office area.
- **Two-word and hyphenated places.** The key is one function on both sides: `BgPostcodes::normalise()` and the script's `placeKey()` (a PHP test feeds the same texts to both). Found and fixed: a leading no-break space before «гр.» left the server key as `grstarazagora` (PHP's `trim()` keeps U+00A0 and the prefix test then missed); every kind of space is now one space before the trim. No stored `name_key` changes.

#### CHK-PP-2 / CHK-PP-3: the address book and the place field

- **The book holds street addresses only.** An office or a locker is never saved to an account: checkout does not write it, `POST` / `PUT /api/addresses` refuse `pickup_point` (422 on `delivery_type`), and a checkout that sends the `address_id` of an old pick-up row is a 422 on `address_id`. There is no preferred or remembered point. The old pick-up rows of accounts were removed once by a one-off command that is gone now (VAL-4d.2). The place seeding of COUR-2a.7 is removed.
- **The default.** A street address saved by checkout becomes the default only when the account has no default street address; it never replaces one.
- **The place is resolved on load** (the rule above), and **nothing is preselected**: no courier, no kind, no office or locker.
- **Unlinked BOX NOW lockers** (a point with no `settlement_id`) are merged into their settlement in the read layer (`PickupPointLists::unlinkedAssignment()`) when the name, or the postcode, decides it; otherwise they stay in their own group. Stored rows are not changed.
- **The place field's states:** the list of suggestions; «choose from the list» when several places or none match; the honest empty answer (COUR-2a.6); a typed place («I cannot find my place», or the list failed to load) with «Search from the list» to go back. Each link shows only when pressing it does something.

### 4.3 Read endpoints (public, sessionless, cacheable)

- `GET /api/shipping/settlements?carrier=econt&kind=office&q=плов` returns at most 10 `{id, name, region}`.
- `GET /api/shipping/pickup-points?carrier=econt&kind=office&settlement=123` returns `{ref, name, address, kind, lat, lng}` for the active points.
- `GET /api/shipping/pickup-points/{carrier}/{ref}` returns one point. The map path uses it when the map returns a point outside the loaded settlement.

They carry no cart and no identity, so they are **the same for every visitor**. They are served `public, max-age=300`, tagged `pickup-points:<carrier>` and purged by the sync (the existing tag purge, `storefront-cache-contract.md`). A disabled courier answers 404 for all three. There is a named limiter `pickup-points` (60/min per IP) in `App\Http\ApiRateLimits`. `q` is 1–40 characters of plain text.

### 4.4 The map dialog

- **Nothing third-party loads before the click.** The button is rendered only when the courier's map is enabled (a per-courier setting, default on once the courier is enabled; for Speedy only if COUR-2b's v2 check passes, Q1). On click, a `<dialog>` is opened and **only then** is the `<iframe>` created with `src` = the adapter's map URL:

  | Courier | Map URL (D unless marked) | Parameters |
  |---|---|---|
  | BOX NOW | `https://map.boxnow.gr/iframe.html` | `partnerId` (required by the global widget doc), `countryCode=bg`, `language=bg`, `gps=yes`, `autoselect=no`, `zip=<settlement postcode>` |
  | Econt | `https://officelocator.econt.com/` (staging `staging.officelocator.econt.com`) — **or the shop's «custom Econt URL»** (verify) | `shopUrl` (our site URL), `officeType` = `office` or `aps` (verify `mps`), `city`, `lang=bg` |
  | Speedy, **first choice (Q1)** | widget **v2**: `https://services.speedy.bg/office_locator_widget_v2/office_locator.php` (demo `…/office_locator_widget_v2/demo.html`) | `lang`, `showAddressForm`, `showOfficesList`, `selectOfficeButtonCaption`. **COUR-2b verifies in a real browser:** it loads over https inside an https page (no redirect to `http://`), how it returns the chosen office, the sending origin, and whether lockers (APT) can be filtered |
  | Speedy, alternative | widget v3: `https://services.speedy.bg/office_locator_widget_v3/` | not used while its URL redirects to plain `http://` (an https checkout would block it as mixed content); parameters unknown (Q-SP1) |

  **If v2 fails the check, Speedy stays list-only** (the button is not rendered) until Speedy answers Q-SP1. No own map is built (Q1, decided).

- **Layout:**
  - **Phone (< 640 px):** full screen (`100vw × 100dvh`), a 56 px header with the title («Избери офис на Еконт») and a 44 px «Затвори» button.
  - **Desktop:** 90vw × 80vh, at most 1100 × 760.
  - **Behaviour:** `iframe title` set; Esc and the close button return focus to «Избери от картата»; the page behind is `inert`.
- **The choice coming back:** one `message` listener, installed when the dialog opens and removed when it closes.
  1. Accept a message only if `event.source === iframe.contentWindow` **and** `event.origin` is exactly the adapter's declared map origin; otherwise ignore it silently.
  2. The courier's parser extracts **only the external reference** from the payload. BOX NOW: `boxnowLockerId` (**P**: the map's `postMessage` carries `boxnowLockerId` and `boxnowCountry`, which the plugin's listener reads; the public doc names the id only for the legacy v5 callback, so verify against the docs). Econt: `event.data.office.code` (D). Speedy: as found by COUR-2b's v2 check. The parser rejects anything that is not a short `[A-Za-z0-9_-]` string.
  3. **The name and address in the message are never used.** The page finds the reference in the loaded list, or asks `GET /pickup-points/{carrier}/{ref}`. Found and active: it selects it in the list (switching the settlement if needed), closes the dialog, announces it in the live region and re-quotes. Not found: the dialog stays open with «Тази точка не е налична за доставка. Изберете друга.».
  4. BOX NOW's close message `boxnowClose` closes the dialog (**P**: sent on close and handled by the plugin's listener; verify against the docs).
- **Failure:** if the iframe does not load in 10 s, or the courier sends nothing, the list still works. The dialog says «Картата не се зареди. Изберете от списъка.».

#### Verified contracts, as built (COUR-2b, 4 December 2026)

Where this differs from the plan above or from §4.6, this is what was built.

| Courier | Map URL | Query parameters | Exact origin | Selection message | Our reference |
|---|---|---|---|---|---|
| BOX NOW | `https://map.boxnow.gr/iframe.html` | `countryCode=bg`, `language=bg`; with a postcode `gps=no` and `zip=<postcode>`, without one `gps=yes`; `partnerId` only when the merchant has one | `https://map.boxnow.gr` | `{boxnowLockerId, boxnowCountry, …}` when a locker is tapped; `{boxnowClose}` closes the dialog | `boxnowLockerId` |
| Econt | `https://officelocator.econt.com/` | `shopUrl` (our site URL), `lang=bg`, `officeType` = `aps` (locker) or `office`, `city` when the place is known | `https://officelocator.econt.com` | `{office: {code, …}}` after «Избери офис» | `office.code` |
| Speedy | `https://services.speedy.bg/office_locator_widget_v3/office_locator.php` | `lang=bg`, `showAddressForm=0`, `showOfficesList=1`, `officeType` = `APT` (locker) or `OFFICE`, `siteID` (Speedy's id of the place) when known, `selectOfficeButtonCaption` | `https://services.speedy.bg` | the office object, posted by that button in a marker's window | the numeric `id` |

- **Speedy uses widget v3, not v2:** v3 filters by `officeType` (office / locker) and opens at `siteID`; v2 does neither.
- **BOX NOW never gets `autoselect=no`:** with it the iframe widget shows its own buttons and posts no selection.
- **Econt needs only `shopUrl`** to offer the choice (it is what makes the «Избери офис» button appear); no partner id or credential goes into the map URL.
- **The reference** is accepted only as `[A-Za-z0-9_-]`, 1 to 64 characters, or a positive whole number, only from the open iframe and only from the exact origin. Nothing else in the message is used; our own server says whether we have such a point (`GET /api/shipping/pickup-points/{carrier}/{ref}?kind=`).
- **Headers, on the checkout page only** and only for the couriers whose map is on: `frame-src` gets their origins, and the Permissions-Policy becomes `geolocation=(self "https://map.boxnow.gr" "https://officelocator.econt.com" "https://services.speedy.bg")` (the enabled ones). Every other page keeps `geolocation=()`.

### 4.5 What the order stores, and the server check at placement

The request for an integrated method carries `shipping_method_id`, the handle, `delivery_type=pickup_point` and **`pickup_point_reference`**. `pickup_point_name`, `pickup_point_address`, `pickup_point_kind`, `settlement` and `carrier_code` are **prohibited** for it: a value is refused (422), never trusted. This is the flip foreseen in shipping §9.3.7.

**`RecordDerivedPickupPointSource`** replaces `ClientClaimedPickupKindSource` (one binding in `AppServiceProvider.php:39`). It runs once, before the transaction (step 0, as today), and loads the point by `(method.carrier_code, reference)`. It refuses:

| Reason (422) | When |
|---|---|
| `pickup_point_unknown` | no such point for this courier |
| `pickup_point_inactive` | deactivated by a sync |
| `pickup_point_kind_not_served` | the point's kind is not a kind the method serves (`servesKind`) |
| `pickup_point_courier_disabled` | the courier was switched off since the quote |

The point supplies `kind`, `name`, `address_line` → `pickup_point_address`, and `settlement_name` → `settlement`, and the order snapshots them (shipping §9.1.6: the order still reads correctly after the courier renames or closes the office). The quote hash binds the kind, as today. A derived kind that differs from the quoted one gives `shipping_price_changed` / `shipping_quote_expired`, unchanged. **No courier is called at placement** (a local read only). A saved pickup address is re-validated the same way; a historical one that no longer resolves is offered for re-selection, not placed.

### 4.6 CSP and Permissions-Policy (checkout only)

- `CspSources` gains `allowOn(string $scope, string $directive, string $origin)` and `policy(?string $scope = null)`. `SecurityHeaders` passes the scope `checkout` on `storefront.checkout` only.
- At boot, each **enabled** courier package adds its map origin to `frame-src` in scope `checkout` (BOX NOW `https://map.boxnow.gr`, Econt `https://officelocator.econt.com` or the custom origin, Speedy `https://services.speedy.bg`). The enabled flags are read from the settings cache that boot already uses (I: verify that no extra query per request is added; the cache contract test pins it).
- **Permissions-Policy on the checkout:** `geolocation=(self "<each enabled map origin>")`, everything else unchanged. Every other storefront page keeps `geolocation=()`.
- The CSP stays report-only; the `frame-src` entries are there for the day it is enforced.
- **Cache:** the checkout is `private, no-store`, so a per-route header is safe. The headers depend only on settings, never on the visitor.

### 4.7 Accessibility checklist

The settlement combobox follows the ARIA combobox pattern (as the checkout's region field does). The list is radio buttons with visible labels. The map button names the courier. The dialog traps focus and restores it. The chosen point is announced (`aria-live=polite`). Error messages are tied to the field (`aria-describedby`, the existing `sf-field-error`). Targets are ≥ 44 px. Nothing depends on the map.

---

## 5. Admin: «Куриери» settings page

One page (permission `settings_manage`), one section per installed courier:
- **Enable:** «Включен», default off.
- **Environment:** «Среда» test / production.
- **Credentials:** write-only (§10.1).
- **Map:** «Карта в касата» on / off.
- **Courier-specific fields:**
  - BOX NOW: partner id (the map), client id / secret (the API).
  - Econt: user / password (the API), the custom office-locator URL.
  - Speedy: user / password, client id (sender).
- **«Провери връзката»:** one harmless authenticated call (BOX NOW `auth-sessions`; Econt a nomenclature call with auth; Speedy a client call; verify which). It shows OK or the sanitised error code, never the response body.
- **Sync:** the last sync run, «Обнови сега», and the unmapped-settlements report.
- **Sender profile** (used by waybills, §6/§7): name, phone, e-mail, and per courier the default origin (BOX NOW warehouse from `GET origins`; Econt sender office code or address; Speedy drop-off office or the contract's pickup address).
- **Defaults:**
  - label format: **A4 by default** for every courier (Q7: an office Brother printer; Econt and Speedy labels take half an A4 sheet). A6 as the alternative; Speedy also `A4_4xA6` (four labels on one A4 sheet), never the default; BOX NOW the formats it offers (verify, Q-BN5);
  - default parcel size and weight rule;
  - who pays the courier;
  - open-before-payment;
  - SMS;
  - «Маркирай като изпратена при създаване», **default off** (Q2, §6.4).

Switching a courier **off** stops its schedule, hides its picker (methods fall back to free text), and removes its CSP and Permissions-Policy entries. It keeps its points, shipments and history.

---

**Layout (COUR-UI-1).** One courier at a time: a row of tabs (one per installed courier, with a state dot) and ONE card for the selected one (`?courier=<code>`; none or an unknown code is the first courier). The form holds only that courier's state (`data.<code>.…`) and the card's «Запази» saves only that courier (its keys, its journal lines, its validation); there is no page-wide save. Switching with unsaved changes asks first. The card has the courier's name and a state badge («Изключен»; «Включен»; «Липсват данни» = on, but a required field of the ACTIVE environment is empty: `CourierField::$required`, false for BOX NOW's partner id), then the sections «Общи», «Настройки» (the courier's options), «Производствена среда» and «Тестова среда» (closed, with «Активна» and «Попълнено» / «Липсват данни» in their headers; a section holding a validation error opens). Explanations are info icons (admin-ui-standard.md); only an unreadable stored secret keeps a visible warning. A later «Подател и склад» section goes into the same card.

## 6. Shipments domain (`packages/EasyCo/Shipments`)

### 6.1 Tables

**`shipments`**

| Column | Note |
|---|---|
| `id` | ULID (string 26) |
| `order_id` | varchar(40), the order's id, **no FK into another package's table** (rule 9; the app layer guards existence) |
| `carrier_code` | varchar(32) |
| `attempt` | smallint ≥ 1 |
| `reference` | varchar(64): `"<orderId>-<attempt>"` (the existing `ShipmentRequest` reference; changed from `#` on 2026-12-01: BOX NOW takes it in a URL path) |
| `state` | `requesting` \| `created` \| `cancel_requested` \| `cancelled` \| `failed` \| `unknown` (§6.3) |
| `carrier_status` | `pending` \| `in_transit` \| `at_point` \| `delivered` \| `returning` \| `returned` \| `lost` \| null (§8) |
| `external_id` | varchar(64) NULL: BOX NOW delivery-request id, Econt `shipmentNumber`, Speedy shipment id |
| `tracking_number` | varchar(64) NULL |
| `service_code` | varchar(64) NULL |
| `destination_kind` | `address` \| `office` \| `locker` |
| `destination_ref` | varchar(64) NULL: the pickup reference at creation (may differ from the order's after an admin change, §6.4) |
| `origin_ref` | varchar(64) NULL: warehouse / office / address id |
| `cod_minor` | bigint NULL (null = prepaid) |
| `currency` | char(3) |
| `declared_value_minor` | bigint NULL |
| `weight_grams` | int |
| `parcel_count` | smallint |
| `payer` | `sender` \| `recipient` \| `third_party` |
| `options` | json: size codes, open-before-payment, SMS. No personal data. |
| `label_path` | varchar(255) NULL: on the **private** disk, never public |
| `created_by` | staff id NULL (NULL = a bulk job or a future automatic rule; none is built, Q3) |
| `cancelled_by` | staff id NULL |
| `request_snapshot`, `response_snapshot` | json NULL, redacted (§10.4), pruned (§11) |
| `error_code` | varchar(64) NULL: a closed list per adapter (`invalid_point`, `auth_failed`, `timeout`, `rejected`, …) |
| `error_at` | timestamp NULL |
| `created_at`, `updated_at`, `cancelled_at` | |

Unique `shp_order_attempt_uq (order_id, attempt)`; unique `shp_carrier_ext_uq (carrier_code, external_id)`; index `shp_open_idx (carrier_code, state, carrier_status)`.

**`shipment_parcels`:** `id`, `shipment_id` FK (cascade on the aggregate's own table, inside the package), `seq`, `external_parcel_id`, `tracking_number`, `size_code`, `weight_grams`, `carrier_status`, `last_event_at`. Unique `(shipment_id, seq)`.

**`shipment_events`** (append-only):
- columns: `id`, `shipment_id`, `parcel_id` NULL, `source` (`webhook|poll|staff|system`), `carrier_event` (varchar 64, raw code), `mapped_status`, `occurred_at`, `received_at`, `dedupe_key` (varchar 128), `cod_collected_minor` NULL (for R4b), `detail` (varchar 255, no personal data);
- unique `shpe_dedupe_uq (dedupe_key)`.

Historical identity (rule 4): a shipment is never deleted. A cancelled one stays as history and a new attempt is a new row.

### 6.2 The aggregate (sketch)

`Shipment::request(orderId, attempt, carrier, spec)` → `requesting`.
- `markCreated(externalId, tracking, parcels)` → `created`.
- `markFailed(code)` → `failed` (nothing was created at the courier; safe to try again with attempt + 1).
- `markUnknown(code)` → `unknown` (we cannot tell; §6.3).
- `requestCancel()` → `cancel_requested`, then `markCancelled()`.
- `recordCarrierEvent(event)` moves `carrier_status` forward only (§8.2).

Every transition validates the source state and **refuses rather than normalises**, as `Order` does.

### 6.3 Idempotency, locking, and the unknown outcome

1. **Lock:** `Cache::lock("shipment:order:<id>", 30)`; a second click while held gets «Пратката се създава…».
2. **Short DB transaction:**
   - if a shipment in `requesting | created | unknown | cancel_requested` exists for the order, **return it and stop**. A double click, a retry or a bulk re-run never creates a second waybill;
   - else insert attempt = max + 1 in `requesting` (the unique index is the last net);
   - commit.
3. **Outside any transaction** (shipping §6.3 / orchestration rule), call `ShipmentGateway::create()`. Our reference goes where the courier takes one: BOX NOW `orderNumber`, Speedy `ref1`, Econt a client reference field (verify).
4. Record the result:
   - **success** → `created` (+ parcels, tracking, label fetched and stored, §6.5);
   - **a definite refusal** (4xx with a validation error, or an auth failure before sending) → `failed` with the code;
   - **anything ambiguous** (timeout after sending, 5xx, a connection drop) → **`unknown`**.
5. **`unknown` is never retried automatically.** It appears in «Нуждае се от внимание» («Неизвестен резултат при създаване на пратка»). The staff member checks the courier's own portal (or, where the API offers a lookup by our reference, the button «Провери при куриера» does it) and resolves it in one of two ways:
   - «Създадена е» (types the waybill number; we fetch the label);
   - «Не е създадена» (→ `failed`, a new attempt allowed).

   This replaces shipping §6.4's "refuse to run" for couriers without an idempotency key. It has the same safety: no automatic double creation, ever. **§6.4 is amended in COUR-3** (flag, §1 row 11).

A new attempt after `cancelled` or `failed` is a **deliberate** staff action, never automatic.

### 6.4 The order-page block: one click, and what is editable before creation

There is **no «Създай пратка» dialog.** The order page gets one block per integrated courier (the order's method's `carrier_code`), modelled on the owner's current one-click flow (screenshots of his shop).

**BOX NOW block, before creation:**

```
BOX NOW
Автомат:  «Пловдив — Тракия» · ул. … · ID 4711          (read-only)
Склад:    «Основен склад»                               (read-only)
[ Създай ваучер (Малко) ] [ Създай ваучер (Средно) ] [ Създай ваучер (Голямо) ]
Промени
Поръчка с наложен платеж: винаги 1 товарителница, за да се предотвратят дублирани заявки за плащане.   ← COD orders only
```

- **The three buttons** = BOX NOW compartment size 1 / 2 / 3 (60×45×8 / 17 / 36 cm). **One click creates the voucher** with that size and the defaults of the table below (weight, COD). Each click goes through §6.3: lock, the attempt row before the call, `unknown` never retried.
- **«Промени»** (a small link) opens the editable fields of the table below. The read-only lines show the result.
- **A cash-on-delivery order always has exactly one voucher:** there is no parcel-count field, and the block shows the shop's own sentence above. **A prepaid order** may have 1–10 parcels (set in «Промени»).

**After creation:**
- The three size buttons are **disabled** (greyed).
- A **green button showing the voucher number** opens the stored label (§6.5). It IS the print button; there is no separate «Печат». With several parcels: one green button per parcel, plus «Печат на всички» (the merged PDF).
- A **red «Анулирай ваучера»** asks for confirmation («Анулирането при BOX NOW не може да се върне») and then runs the cancel.
- **Q2 off (the default):** a button «Маркирай като изпратена» → `OrderStatusChanger::ship()` with its existing rules.
- **Q2 on** («Маркирай като изпратена при създаване» on for the courier): each size button creates the voucher **and** then marks the order shipped, **only if the creation succeeded** (`created`). A `failed` or `unknown` attempt never moves the order.

**After cancel:** the number leaves the order (§6.6), the size buttons are enabled again (a new click is a new attempt, attempt + 1), and the order history keeps who cancelled and when.

**Econt / Speedy block (COUR-4):** one button «Създай товарителница», with the weight and the parcel count shown above it (editable through «Промени»), and the same after-creation pattern: the green number = the label, the red cancel, «Маркирай като изпратена» while Q2 is off.

**What «Промени» edits, and the defaults a click uses:**

| Field | Default | Rule |
|---|---|---|
| Point (office / locker) | the order's | changeable with the same picker (list + map) as the checkout; the server check of §4.5 runs again. The new point goes to the shipment's `destination_ref`, and the order's delivery is revised through `Order::reviseDelivery()` (the existing operation, so name / address / kind follow the record). **V: `reviseDelivery()` is allowed only while `placed` or `confirmed`** (`Order::assertEditable()`); on a later status the point is read-only in «Промени» |
| Origin | courier default | BOX NOW: a warehouse from `GET origins`; Econt / Speedy: the sender office or address |
| Parcel count | 1 | prepaid: 1–10; **cash on delivery: always 1, no field** |
| Size | — | BOX NOW: the button pressed (1/2/3); Speedy / Econt: weight only, or dimensions when known |
| Weight | `orders.parcel_weight_grams` (MEAS-1); if null, the courier default rule (BOX NOW plugin: 1 kg + products) | > 0, ≤ the courier's maximum |
| COD amount | the order's **open** amount for a cash-on-delivery order (the pending payment's expected amount); 0 / prepaid otherwise | ≥ 0. A value different from the payment's expected amount needs a confirmation and is written to the order history |
| Declared value | off | ≤ goods value |
| Payer, open-before-payment, SMS | courier defaults | open-before-payment is refused for lockers (Speedy: OBPD not for APT; Econt: `payAfterTest` ignored for APS; D) |

The values set in «Промени» travel with the next click and are stored only in the shipment row that click creates (I: no separate draft record; a point change is the exception, it revises the order at once). After `created`, nothing is edited: the path is to cancel and create again (attempt + 1).

### 6.5 Labels and printing

- **One shipment:** the green number button (§6.4) opens the stored PDF. It is fetched once at creation, in the courier's configured paper format (A4 by default, Q7), and stored on the private disk (`shipments/<yyyy>/<mm>/<id>.pdf`), streamed to staff with `Content-Disposition: inline` and `no-store`.
  - BOX NOW: `GET parcels/{id}/label.pdf`.
  - Speedy: `POST print` with `parcels[{parcel:{id}}]` (the first parcel id is the waybill number) → the response is the PDF bytes (D, `api_examples.php`); `paperSize` `A4|A6|A4_4xA6` (D), `zpl` for A6 per a summary (verify).
  - Econt: `pdfURL` from the response, fetched through the allowlisted client (verify that the PDF host is in Econt's declared hosts).
- **Bulk:** from the orders list, «Създай пратки» for the selected orders. Each order goes through the same service (§6.3) in a queued job, in chunks of 20. The result: «Създадени 18, пропуснати 2 (вече има пратка), грешки 1 (…)». Then «Отпечатай етикети» with one PDF per courier:
  - BOX NOW `labels:search` (merged by the courier);
  - Speedy `print` with many parcels in one request (verify the per-request limit);
  - **Econt has no documented merged print:** one PDF per waybill, opened one after another (Q6, decided; revisit after Q-EC4).
- **Bulk size:** a bulk run uses each courier's default size and weight rule, and the COD rule of §6.4 (one voucher per COD order).
- **Reprint** is always the stored file. If the file is missing, it is fetched again; there is no new creation.

### 6.6 Effects on the order

- On `created`, in one app-layer step after the shipment is saved:
  - `orders.tracking_number` is set to the shipment's tracking number (**its first writer**, see «Who writes the number» below);
  - an `order_events` entry of the existing type `TRACKING_RECORDED` is written (`reason` = «Създадена товарителница BOX NOW № …»);
  - the hook `shipment.created` fires.
- **«Изпратена»:** the button «Маркирай като изпратена» (Q2 off, the default) or the size button itself (Q2 on, success only) runs `OrderStatusChanger::ship()`, so `order.status_changed` → the M3 shipped mail when M3 exists, with the tracking link from `trackingUrl()`.
- On `cancelled`: the tracking number is cleared only if it was this shipment's (**the number leaves the order**), the history gets an entry with who cancelled and when, `shipment.cancelled` fires, and **the order status is not moved back automatically**: staff decide.

**Who writes the number (B3, needs a decision in COUR-3a).** The brief's sketch was a new `Order::recordTracking(string)` on the Order aggregate. What the repo says:
- **V: `Order.php` is not frozen.** CLAUDE.md's «Do not touch» list names only `Product.php`, `Variation.php`, `VariationSignature.php` and the Catalog SIMPLE↔VARIABLE methods; `acc-4-gdpr-design.md` says "Order.php is not frozen". Adding a method needs no special approval under the repo's rules. The architect may still want the owner's yes, because the Order aggregate is history-bearing (rule 4).
- **V: `tracking_number` is not a field of the aggregate.** `packages/EasyCo/Order/src` never mentions it; the column was added by order-editing-design §3 (E6) and only read (admin, account, privacy export). So `Order::recordTracking()` is not a one-line method: it means a new aggregate field, its constructor and repository mapping.
- **V: order-editing-design §3 (E6) already designed the manual entry:** «entered or corrected only while `shipped`», each entry a new `TRACKING_RECORDED` event, the latest one shown. The enum case exists (`app/Enums/OrderEventType.php:70`); no writer does.
- **V: `reviseDelivery()` cannot carry it.** It has no tracking parameter and is refused outside `placed` / `confirmed`; misusing it for tracking would also re-run the delivery-field checks for a fact that is not a delivery change.

| Option | What | Cost |
|---|---|---|
| (a) **`OrderTrackingRecorder` in `app/Services`** — *recommended* | one app-layer writer, the same shape as `OrderNoteRecorder` / `PaymentReceiptRecorder`: in one `DB::transaction`, set `orders.tracking_number` (or clear it on cancel) and append a `TRACKING_RECORDED` event; the only caller besides a future manual-entry action is `ShipmentService` | no Order package change; matches how the column is treated today (outside the aggregate) |
| (b) `Order::recordTracking(?string)` | the field moves into the aggregate, with its own status rule | Order package change (field, constructor, repository), needs the approval above; justified only if the order's tracking rules should live in the domain |

**Status rule to reconcile (flag):** E6 allows tracking **only while `shipped`**, but a voucher is normally created while `confirmed` (Q2 off: «Маркирай като изпратена» comes after). The recorder therefore allows the courier-written number while `placed`, `confirmed` or `shipped`, and refuses it once `delivered`, `cancelled` or `refunded`; the manual E6 entry keeps its «only while `shipped`» rule. This widens E6 for the courier path and is stated here so order-editing-design §3 is updated in COUR-3a, not silently contradicted.

### 6.7 Permissions, audit, hooks

- **Permissions:**
  - create, cancel and print: `order_manage`;
  - courier settings and sync: `settings_manage` / `shipping_manage`;
  - resolving an `unknown`: `order_manage`.
  - No new permission is needed (I; the owner may want a separate «пратки» permission later).
- **Audit:** each create, cancel and resolve writes an activity-journal entry with the shipment id and carrier, never the recipient.
- **Hooks** (rule 10: app layer only, listed in the Hook Reference in the same commit):
  - actions `shipment.created`, `shipment.cancelled`, `shipment.status_changed`, all after commit;
  - filter `shipment.request` (a merchant extension may change the options or COD before sending, under the same closed-contract posture as `shipping.quotes`: it may not change the order, the courier or the destination).

### 6.8 «Нуждае се от внимание» sources

`ShipmentUnknownOutcomeSource` (any `unknown`), `ShipmentStuckSource` (`created` and no carrier event for 5 days; `returning`), `CourierSyncStaleSource` (§3.4).

---

## 7. Courier specifics

### 7.1 BOX NOW (launch)

| Step | API | Notes |
|---|---|---|
| Token | `POST /api/v1/auth-sessions` (`grant_type=client_credentials`, `client_id`, `client_secret`) | Cached in the app cache for `expires_in − 60 s`, under a key holding a hash of the client id. The token is a secret: never logged, never in a snapshot. |
| Warehouses | `GET /api/v1/origins` | Cached for 1 h; shown in the settings page and the order-page block («Склад», §6.4) |
| Create | `POST /api/v1/delivery-requests` | `orderNumber` = our reference, `invoiceValue`, `paymentMode` `cod`\|`prepaid`, `amountToBeCollected`, `allowReturn` (**`true` since COUR-3a.6**, owner decision, §15.16), `origin{contactName, contactNumber, contactEmail, locationId}`, `destination{contactName, contactNumber (E.164), contactEmail, locationId = locker}`, `items[{value, weight, compartmentSize}]`, **one item per parcel** (`compartmentSize` = the size button pressed, §6.4; a COD order sends exactly one item). Response `id` + `parcels[].id`. |
| Label | `GET /api/v1/parcels/{id}/label.pdf`; merged `POST /api/v1/labels:search` | the green number button; «Печат на всички» = the merged call. Paper formats offered: verify (Q-BN5); A4 by default if offered (Q7) |
| Cancel | `POST /api/v1/parcels/{id}:cancel` per parcel | The shipment is `cancelled` when every parcel is cancelled; a partial cancel is `cancel_requested`, shown as such |
| Points | public `https://locationapi-production.boxnow.bg/v1/apms_bg-BG.json` (stage: `locationapi-stage…`) | no credentials |
| Map | §4.4 | `partnerId`; returns `boxnowLockerId`, `boxnowCountry`, close = `boxnowClose` (P) |

- **Hosts:** the API host per environment is verified with BOX NOW (Q-BN1); the brief gives `https://{api host}/api/v1/`.
- **Phone:** already E.164 at the order (libphonenumber is installed, `composer.json:27`; I: verify that the stored order phone is E.164 for every path); a non-mobile number is refused before sending.
- **E-mail:** the order's e-mail is required by BOX NOW's destination.
- **No auto-create (Q3, decided):** the owner creates every voucher by hand, as today. It can be added later as a queued listener of the `order.status_changed` hook calling the same `ShipmentService` (idempotent by §6.3); it is **not built** in any stage here.
- **The UI:** the one-click block of §6.4 (three size buttons, green number, red cancel). **Admin locker change:** «Промени», with the same picker and BOX NOW map.
- **Webhooks:** §8.1.

### 7.2 Econt (after launch, COUR-4)

| Concern | API (D unless marked) |
|---|---|
| Host, auth | `https://ee.econt.com/services/` (docs show `http://`; we use https only, verify), demo `https://demo.econt.com/ee/services/`; HTTP Basic |
| Create | `LabelService.createLabel` `mode=create`; `validate` first is optional (I: run `validate` when «Промени» is saved, `create` on the «Създай товарителница» click). `createLabels` for bulk |
| Fields | sender client + `senderOfficeCode` or sender address; receiver client (name, phone, e-mail); `receiverOfficeCode` or receiver address; `packCount`, `shipmentType`, `weight`, `shipmentDescription`; services `cdAmount`, `cdType`, `cdCurrency` (COD), `declaredValueAmount`, `smsNotification` (boolean in ShippingLabelServices); `paymentSenderMethod` / `paymentReceiverMethod` |
| Open before payment | **`payAfterAccept`** («checked before payment») and **`payAfterTest`** («tested before payment»); `payAfterTest` is ignored for automatic stations (APS) and Econt Drive; the response flags `payAfterAcceptIgnored` |
| Response | `label.shipmentNumber` (= external id and tracking), `pdfURL`, `totalPrice`, `expectedDeliveryDate` |
| Cancel | `deleteLabels` |
| Status | `ShipmentService.getShipmentStatuses` (events, `cdCollectedAmount`) |
| COD payouts | `PaymentReportService` (R4b, §9.2) |
| Points / settlements | `NomenclaturesService.getOffices`, `getCities` |

### 7.3 Speedy (after launch, COUR-4)

| Concern | API |
|---|---|
| Host, auth | `https://api.speedy.bg/v1/`, `userName` + `password` in every JSON body (D). The body is built in the adapter, and the snapshot redactor removes both (§10.4). |
| Create | `POST shipment`: `recipient.pickupOfficeId` or an address; `service.serviceId` (e.g. 505, per settings); `additionalServices.cod{amount, processingType CASH\|POSTAL_MONEY_TRANSFER}`; `declaredValue{amount, fragile}`; `content{parcelsCount, contents, package, totalWeight, parcels[…]}`; `payment{courierServicePayer, declaredValuePayer}`; `ref1` = our reference |
| Open before payment | **`obpd{option OPEN\|TEST, returnShipmentServiceId, returnShipmentPayer}`** (D: `OPEN`, `returnShipmentServiceId: 505`, `returnShipmentPayer SENDER\|RECIPIENT\|THIRD_PARTY`; `TEST` and "not for APT" from the docs' summary, verify) |
| SMS | verify (no SMS field confirmed) |
| Label | `POST print` (`paperSize A4\|A6\|A4_4xA6`, `parcels[{parcel:{id}}]`; the first parcel id is the waybill number) → the response body is the PDF bytes (D, `api_examples.php`). Default `A4` (Q7) |
| Cancel | `POST shipment/cancel` (`shipmentId`, `comment`) |
| Status | `POST track` (≤ 10 parcels per call, per the docs' summary, verify) |
| Quote | `POST calculate` (D: path; fields as the shipment) |
| Points / settlements | `location/office` filters `countryId` (100), `siteId`, `name`, `officeType` (`["OFFICE"]` / `["APT"]`), `officeFeatures` (D, `https://services.speedy.bg/api/api_examples.php`); `location/site` (verify) |

---

## 8. Statuses and tracking

### 8.1 BOX NOW webhooks

- **Endpoint:** `POST /webhooks/couriers/boxnow`.
  - It sits outside every storefront and api group: no session, no cookie, CSRF-exempt, its own named limiter (120/min per IP).
  - Body cap **64 KB**; `Content-Type: application/json` only.
  - It answers 404 when BOX NOW is disabled.
- **Verification:** the signature / integrity key per BOX NOW's tracking guide (**verify the scheme**: header name, algorithm, what is signed). The secret is stored in the vault. It is compared in constant time, and an invalid signature answers 401 and is logged without the body.
- **Replay:** de-duplicated by `dedupe_key = boxnow:<subject parcel id>:<type>:<data.time>` (unique index). An event older than 30 days is stored but cannot move the status back (§8.2).
- **Processing:** the controller stores the raw minimum (parcel id, event code, time, COD facts) and answers **2xx at once**; a queued job maps and applies it. An unknown parcel id answers 2xx and logs (BOX NOW must not learn which ids exist; it also stops pointless retries).
- **Registration:** the URL is registered with BOX NOW per environment (Q-BN3). The settings page shows the URL to give them.

### 8.2 Econt and Speedy polling

- **Command** `couriers:track`, every 30 min, `withoutOverlapping()`, enabled couriers only.
  - It takes **open** shipments only (`created`, `carrier_status` not final, created within 60 days), in batches: Speedy 10 parcels per call; Econt N shipment numbers per call (verify the limit).
  - Back-off: on errors, the next run skips that courier for 2 h, with a needs-attention row after 24 h.
- **Mapping:** each adapter maps the courier's codes to `pending, in_transit, at_point, delivered, returning, returned, lost`. The maps are tables in the adapter, tested per code.
  - The status only moves **forward** along `pending → in_transit → at_point → delivered`, or into the return branch.
  - A late, earlier event is stored in `shipment_events` but does not move `carrier_status` back.

### 8.3 Order effects and the customer's link

- `carrier_status = delivered`:
  - it only **suggests** «Маркирай като доставена» (a badge on the order and the list filter); staff confirm (Q4, decided), because a cash-on-delivery order's money is not in hand yet (R4b);
  - no automatic `OrderStatusChanger::deliver()`; revisit with R4b.
- `returned`: a needs-attention row; nothing automatic (a return is `recordReturn`, with stock and refunds, which staff decide).
- **Tracking link:** `ShipmentGateway::trackingUrl(number)`. The patterns are each courier's public tracking page (verify each URL pattern in COUR-3/4). It is shown in the account order page (`AccountOrderReader` already returns `tracking.number` + `courier`, and gains `url`), and passed to the M3 shipped mail.

---

## 9. Later: live quotes and the R4b door

### 9.1 Live quotes (COUR-5, optional)

The pipeline exists: kind `CARRIER` → `CarrierQuoteCache` (10 min answer, 30 s unavailable) → `CarrierCallGuard` with a 3000 ms `CallBudget` → `ShippingRateProvider`. What COUR-5 adds:
- the adapters' `quote()` (Econt `createLabel mode=calculate`; Speedy `calculate`);
- **a fallback amount on a `CARRIER` method** (a new nullable `fallback_minor`): when the courier is unavailable, the method is priced at the fallback instead of being "unavailable". The customer is never left without a price and never waits more than the budget;
- the threshold question for carrier prices (shipping §5.2, still open, Q-later).

The checkout's step 0 already uses the handle, never a live call inside the transaction. **I:** the budget should drop to 1500 ms for the checkout path.

### 9.2 R4b (cash on delivery reconciliation) door

`shipment_events.cod_collected_minor` (Econt `cdCollectedAmount`; BOX NOW COD facts in its events, verify), plus the hook `shipment.status_changed`, are the per-order facts R4b needs. Econt `PaymentReportService` (and Speedy's equivalent, verify) gives the batch payout with the courier's fee.
- R4b will add a `courier_remittances` import keyed by the courier's report id, matched to shipments by `external_id`.
- **Nothing in COUR-1…4 decides R4b.** The shipments domain only keeps the facts and the external ids R4b will join on.

---

## 10. Credentials and security

### 10.1 Secrets

- **Storage:** `site_settings` keys `couriers.<code>.<field>`. Secrets (passwords, client secret, webhook key) are `Crypt::encryptString` and **write-only** in the form, exactly the `MailSettings` pattern:
  - never filled back into the form;
  - dropped in `dehydrate()`;
  - state shown as «запазена» / «нечетима — въведете отново»;
  - journal entries record "changed", never values;
  - never in a hook payload.
- Test and production credentials are **separate keys**, so switching the environment never sends test credentials to production or the reverse.
- **Never in the repo or `.env.example`**, never in a log, an exception message, a snapshot, a sync record or a queue payload: jobs carry the carrier code and the shipment id, and the credentials are read from the vault inside the job.

### 10.2 One outbound client

`AllowlistedCourierHttp` implements the Shipping package's `CourierHttp` port:
- **Allowlist:** the union of the **enabled** couriers' declared hosts for their **current** environment. Exact host match, `https` only, port 443. **Redirects are not followed** (a 3xx is an error). Any other host is refused before DNS.
- **Timeouts:** connect 3 s. Total: sync 60 s, admin actions 15 s, webhook-triggered or poll 20 s, live quote = the `CallBudget`.
- **Retries:** only for **reads** (nomenclatures, labels, track, token), at most 2 retries with back-off 1 s / 3 s on connect errors and 502/503/504. **Writes (create, cancel) are never retried by the client** (§6.3 decides).
- **Response cap:** 20 MB (the full office lists), 5 MB for everything else.
- **Logging:** carrier, operation name, HTTP status, duration and our correlation id. Never the URL query, a body or a header.

### 10.3 Public endpoints

The read endpoints (§4.3) have a limiter, are cacheable and carry no personal data. The webhook (§8.1) has a size cap, a signature, a de-dup key, a limiter and an immediate 2xx with async processing. The checkout's `pickup_point_reference` is shape-checked (`[A-Za-z0-9_-]{1,64}`) before any query.

### 10.4 Snapshot redaction

The request and response snapshots pass a redactor that removes, at any depth:
- the keys `password`, `userName`, `client_secret`, `access_token`, `Authorization`;
- the courier's raw PDF / base64 blobs.

**Personal data stays in the snapshot** (it is what was sent and is needed to answer «какво изпратихме на куриера?»), so snapshots are pruned (§11).

---

## 11. GDPR

| Courier | Personal data sent | When |
|---|---|---|
| BOX NOW | recipient name, mobile phone, e-mail, locker id; COD amount; order number | waybill creation |
| Econt | name, phone, e-mail (optional), office code or address; COD; order number | waybill creation; `validate` / `calculate` without personal data where possible (I) |
| Speedy | name, phone, e-mail (optional), office id or address; COD; `ref1` | waybill creation |
| All three maps | **no personal data from us.** The courier sees the customer's IP and, if allowed, geolocation inside its own iframe | only after the customer presses «Избери от картата» |
| Live quotes (later) | settlement, weight, COD amount; no identity (`ShippingContext` carries none by design) | checkout |

- **Roles:** for the DPA question see Q-legal in §13.1. Whether each courier acts as an independent controller (the usual reading for postal services) or a processor determines whether a DPA is needed. That is for the owner's legal adviser; the privacy policy must name the couriers either way.
- **Retention:**
  - request / response snapshots are deleted after **90 days** (Q8, decided), by a daily `shipments:prune-snapshots`;
  - shipment rows themselves stay (history) and are covered by the order anonymisation: `OrderAnonymiser` (ACC-4b) must also blank the snapshots and the `destination_ref`-independent personal fields of an anonymised order's shipments (there are none besides the snapshots by design);
  - the privacy export (`PrivacyExportBuilder`) adds the shipments' courier, tracking number and status.
- **The map iframe** is a third party in the checkout. The cookie and privacy texts should say that the courier's map is loaded only on request (owner and legal; no text is written here).

---

## 12. Stages

Each stage is one coder task with targeted tests and a review gate. None commits without the owner. Never the full suite; one test process at a time on `easyco_testing`.

| Stage | Goal | Main files | Tests (targeted) | Must not touch |
|---|---|---|---|---|
| **COUR-1a — Core + BOX NOW points** | the Shipping contracts reshaped (§2.2), `CourierHttp` + `AllowlistedCourierHttp`, the «Куриери» settings page (enable, environment, write-only secrets, connection test), `shipping_pickup_points` + `courier_sync_runs`, the sync command / job / schedule / «Обнови сега», the circuit breaker, `CourierSyncStaleSource`, the BOX NOW package (points only) | Shipping package, `app/Couriers`, a Filament page, migrations (Shipping + app), `routes/console.php` | the allowlist refuses other hosts and redirects; secrets never in the form, journal or logs; a disabled courier is never scheduled or called; a sync upserts, deactivates and refuses a shrink; a malformed item is skipped; `SHOW CREATE TABLE` read back | checkout, orders, `ShippingQuoteService` |
| **COUR-1b — Settlements + Econt / Speedy points** (launch) | `shipping_settlements`, the mapping rules of §3.3 and the report, the Econt and Speedy packages (points + settlements only) | the same + 2 packages | the match matrix (postcode + name, name + region, unmatched, split), Sofia as one row, recorded courier responses | the same |
| **COUR-2a — Checkout list picker + server check** | method `carrier_code` on any kind + the admin Select, `integration` in the quote JSON, the 3 read endpoints (cache tags, limiter), `RecordDerivedPickupPointSource`, the prohibited fields, the storefront list picker | `ShippingMethod`, the method resource, `ShippingQuoteService`, `CheckoutController` rules, `storefront-checkout.js`, `AppServiceProvider` binding | refusals of §4.5; the kind is derived; client name / address are refused; a non-integrated method is byte-for-byte as today; the existing `carrierCodeNotAllowed` tests are listed as changed; the JS flow test | the hash, the handle store, the order schema |
| **COUR-2b — Maps** | the dialog, BOX NOW + Econt parsers, `CspSources` scopes, the checkout Permissions-Policy, the mobile layout; **Speedy widget v2 check in a real browser** (https in an https page, the returned office, the origin, a locker filter): pass → its parser; fail → Speedy list-only, reported (Q1) | `CspSources`, `SecurityHeaders`, `storefront-checkout.js`, CSS, courier packages | the origin and source gate (a forged message is ignored); no iframe before the click; headers only on the checkout; a browser proof on phone and desktop width | other storefront pages' headers (pinned identical) |
| **COUR-3a — Shipments + BOX NOW vouchers** (launch) | the `Shipments` package, `ShipmentService` (§6.3), **the one-click order-page block of §6.4** (three size buttons, «Промени», green number = label, red cancel with confirmation, «Маркирай като изпратена» / the Q2 switch), COD = one voucher, bulk + merged PDF, the `unknown` resolution, the tracking writer (§6.6: `OrderTrackingRecorder` recommended, or `Order::recordTracking` if chosen), hooks + Hook Reference, the needs-attention sources, the amended shipping §6.4 and order-editing §3 (E6) | Shipments package, BOX NOW package, `OrderResource` (the block), the orders-list bulk action, `app/Services` (the recorder) | double click → one shipment; a concurrent pair → one; timeout → `unknown`, never retried; size buttons disabled after `created`, enabled after cancel; COD → never two vouchers; Q2 on + failure → order not shipped; cancel clears the number; bulk with skip; label stored privately; tracking written once; the snapshot redactor | checkout, other couriers, the Order package (unless option (b) of §6.6 is approved) |
| **COUR-3b — BOX NOW webhooks** (right after launch) | the endpoint (§8.1), the event store, the mapping. **No auto-create** (Q3) | the controller, a job, routes | signature (valid, invalid, missing), size cap, de-dup, out-of-order, unknown parcel → 2xx | — |
| **COUR-4 — Econt / Speedy waybills** | §7.2 / §7.3 on the COUR-3 core; the «Създай товарителница» block (§6.4); the sender profile; open-before-payment; SMS; Econt print = one PDF per waybill (Q6); paper A4 default, A6, Speedy `A4_4xA6` (Q7) | 2 packages, the settings page | per adapter, recorded responses; refusals mapped to closed codes; OBPD refused for lockers | the core service (only additive) |
| **COUR-5 — Statuses, tracking, live quotes, R4b facts** | polling (§8.2), the tracking URL in the account page, the M3 hand-off, `fallback_minor` + `quote()`, `cod_collected_minor` | — | per-courier status maps; forward-only; quote fallback within the budget | R4b itself |

**Launch set:** **COUR-1a → COUR-1b → COUR-2a → COUR-2b → COUR-3a.** COUR-1b is in the launch set: the owner wants the Econt and Speedy office choice at launch (COUR-0.1). COUR-3b follows **right after launch**, because without it BOX NOW statuses are manual.

**Why this cut differs slightly from the brief's** (I): the brief's COUR-1 (core + points sync) is two tasks here, because the settlement mapping is the riskiest data work and deserves its own review. COUR-2 is split so that the list (which the owner already uses) can ship even if a map is delayed by a courier's answer.

**As built (COUR-1a), where the code made a decision the design left open:**
- **Contracts.** `PickupPointProvider` and `ShipmentLabelProvider` are deleted (no production implementation; only test fakes), and `CarrierCallGuard::pickupPoints()` with them (nothing called it). `ShippingProviderResolver` now has `pickupPointCatalogue()` and `shipmentGateway()`. `ShipmentGateway` is an interface only. A new `CourierDescriptor` (fields, exact hosts per environment, the connection check) is bound at `shipping.carrier.<code>.descriptor` (`CarrierRegistration::descriptorKey()`); the settings page and the allowlist read it, so core lists no courier. A carrier registered **without** a descriptor is not gated (it has no switch); an installed courier **with** one is unknown to the resolver until enabled.
- **Hosts.** The public locker list hosts are fixed per environment (`locationapi-production|stage.boxnow.bg`). The BOX NOW **API host** was not confirmed, so it is a per-environment setting accepted only as a bare host name on `boxnow.bg` / `boxnow.gr` (checked on save and again on every read). The allowlist is **per calling courier** (stricter than the union in §10.2): a courier can only use its own hosts, and none while disabled.
- **Settings keys.** `couriers.<code>.enabled | enabled_at | environment | map_enabled`; every credential field (API host, partner id, client id, secret) is per environment: `couriers.<code>.<env>.<field>`. `enabled_at` is the clock for a courier that has never synced (`CourierSyncStaleSource`).
- **Tables.** `shipping_pickup_points` has no `country_code` and no `courier_settlement_ref` yet (Bulgaria only; 1b adds the settlement reference with the mapping), and 1b adds the foreign key `spp_settlement_fk` on `settlement_id`. Timestamps are microsecond (`synced_at` marks "seen in this run"). The CHECKs compare in a binary collation (the column's collation is case-insensitive). `courier_sync_runs` gains `trigger` and `skipped`; `unmapped` is 0 until 1b.
- **Needs attention.** `NeedsAttentionItem` now allows a row with no order and no amount and a `subject` (the courier). `OpenMoneyOrders` skips such rows.
- **Sync.** One schedule entry `couriers:sync` (03:40, `withoutOverlapping`) that queues one job per **enabled** courier; `couriers:sync {carrier} --now` runs in-process. The cache purge of §3.4 step 5 is the plain event `App\Couriers\Events\PickupPointsSynced` (no listener until COUR-2a; it is not a Hook). A secret that cannot be decrypted does not stop the download of BOX NOW's public list.
- **Unconfirmed.** The BOX NOW locker field names and the `auth-sessions` request shape are assumed (see `BoxNowCatalogue` and `BoxNowDescriptor`); a real run on dev is the check (COUR-1a report, `UNVERIFIED`).
- **Update (COUR-1b, 2026-11-26):** the BOX NOW locker list's shape is now **confirmed** (P: read live): `name` is the display name (`title` the fallback), `addressLine2` is the city only, `lat` / `lng` are strings, `state` (`boxnow-ready` / `only-delivery`) is kept in `features.state` and neither is skipped. The API hosts `api-production.boxnow.bg` / `api-stage.boxnow.bg` are the pre-filled defaults (P: a second implementation), editable within `boxnow.bg` / `boxnow.gr`.

**As built (COUR-1b), where the code made a decision the design left open:**
- **`shipping_settlements`.** The design's unique key `(country_code, region_code, name_key)` "plus a split rule" is `(country_code, region_code, name_key, part)`: `part` is `''` for an ordinary row, the postcode (or `x<id>`) for a split part, and `s<id>` / `e<id>` for a row made from a courier settlement that matched nothing (`source = courier`, `region_code` `''` when its region name is not exactly one oblast). Added `is_split`. `speedy_site_id` and `econt_city_id` are UNIQUE, so one courier id can never sit on two rows. Rows are never deleted: a rebuild inserts, updates, and clears an id that left the courier's list. A courier whose list is not in the input keeps its ids.
- **Matching** is exactly §3.3 (a) → (b) → (c) and the split rule, on `BgPostcodes::normalise()` / `normaliseRegion()`. A courier region name is read as oblast codes; «София» alone is ambiguous (the city and the province), «София (столица)» and its Latin forms are the city. The postcode file gives Sofia city ONE postcode (1000), so «Sofia is one row» is trivially true; most Sofia postcodes (1xxx) are not in the file.
- **Points.** `shipping_pickup_points` gained `courier_settlement_ref` (the courier's city / site id) and the foreign key `spp_settlement_fk`; there is no country column (Bulgaria only). `settlement_id` is set after every points sync: Econt / Speedy through their own id (one UPDATE ... JOIN, a stale id gives NULL), BOX NOW through postcode + name by (a), then (b); when the postcode is not in the file (most of Sofia's) BOX NOW falls back to "the name exists in exactly ONE region of the backbone". An ambiguous name (five Lozens) stays unmapped. That name-only fallback is kept on purpose (owner's decision): Sofia's postcodes are missing from the file, and a name that exists in one region only cannot be confused with another. Unmapped points stay listed and are counted in `courier_sync_runs.unmapped`.
- **When settlements are built.** Before the points, inside the same job, when the courier never had them (`couriers.<code>.settlements_synced_at`), on a page save that switches a courier on for the first time (it queues the job at once), and weekly (`couriers:sync --settlements`, Sunday 04:00). A failing settlement download never fails the points sync.
- **Econt.** Hosts `ee.econt.com` (`/services/…`) and `demo.econt.com` (`/ee/services/…`), https, fixed; `getOffices.json` / `getCities.json` with `countryCode: BGR`; Basic auth only if a user and password are entered. Kind: `isAPS` → locker, everything else (`isMPS` included) → office. «Провери връзката» calls `Profile/ProfileService.getClientProfiles.json` (UNVERIFIED).
- **Speedy.** Host `api.speedy.bg`, `userName` / `password` in the body, `countryId` 100, `location/office` for the points and the CSV export `location/site/csv/100` for the settlements (shapes confirmed live 2026-11-26, below). `CourierRedactor` (Shipping package) is the snapshot redactor of §10.4, built now because Speedy's bodies carry credentials; COUR-3a applies it to snapshots.
- **Safety (COUR-1b.1).** A settlement list is refused with `settlements_shrank` (nothing written, `settlements_synced_at` kept, points keep their links) when, after the builder's own filter, it is empty or holds under 80 % of the ids the courier has on the table (the points sync's share, `PickupPointSyncer::MIN_SHARE_PERCENT`); the first build refuses an empty list too. All builds run under ONE global lock (`couriers:settlements-build`, waits up to 120 s), because a build rewrites the table from a snapshot. A point's `courier_settlement_ref` is 1 to 18 digits or null (the catalogues drop a bad id, not the point).
- **Confirmed vs assumed.** *Econt* (P: read live on production, public, 2026-11-26, counts only): the office keys `id, code, isMPS, isAPS, name, address{city{id, postCode, name, regionName…}, fullAddress, street, num, location…}` and `getCities`' city keys are as assumed. **23 mobile points (`isMPS`) have codes like `2951@2932`**, which the `[A-Za-z0-9_-]` reference rule of §10.3 refuses, so they are skipped and counted; COUR-2a decides whether `@` may be allowed. *Speedy* (D from the official API reference, https://services.speedy.bg/api/docs/, read 2026-11-26; **confirmed live 2026-11-26**, P: the owner's sync on dev with a production account; only the connection test, `client/contract`, is still unverified): `FindOfficeResponse` root `offices` (+ optional `error`, even with HTTP 200); `Office` `id, name, nameEn, siteId, type (OFFICE / APT), address, pickUpAllowed, dropOffAllowed, cardPaymentAllowed, cashPaymentAllowed, palletOffice, maxParcelWeight, validFrom, validTo`; `Address` `siteId, siteName, postCode, x (longitude), y (latitude), fullAddressString, siteAddressString, localAddressString`; `GetContractClientsResponse` root `clients` (+ optional `error`). The settlement list is the **CSV export** `POST /v1/location/site/csv/100` (`location/site` is a search, not a full list), read by the header's column names; every Speedy location request sends `"language": "BG"`. `pickUpAllowed`, `cardPaymentAllowed`, `cashPaymentAllowed` and `validTo` are kept in the point's `features` and NOT filtered on: an office with `pickUpAllowed: false` must not be offered to a customer, which is a checkout rule for COUR-2a. The raw CSV text is read from `CourierResponse::$body` through the same allowlisted client (nothing was added to the `CourierHttp` port).
- **Size (measured 2026-11-26, one-off local run, nothing kept).** BOX NOW: 845 lockers, 811 mapped, 34 unmapped (GeoNames gaps and shared names). Econt production: 623 points (569 offices, 54 automatic stations), 23 skipped, 1,014 cities, all points mapped. Settlements: 5,370 rows in all: 5,290 from the postcode file (5,289 name + region groups; the split parts included), 80 Econt cities that matched nothing (own rows) and 2 split parts. 1,014 Econt city ids were placed. Speedy (P: the owner's sync on dev, production account, 2026-11-26): 1,413 points, 0 skipped, 0 without a settlement; settlements: 5,276 matched, 47 own rows (resorts and «Гара …» station villages), 24 split.

**As built (COUR-2a), where the code made a decision the design left open or disagreed with it:**
- **The link method → courier is the design's own** (§3.2): `shipping_methods.carrier_code` is now allowed on every kind (`ShippingMethod::assertKindInvariants`; still required for `CARRIER`). No `pickup_carrier_code` was added. The admin form has a Select «Точки от куриер» (only ENABLED couriers, only for a method that can deliver to a point); the writer validates it like a `CARRIER` method's code (installed and enabled; the disabled message is the same) and refuses it for an address-only method (`carrier_needs_pickup`). The tests that asserted `carrierCodeNotAllowed` for FLAT / FREE / PER_CLASS changed (`ShippingMethodTest`: three tests), and the exception factory is gone.
- **Where the prompt and the design differ, the prompt won:** the request carries OUR point id (`pickup_point_id`), not the courier's reference (§4.5 said `pickup_point_reference`); the settlement search returns at most 20 (not 10), `q` is 2 to 60 characters (not 1 to 40), the endpoints are two (no `/pickup-points/{carrier}/{ref}`: that one belongs to COUR-2b's map), and the limiter is `pickup-points`, 60 a minute per IP (`ratelimits.pickup-points`). `RecordDerivedPickupPointSource` was not built as a replacement of `ClientClaimedPickupKindSource`: the check is `App\Couriers\PickupPointChoice`, called by the checkout controller before `place()`, and the old kind source stays for a typed (described) point. A client name, address, reference or carrier sent beside an id is overwritten from our table, not refused (§4.5 said refuse with 422).
- **Offerable** is ONE class, `App\Couriers\OfferablePickupPoints`, used by both endpoints and by the order check: courier installed and enabled; `is_active`; the kind matches (`pickup` = office or locker); `features.pickUpAllowed` is not `false`; `features.validTo`, when present, is not before today in the store's timezone; `courier_type` is not `mps` (Econt mobile points are excluded here too, not only by the `@` codes at sync).
- **Settlement key.** `<digits>` is a `shipping_settlements` id; `n:<normalised name>` is a group of points that have NO settlement (BOX NOW's unmapped ones), shown under the name the courier wrote and with no oblast. Order: exact name, then the number of points, then the name.
- **Cache.** The two answers are `Cache-Control: public, max-age=300`. The P8 purge cannot purge them (its page cache covers named storefront routes and a closed list of surrogate keys; `/api/*` is a pass-through), so the `PickupPointsSynced` event still has no listener and no purge mechanism was invented; a stale answer lives at most five minutes.
- **The picker is a convenience over the free-text field, never a gate.** The quote says which methods have a list (`integration: {carrier, map: false}`, `null` otherwise); the page shows the list only then. When a list fails to load, or the customer says they cannot find the office, the page sends `pickup_point_manual: true` with the typed text and the server accepts it exactly as before (a described point, no snapshot). A method with a list, a request with neither a point id nor `pickup_point_manual` and not a saved address is refused with the field error on `pickup_point_id`. A saved pickup address is NOT re-validated yet (§4.5 asked for it): it stays as it was.
- **What the order stores.** The order's own columns get the courier (the method's code), the courier's reference, the name, the address line, the kind and the quoted settlement, from OUR table. What had no place (OUR point id, the settlement name as the courier writes it, the postcode) is in the new app table `order_pickup_points` (one row per order, written in the placement transaction, a snapshot with no foreign key to the point; the retention anonymisation blanks it). The Order package was not touched. The admin order view shows the postcode and OUR point id; the order-received page shows the postcode.
- **Choosing a settlement moves the quote's place.** The picked settlement's name is written into the place field, so the existing re-quote and the existing «цената се промени» confirmation apply; the order is still priced for the place the quote was made for (the hash is unchanged).
- **An id alone never places an order (COUR-2a.1).** When delivery is a pickup point, no saved address is used, no list applies (the courier is off or has no points, or the method has no courier) and no address was typed, a request that carries only `pickup_point_id` is refused with the field error on `pickup_point_id` (`checkout.pickup.unavailable_choice`); nothing is written and the cart stays. With a typed address beside the id it is placed as before (a described point, no snapshot).
- **A link to a courier that is now off is kept (COUR-2a.1).** On UPDATE of a non-CARRIER method an UNCHANGED `carrier_code` is accepted even when its courier is disabled or uninstalled (the picker stays off meanwhile); a NEW or CHANGED code still needs an installed, enabled courier, and CARRIER methods keep the COUR-1a.1 rule. The form's Select keeps the stored courier as the current option, labelled «… (изключен)», so a save never drops it silently.
- **The two read endpoints are public because they are registered like the quote (COUR-2a.2).** `GET api/shipping/settlements` and `GET api/shipping/pickup-points` sit outside every auth group, with `EnsureAccountSessionIsCurrent:soft` first (a stale customer session is dropped and the request goes on as a guest) and their own limiter `pickup-points`; no `cart.cookie`, because the answers are `public, max-age=300` and must carry no Set-Cookie. They are also listed in the storefront allowlist of `MerchantRoutesRequirePermissionTest`, but the list only records the fact. `route:list` shows no `auth` middleware on them and no earlier route shadows them. They carry no `auth:staff`.
- **The picker starts from the place already typed, and its kind is the customer's destination (COUR-2a.3).** Cause of «no request is ever made» for one method that serves every destination (scope ANY, no delivery type): the picker was shown, but a search ran only on `input` in the picker's own field; the place the customer typed in the page's city field only prefilled that field, so no request to `settlements` or `pickup-points` was made until they typed again there. Now the picker searches at once with the place already typed, and every later `input` in the page's place field is also the picker's search (`followPlace`); a place that is the one already chosen changes nothing, so the re-quote caused by writing the chosen settlement into the city field never resets the choice. THE RULE: the kind asked of the endpoints, and the kind the order is judged against, is the destination the CUSTOMER chose (office | locker, the same value the quote request and the order take); it never comes from the method's `delivery_type`. The server side already accepted it: `servedKindsFor(null, ANY)` serves office and locker (`PickupPointOrderTest`: one PER_CLASS/ANY Speedy method places an office and a locker and refuses another courier's point). Switching office → locker → address → office drops the point, hides the picker on address and follows the same `setRequired` path.
- **The real cause of «the picker tries to load and hides» (COUR-2a.4, found in a real browser, not in the fake-DOM harness).** My picker's wrapper had the CSS class `sf-picker`, which the product page's variation picker already uses with `display: none` (`.sf-picker { @apply hidden flex-col }`). The script set `hidden = false` on the host and the DOM said "visible", but the wrapper itself stayed `display: none` (computed height 0), so no list ever showed. It was identical for a guest, a customer and a staff session (all three behave the same in the browser check); no session, cookie, Sanctum or cache effect was involved. The picker's classes are now `sf-pickup-*` (no existing class has that prefix). A fake DOM has no stylesheet, so this class of bug can only be seen in a browser: `tests/Browser/checkout-pickup.spec.mjs` (Playwright, local, not CI) is now part of "done" for the checkout.
- **The delivery block order (COUR-2a.4).** Country → courier and type (from the preview quote, country only) → the PLACE → by type: the courier's list of offices / lockers of that place with a filter (and «Не намирам офиса»), or the street fields. For Bulgaria, once the quote has at least one method with a courier list, the `city` input itself is the ONE place field: an ARIA combobox over `shipping_settlements` (`GET api/shipping/settlements`), type-ahead from 2 characters, by name (Cyrillic or Latin) or by postcode («6450» finds Харманли); each suggestion shows name, oblast and postcode (the type «гр.» / «с.» is shown when the answer carries it: `type` is part of every item but is `null` today, because the settlement table does not store it yet). For an office / locker only the places where the chosen courier has offerable points of that kind are offered; for a street address (`kind=address`, no courier) every settlement is. Choosing a suggestion fills city, region and postcode once, then runs the real quote; typing quotes nothing (a half-typed name is no place). The list of offices has NO place field of its own: it receives the chosen place. Changing the courier or the type drops the chosen office and keeps the place; changing the place drops the office; a re-quote for the same place, method and destination resets nothing. «Не намирам населеното си място» (or a failing endpoint) keeps today's free-text city, region and postcode, with the free-text office field; outside Bulgaria, or in a shop with no courier list, the fields are exactly as before.
- **Speedy errors.** An `error` object (it can come with HTTP 200) is read for its integer `code` only: 1 stays `auth_failed`, any other code or none is the new closed code `courier_error`. The integer is kept in the stored code (`courier_error:7`, in `courier_sync_runs.error_code` and in the connection test's result) and the page shows «Грешка от Спиди (код 7)». `message`, `context` and `id` are never read, logged or stored.


---

## 13. Open questions

### 13.1 For the owner: decided 2026-11-25

No owner question is open. The answers, as applied in this document:

| Q | Decision | Where |
|---|---|---|
| Q1 — Speedy's map | **First try the official widget v2 over https.** COUR-2b checks it in a real browser (https in an https page, the returned office, the origin, a locker filter). If it fails, **Speedy is list-only** until Speedy answers Q-SP1. **No own map.** | §0, §4.4, §12 |
| Q2 — «Изпратена» after creation | A per-courier switch «Маркирай като изпратена при създаване», **default off**. Off: a separate «Маркирай като изпратена» button after creation. On: the create button also ships, only on success. | §5, §6.4, §6.6 |
| Q3 — BOX NOW auto-create | **None.** The owner creates vouchers by hand, today and after launch. It can be added later through the `order.status_changed` hook and the same `ShipmentService`; not built. | §1 row 6, §7.1, §12 |
| Q4 — «Доставена» from the courier | **A suggestion only;** staff confirm. | §8.3 |
| Q5 — the settlement search | Only settlements with an active point of the chosen courier **and** kind. | §4.2 |
| Q6 — Econt bulk print | **One PDF per waybill** for now; revisit after Q-EC4. | §6.5, §12 |
| Q7 — label paper | **A4 by default** for every courier (an office Brother printer; Econt and Speedy labels take half an A4 sheet). Per-courier A4 / A6; Speedy also `A4_4xA6`, never the default; BOX NOW per its formats (Q-BN5). | §5, §6.5, §7.1, §7.3 |
| Q8 — snapshot retention | **90 days.** | §11 |

**Still open, for COUR-3a (not an owner question but needs a yes):** the tracking writer, §6.6: (a) `OrderTrackingRecorder` (recommended) or (b) `Order::recordTracking`, and the widened status rule for the courier-written number.

(A legal point for the owner's adviser, not a design choice: the courier roles and DPA, and the privacy-policy mention of the couriers and of the map iframe, §11.)

### 13.2 For the couriers

**Priority.** Questions whose answer is already observed in production (P) are kept but **lowered to "confirm"**: the design does not wait for them. They are marked *(low: P)*.

**BOX NOW**
- Q-BN1: the production and test API hosts, and a test (stage) account with a partner id.
- Q-BN2 *(low: P)*: confirm how the **global map widget** (`map.boxnow.gr/iframe.html`) returns the selection: observed `postMessage` with `boxnowLockerId`, `boxnowCountry` and `boxnowClose` on close; still to confirm the other fields and the sending origin.
- Q-BN3: webhook registration, per environment; the **signature scheme** (header, algorithm, signed content, key rotation); the retry policy; the full event list.
- Q-BN4: does `delivery-requests` de-duplicate on `orderNumber`? Is there a lookup by `orderNumber`?
- Q-BN5: rate limits; how often the public locker JSON may be downloaded; whether it carries postcode and city per locker; COD facts in events; the label paper formats offered (A4 / A6; the shop prints A4, Q7).

**Econt**
- Q-EC1: the **custom office-locator URL** for our shop, and how a merchant obtains it; the `postMessage` origin; `officeType` values (`office`, `aps`, `mps`) and what `mps` is.
- Q-EC2: a test account on `demo.econt.com` for a merchant integration; https on `ee.econt.com/services`. *(low: P)* confirm that `getOffices` / `getCities` on production need no credentials (observed for `getOffices`).
- Q-EC3: a client reference / idempotency field on `createLabel`, and a lookup by it.
- Q-EC4: a merged label PDF for many shipments; label formats; the host of `pdfURL`.
- Q-EC5: rate limits; how often the office list may be downloaded; the `getShipmentStatuses` batch limit; the `PaymentReportService` format for COD payouts and fees.

**Speedy**
- Q-SP1: the **office locator widget** (v2 is tried first, Q1; this question decides Speedy's map only if v2 fails): an https URL with no redirect to http (v2 and v3), how the chosen office is returned (`postMessage` shape, `returnedOfficeJsonObject`?), the sending origin, a locker-only / office-only filter, a preselected `siteId`.
- Q-SP2: a test account; the `location/site` fields (postcode, municipality, region).
- Q-SP3: is OBPD `TEST` allowed, and is it refused for APT? The SMS service field.
- Q-SP4: the `track` and `print` per-request limits (the `print` request shape itself is D); `zpl` availability; rate limits; how often `location/office` may be downloaded.
- Q-SP5: de-duplication or lookup by `ref1`; the COD payout report.

---

## 14. What was not verified (COUR-0)

- **Not run:** no code was run; no courier endpoint was called; no test account was used.
- **From the couriers' public pages, read on 2026-11-25:**
  - Econt: the service and mode names, the office-locator parameters and message shape;
  - Speedy: `obpd`, `print`, `calculate`; and (COUR-0.1, the owner's link `https://services.speedy.bg/api/api_examples.php`) the `location/office` filters and the `print` request / PDF response;
  - BOX NOW: the map URLs and parameters.
  Some Speedy details (OBPD `TEST`, "not for APT", `zpl`, track ≤ 10) come only from a summary of its large docs page and are marked (verify). The Speedy widget v2 parameters are from the architect's brief (COUR-0.1), not yet loaded in a browser (COUR-2b).
- **BOX NOW's global widget page does not show how the selection is returned.** The `postMessage` fields in this design (`boxnowLockerId`, `boxnowCountry`, `boxnowClose`) are observed in the owner's live shop (P), not documented.
- **Econt `getOffices` without credentials** is observed in the owner's live shop (P), not documented.
- **Size estimates** (§3.1) are estimates.
- **From the brief, not re-checked:** the owner's plugin behaviour (§2 of the brief).

---

## 15. COUR-3a design (BOX NOW vouchers and the per-courier «Товарителници» setting)

**Status:** DESIGN ONLY (COUR-3a.0, 2026-11-30). No code, migration or test was written. Read before this section: §1, §2, §5, §6, §7.1, §8.1, §10–§13 (this file), and the built code of COUR-1a/1b/2a (`app/Couriers/*`, `packages/EasyCo/Shipping`, `CourierBoxNow`), `OrderResource`, `OrderStatusChanger`, `Order`, the `orders` / `payments` / `order_pickup_points` / `shipping_pickup_points` tables, `NeedsAttentionItem`, the scheduler and the queue.
**What this section does:** §6 already designs the shipments domain (COUR-0, decided 2026-11-25). This section does **not** redo it. It (1) fixes what the built code changed or left open, (2) adds what the owner asked for after COUR-0: the per-courier «Товарителници» mode and the COD accounting setting, (3) decides the points §6 left open (lost response, errors, COD amount, order edits, cancel), and (4) cuts the stage into small coder tasks. **Where this section and §6 / §12 differ, this section wins**; the differences are listed in §15.2 so nothing is amended silently.
**Reference.** The BOX NOW WordPress plugin (GPLv2, v3.0.0) supplied ideas only. No code from it is used; the adapter is written from BOX NOW's own documentation and a stage account (Q-BN1).
**Markers** as at the top of this file; **VERIFY** = to be checked against BOX NOW's documentation or the stage account before the stage that needs it (list in §15.12).

### 15.0 In plain words (for the owner)

- **A new setting per courier, «Товарителници»:** «Ръчно (в профила на куриера)» (the default) or «С един клик от поръчката». With **manual**, nothing about waybills appears on the order except one optional field, «Номер на товарителница», that you type the number into; it is used for the tracking link and, later, the shipped mail. With **one click**, the BOX NOW block of §6.4 appears on the order (three size buttons, green number = the label, red cancel). Only BOX NOW can be set to one click now; Econt and Speedy show only «Ръчно» until their adapters exist (COUR-4).
- **A shop that does nothing sees no change:** the default is manual, and a courier that is switched off has nothing.
- **A second setting per courier, for cash on delivery:** who issues the receipt. It is only stored and shown in COUR-3a. For BOX NOW it is «Касов бон от магазина в пратката» (a hint on the order tells the packer to put the receipt in the parcel).
- **A double click, a retry or a lost answer never creates two vouchers.** If BOX NOW may have accepted a request but we never saw the answer, the order shows «Неизвестен резултат» and the order also lands in «Нуждае се от внимание». You decide: «Създаден е» (you type the voucher number) or «Не е създаден» (you may press the button again). We never guess and never retry on our own.
- **If a locker is full or closed:** the order shows the problem in plain Bulgarian and offers the nearest working lockers from our own list. You pick one and press the button again.
- **Cancelling an order that has a voucher asks you first** («Анулирай и ваучера»). It is never silent.
- **Your flow stays yours:** confirm → pick the goods → create the voucher → set «Изпратена» by hand from the order's menu. The program **never** sets «Изпратена» by itself. A voucher can be **created** only while the order is `confirmed`; after you mark it shipped the block still shows the number, the print button and the cancel button, but creating is no longer offered. Many orders at once is **not** part of this version (version 2).

### 15.1 What I read, and where the code disagreed with this task's brief

| # | The brief says | The code says (V) | Consequence |
|---|---|---|---|
| 1 | "decide the shipments domain for this stage" | §6 (+ §6.1–§6.8, §12) already is that design and the owner decided Q1–Q8 on 2026-11-25. | This section refines §6; it does not replace it (§15.2 lists the changes). |
| 2 | "a per-courier «Товарителници» setting, manual by default" | §6.4 / §0 make the one-click block the only mode, always shown for BOX NOW. There is no per-courier mode, and no non-environment option in the settings code. `CourierDescriptor::fields()` returns `CourierField`s that are **all per environment** (`couriers.<code>.<env>.<field>`; kinds `TEXT`, `SECRET`, `HOST` only). | A new small mechanism for per-courier options (choice / yes-no / text, not per environment) is needed: §15.6. The one-click block moves behind the setting. |
| 3 | "bulk create from the orders list" | `OrderResource` registers **no bulk action at all** (its docblock: "D1: strictly read-only", `OrderResource.php:236`, `:491`). | **Out of scope (owner, version 2).** `ShipmentService::create()` stays callable per order (one order id, one staff id, one source) so a later bulk can call it; nothing for bulk is built or designed here. |
| 4 | "amounts from the order snapshot in integer cents" | V: `orders.*_minor` and `payments.amount_minor` are integers; `ShipmentRequest` already holds `goodsValueMinor` and `cashOnDeliveryMinor` as ints. The **COD amount** is the order's **pending `cash_on_delivery` payment**, not `total_minor`: order editing in `placed` / `confirmed` reissues that payment (`OrderEditor`, `Order::assertEditable()`). | The COD amount is read from the payment row at click time and stored on the shipment (§15.3). A later order edit would silently disagree with the voucher: §15.7 closes that. |
| 5 | "Shipment request fields" | `ShipmentRequest` (built) has **one** weight, **no** parcel list, size, e-mail, origin, options, `serviceCode` is mandatory and non-empty. `CreatedShipment` has one tracking number plus `parcelIds`. | `ShipmentRequest` / `CreatedShipment` are widened (§15.3, additive; the existing constructor stays valid). BOX NOW has no service: the constant `locker` is sent as `serviceCode`. |
| 6 | "origin: contact + locationId (warehouse)" | The settings page (§5, built in COUR-1a) has **no** sender profile and no warehouse. BOX NOW's fields are `api_host`, `partner_id`, `client_id`, `client_secret` only. | Sender profile and default warehouse are part of COUR-3a (§15.6). |
| 7 | "phone (+359…)" | `orders.phone` is made E.164 by `PhoneNumbers::e164()` at checkout **but falls back to the raw text when it cannot parse** (`CheckoutController.php:162`). `PhoneNumbers::parse()` knows `isFixedLine`. | The service re-parses the phone before any call; a non-mobile or unparsable number is refused locally (`phone_invalid`), no request is sent. |
| 8 | "contactEmail" | `orders.recipient_email` exists (ACC-3c; always filled: the buyer's e-mail when no second one was given). | Use `recipient_email`, not `email`. |
| 9 | "destination.locationId = the locker id" | `order_pickup_points.point_id` is OUR point id (a snapshot row written at placement); `shipping_pickup_points.external_ref` is the courier's reference. An order with a typed (described) point has **no** snapshot row. | The locker comes from our table through `point_id`; an order without a row cannot use one click until staff choose a locker (§15.5). VERIFY that BOX NOW's `locationId` equals the locker list's `id`, which is what we store in `external_ref` (§15.12 BN-13). |
| 10 | "«Изпратена» after voucher creation" | `OrderStatusChanger::ship()` runs `guardBankTransferSettled()` and can refuse (an unpaid bank-transfer order). | **Dropped (owner).** «Изпратена» is never set by a voucher; it stays the existing manual action in the order's dropdown, with its guard (§15.7). |
| 11 | "tracking number on the order, M3 mail" | `orders.tracking_number` has **readers only** (admin infolist, account area, privacy export); no writer; `TRACKING_RECORDED` exists and is unused. **M3 is not built.** The account area prints the number and the courier name, no link. | The writer (§6.6; **decided**, owner 2026-11-30: `OrderTrackingRecorder`) is the first stage here; the link is built by one helper now; the mail stays M3's (§15.7). |
| 12 | "queue / scheduler" | `QUEUE_CONNECTION=database`, `CACHE_STORE=database`, the persistent NSSM worker (CLAUDE.md). `Cache::lock` therefore works across processes; **a cached token would sit in the `cache` table in clear text.** | Locks are comfort only (the unique index is the guard, §15.4); the BOX NOW token is encrypted before it is cached (§15.8); every stage that changes a job class ends with `php artisan queue:restart`. |
| 13 | "order number to BOX NOW" | Order ids are plain integers (`49`, `17`), so the reference `"<orderId>-<attempt>"` of `ShipmentRequest` is short and readable (e.g. `49-1`; **owner decision 2026-12-01: not `49#1`**, because the order number goes into a URL path for the order's labels). | Sent as `orderNumber` as it is; it must be unique at BOX NOW (a reused one is `P410`, §15.4). Allowed characters: BN-12. |
| 14 | "the `ShipmentGateway` contract" | `track()` and `trackingUrl()` are part of the interface, but BOX NOW tracks by webhook (COUR-3b). | BOX NOW's `track()` returns `[]`; `trackingUrl()` moves to its own small port so manual mode works for couriers that have no gateway yet (§15.7). |

### 15.2 What changes in §6 / §12, in one place

| Where | Was | Now |
|---|---|---|
| §6.4, §12 COUR-3a row | the BOX NOW block is always there | the block is shown only when the courier's **«Товарителници» = «С един клик»**, the courier is enabled and its gateway is installed |
| §6.3 step 2 | "a shipment in `requesting | created | unknown | cancel_requested` exists → return it" (app check + `(order_id, attempt)` unique) | the same check **plus a database guard**: a generated `live_key` column with a unique index, so a second live shipment for one order is impossible even if the lock and the check are bypassed (§15.4) |
| §6.1 `request_snapshot` | redacted, personal data kept for 90 days | recipient contact fields are **not stored at all** (the order is their source); the response snapshot is a **whitelist** (§15.3) |
| §6.4 «Промени» | "locker via the same picker; order revised" | the locker change also rewrites `order_pickup_points` (our point id), not only `reviseDelivery()` (§15.5) |
| §6.4 COD | "the order's open amount" | exactly: the amount of the order's single pending `cash_on_delivery` payment, read at click time (§15.3) |
| §6.6 tracking writer | option (a) recommended, "needs a yes" | (a) is the **first stage**; the manual field uses it too (§15.7); Q4 is **decided** (owner, 2026-11-30): option (a) |
| §6.8 | three sources | `ShipmentUnknownOutcomeSource` and `CourierAuthFailedSource` in COUR-3a; `ShipmentStuckSource` stays with COUR-3b/5 (it needs carrier events) |
| §6.4 / §5 «Маркирай като изпратена при създаване» (the Q2 switch) | a per-courier option, default off | **dropped**: nothing in COUR-3a sets «Изпратена» |
| §6.4 «Create» in `shipped` | not stated | creation only in `confirmed`; in `shipped` the block is shown for number, print and cancel (§15.5) |
| §6.5 bulk, §12 | bulk create + merged PDF in COUR-3a | **removed** (version 2) |
| §12 | one COUR-3a task | six small tasks (§15.9) |
| Shipping §6.4 / order-editing §3 (E6) | to be amended "in COUR-3" | amended in the stages that build the matching code (3a.1 and 3a.4), as §6.3 and §6.6 say |

### 15.3 The shipments domain for this stage (decisions)

**D1. Tables: those of §6.1, with these changes** (names ≤ 64 chars, explicit, rule 5; checked with a length test in the migration task).

| Table | Change to §6.1 | Why |
|---|---|---|
| `shipments` | add `live_key` varchar(40) **stored generated**: `CASE WHEN state IN ('requesting','created','unknown','cancel_requested') THEN order_id END`; unique `shp_one_live_uq (live_key)` (several NULLs are allowed in a unique index) | rule 2: "one live shipment per order" as a real constraint. MySQL/MariaDB and SQLite (3.31+) both support a stored generated column; the migration task proves it on MySQL with `SHOW CREATE TABLE` and on the SQLite test database. A collision is read with the **SQLSTATE 23000 + driver code (1062 / 19)** pattern of rule 3, never by message text |
| `shipments` | `state` gets a CHECK (`requesting,created,cancel_requested,cancelled,failed,unknown`); `cod_minor`, `declared_value_minor`, `weight_grams` get `>= 0` CHECKs | rule 2 |
| `shipments` | `declared_value_minor` is the **`invoiceValue` as sent**: the full order total for a COD order (equal to `cod_minor`), `0` for a prepaid order | the plugin sends `invoiceValue = amountToBeCollected` for COD and 0 for prepaid; followed until BOX NOW answers (BN-4); it is **not** an insurance value |
| `shipments` | `options` json: `{"size_codes":[2],"origin_name":"…"}`; no contact data | |
| `shipments` | `request_snapshot`: the request **without** `recipient/destination contact fields` (name, phone, e-mail), **without** any token or header, with the amounts as sent, the locker's `external_ref`, the origin id, the reference | the order already holds the contact data; a second copy is more personal data than needed and would need blanking at anonymisation. The 90-day prune (§11) stays for the rest |
| `shipments` | `response_snapshot`: **a whitelist** of keys only: `id`, `parcels[].id`, `status`, error `code`, error field names; nothing else is stored | an unknown response field can never leak into the table |
| `shipment_parcels` | as §6.1; `size_code` is BOX NOW's 1 / 2 / 3 | |
| `shipment_events` | built **now** (cheap): `source` is `staff` or `system` in COUR-3a (the webhook / poll sources arrive in COUR-3b); one row per state change (`created`, `failed`, `unknown`, `resolved_created`, `resolved_not_created`, `cancel_requested`, `cancelled`, `label_stored`); `dedupe_key` = `<shipment id>:<transition>:<attempt of the transition>` | gives the status history now, an audit trail the order page can show, and the table R4b and the webhooks will join on |

**D2. Money.** Amounts live as integer minor units in `orders`, `payments` and `shipments`. They are converted **only at the adapter's edge**, by one function that prints an integer as a decimal string with two decimals (`1250` → `"12.50"`) without floating point. The currency is checked first: the adapter declares the currencies it accepts (BOX NOW: `EUR`, VERIFY BN-4) and a different order currency is refused locally (`currency_unsupported`). No default currency is hardcoded (rule 8).

**D3. Where each value comes from at click time** (the service reads the order and builds the `ShipmentRequest`; the Shipments package never imports `Order`, rule 9):

| BOX NOW field | Source |
|---|---|
| `orderNumber` | the courier option `order_number_prefix` (default empty; letters and digits, at most 8; on a test site e.g. `TEST`, so test numbers never collide with real ones) + the reference `"<orderId>-<attempt>"` = e.g. `TEST49-1`. Unique at BOX NOW (a reuse is `P410`). **One helper builds it** (`BoxNowDeliveryRequest::orderNumber()`): the prefix is validated and the whole value must match `[A-Za-z0-9_-]{1,64}` (it goes into a URL path). `Shipment::reference()`, the database and the Shipments package keep the unprefixed reference. The service passes the prefix in `ShipmentRequest::options['order_number_prefix']`, and to `findByReference()` / `labelForReference()` as their optional `$prefix` |
| `invoiceValue` | **COD order:** the full order total, equal to `amountToBeCollected` (the pending COD payment's amount). **Prepaid order:** `0`. This is what the BOX NOW plugin sends; it is followed **until BOX NOW answers** whether `invoiceValue` must equal `amountToBeCollected` (BN-4). It is computed inside the BOX NOW adapter from `cashOnDeliveryMinor`; `ShipmentRequest::goodsValueMinor` (the existing field) is still passed by the core and is **not** what BOX NOW's `invoiceValue` is built from |
| `paymentMode`, `amountToBeCollected` | the order's **only** pending `cash_on_delivery` payment → `cod` and its `amount_minor`; any other order → `prepaid` and `0`. More than one pending COD payment, or a COD payment already confirmed: refused (`cod_state_unclear`), staff look at the order |
| `origin` | the shop's sender profile (name, phone, e-mail from settings) + `locationId` = the warehouse chosen in «Промени» or the default one from settings |
| `destination` | `Order::recipientFullName()`, `orders.phone` (re-parsed, must be a mobile; sent international, `+359...`, else `P405`), `orders.recipient_email`, `locationId` = the courier reference of OUR point `order_pickup_points.point_id`. BOX NOW's optional `notifyOnAccepted` is **not used** |
| `items[]` | **one item per parcel** (owner, 2026-12-01): `id` = `"<reference>-<seq>"` (unique in the shop, e.g. `49-1-1`), `name` = the neutral text `Order <orderId>` (**no product names, no personal data**), `id` carries the prefixed number (`TEST49-1-1`), `value` (a string with exactly two decimals; **BOX NOW asks for the real value of every parcel**) = `invoiceValue` for the single COD parcel, and for a prepaid parcel the **real goods value** `ShipmentRequest::goodsValueMinor` (`"0.00"` only when there is none; several parcels share it, remainder to the first ones; BOX NOW's own prepaid example has `invoiceValue` `"0.00"` and an item value `"15.10"`), `weight` a **number in kilograms**, up to 3 decimals (range 0..10^6, else `P421`; example `1.75`), taken from `orders.parcel_weight_grams` (MEAS-1), else **one documented constant** `BoxNowDeliveryRequest::FALLBACK_WEIGHT_GRAMS = 1000` (= `1`; the guide says "send 1 when unknown", BOX NOW's web page says 0: VERIFY on the Sandbox, the constant is the only place to change; **no** option for it), `compartmentSize` = the button pressed (1 / 2 / 3; required, else `P406`) |
| `allowReturn` | **`true`** since COUR-3a.6 (owner decision; BOX NOW's older guide said «always false»). There is no courier option for it (none was ever built). Returns stay the courier's and the shop's matter, see §15.16 |

**D4. `ShipmentRequest` / `CreatedShipment` are widened additively** (sketch; the existing constructor stays valid, new members have defaults):

```php
// Shipping package — new value objects, no framework
final class ParcelSpec { public function __construct(public readonly int $weightGrams, public readonly ?string $sizeCode = null) {} }
// ShipmentRequest gains (all optional): list<ParcelSpec> $parcels, ?string $recipientEmail, ?string $originRef,
//   ?string $originContactName/Phone/Email, array $options (no personal data)
// CreatedShipment already has externalId, trackingNumber and parcelIds: BOX NOW fills externalId = delivery-request id,
//   parcelIds = parcels[].id, trackingNumber = the first parcel id (VERIFY BN-10)
```

**D5. Who may create.** `created_by` is the staff id. `NULL` is reserved for a caller that acts without a staff session (none exists; a later bulk would still pass the staff member who asked). No automatic creation exists (Q3 of §13.1, still decided).

### 15.4 Idempotency, locking, and the lost response (decisions)

**Order of operations** (extends §6.3; nothing in it is dropped):
1. **Local checks, no network, no attempt row:** courier enabled; mode = one click; the order is `confirmed` (§15.5); the order is a BOX NOW locker order with an offerable point (the same `OfferablePickupPoints` rule the checkout uses, including `features.state`); the phone is a mobile; the currency is accepted; the COD state is clear. A failure here shows a Bulgarian message and creates **no** shipment row (nothing was attempted).
2. `Cache::lock("shipment:order:<id>", 30)`. A second click while it is held answers «Пратката се създава…». The lock is comfort only.
3. One short DB transaction: if a live shipment exists, return it and stop; else insert attempt = max + 1 in `requesting`. **The guards are the unique `(order_id, attempt)` and the unique `live_key`**; a unique-violation is read by SQLSTATE 23000 + 1062/19 and is turned into "return the existing live shipment", never an error to the user.
4. Outside any transaction: get the token (§15.8), send `POST /api/v1/delivery-requests` once (`HttpCall::write`, never retried by the client).
5. Classify the outcome (table below), store the response snapshot (whitelist), write a `shipment_events` row, and only then fetch the label.

**Outcome classification (the adapter returns a closed result; the service decides the state):**

| What happened | State | Safe to press again? |
|---|---|---|
| a local check failed (step 1), or the token could not be obtained, or `HOST_NOT_ALLOWED` / `INVALID_REQUEST` from our own client | no row, or `failed` if the row was already inserted | yes (nothing was sent) |
| **HTTP 2xx** with a parsable `id` and ≥ 1 `parcels[].id` | `created` | no |
| 2xx but an unparsable or incomplete body | **`unknown`** (the courier may have created it) | no |
| **4xx** (400, 401, 403, 404, 422, 429) | `failed` with a closed code (§15.6 table); a **401** is retried **once** with a fresh token before it is called `failed`, because a 401 proves the request was not processed | yes |
| **409**, or **`P410`** (BOX NOW's answer to a reused `orderNumber`, BN-2 answered 2026-12-01) | **`unknown`** (a voucher with this `orderNumber` exists, or may exist) | no; staff resolve it, or the lookup below does |
| **5xx**, `TIMEOUT`, `CONNECTION`, `TOO_LARGE` (the request may have been delivered) | **`unknown`** | no |

**What BOX NOW does with a repeated `orderNumber` is known now** (guide v1.65, BN-2, 2026-12-01): `orderNumber` **must be unique** and a reuse is answered `P410` (HTTP 400). So BOX NOW itself is a second guard against a double voucher, and `P410` on a create means a voucher with this `orderNumber` exists: the shipment is **`unknown`**, never `failed` and never "created" by guess.

**The read lookup (decision, owner 2026-12-01).** BOX NOW has `GET /api/v1/parcels?orderNumber=<our reference>` (a READ; also `parcelId`, `state`, `paymentMode`, `limit` default 50 / max 100, `pageToken`). For a shipment in state `unknown` the service (COUR-3a.4) **may run ONE such lookup**: **parcels found -> resolve as `created`** (event source `system`, `external_id` = the first parcel id, the parcel ids as found, the label fetched as usual); **none found -> the shipment stays `unknown`** for staff («Създаден е» / «Не е създаден»). One lookup, no loop, no automatic cancel; it never creates anything. The gateway method is `BoxNowGateway::findByReference()` (built in 3a.3): it returns the parcel ids and nothing else of the answer. It reads the order number of a parcel from `deliveryRequest.orderNumber` (or the top level), compares it with the **prefixed** number, and **skips parcels whose `state` is `canceled`, `cancelled`, `canceled-return` or `cancelled-return`** (v1.72 spells it with one "l"); an empty remainder is "none found". **A `P410` answer carries `parcelIds` of the existing order with that number** (v1.70): the gateway keeps the safe ones in the response snapshot as `parcel_ids`, a hint for staff and for the service, never enough alone to resolve the shipment (the lookup decides). A failed lookup (token, timeout, 5xx) leaves the shipment `unknown`.

**Resolving an `unknown` (all by staff, permission `order_manage`):** the block shows **«Неизвестен резултат при създаване на ваучер (дата, час)»**, who clicked and the same line in «Нуждае се от внимание». Two buttons:
- **«Създаден е»** → a small form takes the **parcel number(s)** from the BOX NOW portal (the only identifiers BOX NOW's label and cancel calls use: `GET parcels/{id}/label.pdf`, `POST parcels/{id}:cancel`, VERIFY BN-8/BN-10). The shipment becomes `created` (`resolved_created` event), the label is fetched, the number is written to the order **if the recorder allows a set in the order's current status** (`placed`, `confirmed`, `shipped`); in any other status the shipment is still `created`, the number is not written and the block says «Номерът не е записан в поръчката (статус …)». We do not have the delivery-request id in this case; `external_id` is the first parcel id.
- **«Не е създаден»** → `failed` (`resolved_not_created`); a new attempt is allowed.
Both write an activity-journal entry with the shipment id and carrier, never the recipient. A newer attempt cannot be started while the shipment is `unknown`; the unique `live_key` forbids it.

**Cancel timeouts:** cancelling twice cannot create anything, so a cancel that timed out leaves `cancel_requested` and the red button stays usable. The shipment is `cancelled` only after every parcel answered success (a partial result stays `cancel_requested`, shown as such).

### 15.5 Flows (decisions)

**Create, single (the one-click block).**
- **When it is offered (owner decision Q1):** the order's `carrier_code` is `boxnow` and the delivery is a pick-up point. **Creation** (the three size buttons) is offered **only in status `confirmed`** and only when no live shipment exists. In **`shipped`** (and later) the block is **still shown**: the voucher number, the green print button and the red cancel button, **but no creation button**. In **`placed`** nothing is offered (no block). In `cancelled` / `refunded` the block is shown read-only, and the cancel button only while a live voucher exists (it is how a stale voucher is closed). The owner's flow: confirm → pick the goods → voucher → «Изпратена» by hand.
- **Parcel count and size:** the three size buttons of §6.4 (1 / 2 / 3) create **one** parcel of that size. A prepaid order can have 1–10 parcels (count set in «Промени»; BOX NOW's own limit VERIFY BN-4). **A COD order always has exactly one parcel** (as in the shop today); whether BOX NOW would accept a COD order with several is VERIFY BN-3. The restriction is the shop's own, and it stays until BN-3 is answered.
- **«Промени» (before creation only):** locker, warehouse, weight, parcel count. The values travel with the click and are stored only in the shipment row it creates (no draft row, §6.4). After `created` nothing is edited: cancel, then create again (possible only while the order is `confirmed`).
- **A locker change** goes through the existing picker and server check (§4.5). It must rewrite **both** the order's delivery (`Order::reviseDelivery()`, allowed only in `placed` / `confirmed`) **and** the `order_pickup_points` snapshot (our point id, `PickupPointChoice::store()`), otherwise the next click would use the old locker. In `shipped` the locker is read-only, and so is everything in «Промени» (creation is not offered there): creation is possible only in `confirmed`, and no new order status is invented.
- An order with a **typed (described) point and no snapshot row** shows «Автоматът не е избран от списъка» and the only enabled control is the locker picker.

**Print.** A green button with the voucher number opens the stored PDF (`inline`, `no-store`, private disk, route gated by `order_manage`). The label is fetched once after creation; **if that fetch fails, the shipment stays `created`** and the button fetches it on first use (a label problem never undoes a voucher). «Печат на всички» for several parcels of one voucher uses `POST /api/v1/labels:search` (one merged PDF, a read call, retryable, VERIFY BN-7). Merged PDFs are made on demand and **not** stored.

**Cancel.** The red «Анулирай ваучера» asks for confirmation and runs one `:cancel` per parcel (`HttpCall::write`). Result: `cancelled`; the number leaves the order (via the recorder, source `shipment_cancelled`; this clear is accepted in **every** order status, including `cancelled` and `refunded`, §15.7); the order status is **not** moved; **in `confirmed`** the size buttons come back and the next click is attempt + 1 (in any other status creation is not offered, §15.5). A refusal (the parcel is already handed over or in transit; VERIFY BN-8) maps to `cannot_cancel`: «Ваучерът не може да се анулира — пратката вече е приета».

**Locker unavailable → suggestions.** Two sources of the problem:
1. **Our own table, before any request:** the point is gone, deactivated, no longer offerable, or its `features.state` is not deliverable (`only-delivery` etc.). The message is shown at once.
2. **A 4xx from BOX NOW** that points at the destination. Order of detection: the structured error field, if the answer names one (VERIFY BN-5), then the error `code`; **keyword matching on the message is the last resort** and is limited to a short, fixed list kept in the adapter, never used to decide `created` vs `failed`.

Either way the block shows «Автоматът не е наличен» and the **five nearest active lockers of the same courier**, from `shipping_pickup_points` (`carrier_code = boxnow`, `kind = locker`, `is_active`, offerable, not the current one): first those with the same `settlement_id`, then by straight-line distance from the current locker's `latitude/longitude` within about 1 km (the plugin's radius), sorted by distance. The table holds under ~1,000 BOX NOW rows, so the distance is computed in PHP after a plain `WHERE`; no index and no new column. Clicking one runs the locker change above; the staff member then presses the size button again (**never automatic**).

**Bulk: not in this version (owner, version 2).** No bulk action, no batch table, no chunked job. `ShipmentService::create()` takes an order id, a staff id and a source and does everything for one order (lock, live guard, classification, hooks), so a later bulk can call it per order without changing it.

### 15.6 Errors, messages, and the per-courier settings

**Closed error codes of the BOX NOW adapter** (stored in `shipments.error_code`, shown through `lang/bg/shipments.php` + `lang/en/shipments.php`; the adapter never returns the courier's text, a body or a URL; a numeric/short `code` from BOX NOW is stored only when it matches `[a-z0-9_.-]{1,40}`):

| Closed code | Source | Bulgarian message to staff |
|---|---|---|
| `courier_unavailable` | the token step could not reach the courier (5xx, timeout, connection lost); **new, COUR-3a.4** | «BOX NOW не отговаря. Опитайте след малко.» (proposed text; it goes into lang bg/en with 3a.5; nothing was sent, safe to press again) |
| `not_configured` | missing credentials / sender / warehouse, `P440` / `P441` (send `X-PartnerID`, the `partner_id` field) | «Липсват настройки за BOX NOW (идентификатори, склад или данни на подателя).» |
| `auth_failed` | token refused, or 401 after one refresh | «BOX NOW не прие идентификаторите. Проверете ги в «Куриери».» (also raises the attention item **once**) |
| `account_disabled` | 403, `X403` | «Акаунтът ви в BOX NOW няма право на тази операция.» |
| `rate_limited` | 429 | «BOX NOW иска да изчакате. Опитайте след минута.» |
| `account_overdue` | `P466` (403; overdue debt, not for VIP accounts) | «BOX NOW не приема нови пратки: акаунтът има просрочено задължение.» **(new, 2026-12-01)** |
| `cod_not_allowed` | `P411`, `P416` | «Наложеният платеж не е разрешен за акаунта ви в BOX NOW.» **(new, 2026-12-01)** |
| `phone_invalid` | local, or `P405` / `C404` | «Телефонът на получателя не е български мобилен номер. Поправете го в поръчката.» |
| `currency_unsupported` | local | «BOX NOW приема само поръчки в евро.» |
| `cod_state_unclear` | local | «Плащането при доставка по поръчката е неясно (няколко чакащи или вече потвърдено).» |
| `locker_unavailable` | local table, or `P402` | «Автоматът не е наличен.» + nearby lockers |
| `invalid_origin` | `P401` | «Складът не е валиден. Изберете друг в «Промени».» |
| `rejected` | `P400`, `P406`, `P408`, `P421`, and any other 4xx | «BOX NOW отказа заявката (код …). Данните не са променени.» |
| `cannot_cancel` | `P420` | see §15.5 |
| `unknown_outcome` | timeout / 5xx / 503 / 409 / `P410` on a create / bad body | «Неизвестен резултат — проверете в профила на BOX NOW.» (state `unknown`) |
| `label_unavailable` | label fetch failed | «Етикетът не е готов. Опитайте отново.» (the shipment stays `created`) |

**How BOX NOW's answer is mapped (decision, owner 2026-12-01; built in `BoxNowErrors`).** The structured BOX NOW code decides first, the HTTP status second, **matching words in the message only as a last resort** (a short fixed list: locker / apm / destination, origin / warehouse, phone) and never to choose between `created` and `failed`. The courier's text is read and discarded; only its short code is kept (lower-cased, `[a-z0-9_.-]{1,40}`; without one, `http_<status>`).

| BOX NOW | Closed code |
|---|---|
| `P401` | `invalid_origin` |
| `P402` | `locker_unavailable` |
| `P405`, `C404` | `phone_invalid` |
| `P406`, `P421`, `P408`, `P400` | `rejected` |
| `P411`, `P416` | `cod_not_allowed` (new) |
| `P420` | `cannot_cancel` |
| `P440`, `P441` | `not_configured` |
| `P466` | `account_overdue` (new) |
| `X403`, any other 403 (`P414` "not your parcel" included) | `account_disabled` |
| `P461`, `P462`, `P464`, `P465` (403 in the guide: address fields) | `rejected` (a bad request, not a disabled account; coder's reading, owner to confirm) |
| 401 | `auth_failed`, after ONE token refresh and ONE resend |
| 429 | `rate_limited` |
| `P410` on a create | `unknown` |
| 409, 5xx, 503, timeout, connection lost, too large, bad or incomplete body | `unknown` |
| any other 4xx (`P403`, `P404`, `P407`, `P409`, `P412`, `P413`, `P415`, `P422`, `P423`, `P424`, `P430`, 404 ...) | `rejected` |
| the token call fails with a 5xx, a timeout, a lost connection, a too-large answer, or a 2xx with no token | `failed` / **`courier_unavailable`** (new, COUR-3a.4; nothing was sent, safe to press again). 400 / 401 on the token call stay `auth_failed`, 403 stays `account_disabled`, 429 `rate_limited`; any other 4xx there stays `rejected` / `auth_unavailable` |
| a structured `Pxxx` code that is **not in this table** (`P403`, `P424`, an unknown one ...) | `rejected` for a 4xx; the **text is never read** for it (no keyword fallback). 401 / 403 / 429 / 409 / 5xx keep their status rule. Keywords stay only for an answer with **no** structured code at all (COUR-3a.4) |

**Local refusals (nothing is sent):** a currency other than `EUR` -> `currency_unsupported`; a COD amount above 5000.00 (BOX NOW's own limit, `P408`) -> `rejected` / `cod_limit`; a COD request with more than one parcel -> `rejected` / `cod_multi_parcel` (BN-3 is open); a missing or invalid size -> `rejected` / `size_invalid`; a phone that is not international -> `phone_invalid`; no sender or warehouse -> `not_configured`; no locker -> `locker_unavailable`. The two new closed codes, `cod_not_allowed` and `account_overdue`, get their texts in `lang/bg` and `lang/en` `shipments.php` in **COUR-3a.5**.

**The per-courier «Товарителници» setting (item 6).**
- **Mechanism (decision):** a small optional contract in the Shipping package, bound at `shipping.carrier.<code>.options` (like the descriptor), so the core lists no courier:

```php
interface CourierOptions            // optional; a courier without it has no options
{
    /** @return list<CourierOption> non-secret, NOT per environment */
    public function options(): array;
}
final class CourierOption { /* key, kind: choice|yes_no|text, list<string> values, default, label key */ }
```

  Stored as plain site settings `couriers.<code>.<key>` (`CourierSettings::key()`), read by `CourierSettings` with the default when absent or when the stored value is not in the list.
- **BOX NOW's options (COUR-3a):** `waybills` (`manual` default | `one_click`), `cod_accounting` (§ below), `order_number_prefix` (**built in 3a.3.1**: text, `[A-Za-z0-9]{0,8}`, default empty, «Представка на номера на поръчката»; a free-text kind of `CourierOption` with a pattern), `label_format` (stays out: BOX NOW has PDF and ZPL only, BN-7), and the **sender profile**: `sender_name`, `sender_phone`, `sender_email` and `default_origin` (a warehouse id). **Not options:** a default size, a default weight and «mark shipped on create» (all dropped by the owner). A missing weight uses the one constant of D3.
- **«Товарителници» values:** `manual` | `one_click`. `one_click` is offered in the form **only** when the courier has a `shipmentGateway` (BOX NOW now); a stored `one_click` for a courier whose gateway is missing behaves as `manual`. The page shows, for Econt and Speedy, «Ръчно» and the hint «Автоматично създаване ще има по-късно».
- **Warehouses:** the page loads `GET /api/v1/origins` through the same allowlisted client (a read, cached 1 h as §7.1) to fill the default-warehouse choice. If the call fails the stored id stays and the page says so.
- **Manual mode:** one optional field «Номер на товарителница» (§15.7).
- **Settings page save** is the existing «Куриери» page; its permission stays `settings_manage`; saving a changed choice writes a journal line "changed", no value for secrets (§10.1).

**COD accounting (item 7), per courier, stored in COUR-3a, sent in COUR-4.**

| Courier | Setting `cod_accounting` | Values (default first) | What COUR-3a does with it | What COUR-4 will do (**not built now**) |
|---|---|---|---|---|
| BOX NOW | `cod_accounting` | `merchant_receipt` «Касов бон от магазина в пратката» | stores it; on a COD order the block and the packing hint say: «Сложете касов бон в пратката» | nothing (BOX NOW has no receipt field) |
| Speedy | `cod_accounting` | `courier_receipt` «Касов бон от куриера» | stores it | `fiscalReceiptItems` with the VAT group setting (default «Б»), the delivery as its own line, `includeShippingPrice` off |
| Econt | `cod_accounting` | `cod_agreement` «по споразумение за наложен платеж» | stores it | `cdPayOptionsTemplate` from the profile; the items are sent too (owner's decision 2026-12-29), read through `CollectOnDeliveryRows::forOrder` |

The lists have exactly the agreed value each today: one value is a real, closed list that a later owner decision can widen. Each courier's option list is declared in its own package, so the setting appears when that package is installed.

**«Нуждае се от внимание».** `ShipmentUnknownOutcomeSource` (any `unknown`, and a `cancel_requested` older than 10 minutes) uses `NeedsAttentionItem` with the order id and no amount. `CourierAuthFailedSource` has **no order**, one row per courier (`subject` = the courier, the shape COUR-1a built): it is raised **once** when an operation ends with `auth_failed`, kept as `couriers.<code>.auth_failed_at`, and cleared by the next successful token or «Провери връзката». A failed/rejected attempt (`failed`) is shown on the order's block, not in the list: the staff member who clicked saw it.

### 15.7 Effects on the order (decisions)

**Tracking writer (item 5 and §6.6).** `OrderTrackingRecorder` in `app/Services` (option **a**), the only writer of `orders.tracking_number`: in one transaction it sets or clears the number and appends one `TRACKING_RECORDED` event (reason «Създадена товарителница BOX NOW № …», «Анулирана товарителница …» or «Ръчно въведена товарителница …»). **Setting a number, or editing it by hand,** is allowed while `placed`, `confirmed` or `shipped` and refused once `delivered`, `cancelled` or `refunded` (this widens order-editing §3 E6, as §6.6 flagged; amended in stage 3a.1). **One exception, a clear:** in **any** status, including `delivered`, `cancelled` and `refunded`, the recorder accepts a write that **only clears** the number and carries the source `shipment_cancelled` (the cancel of a live voucher, §15.5). It is needed because the order may be cancelled **first** and its voucher cancelled afterwards (Q3 below), and a voucher can be cancelled in any status where the block still shows its cancel button. A clear with any other source, and any set, stays refused in those statuses. The event is the same `TRACKING_RECORDED`, reason «Анулирана товарителница …». **It is the first stage**, because it is useful alone: the manual field and the link need it.

**Manual field.** «Номер на товарителница»: one small action on the order, visible when no live shipment exists and the status allows it. Plain text, the one rule `TrackingNumber` (`[A-Za-z0-9-]{4,64}`, SEC-5d; it was `{4,40}` for a typed number only), one number per order, correcting it is a new event. In manual mode it **creates no shipment row**: a typed number is a fact about the order, not a courier object we can cancel or print. R4b and COUR-5 join on `external_id` for created shipments and on `orders.tracking_number` for manual ones.

**The tracking link.** A new small port in the Shipping package, bound at `shipping.carrier.<code>.tracking`: `trackingUrl(string $number): ?string`, pure, **no credentials**, so it works for manual mode and for couriers without a gateway. One app helper (`TrackingLinks`) resolves it from the order's `carrier_code`; the admin order view and the account order page show a link when one exists (today they show only the number). BOX NOW's URL pattern is VERIFY BN-10. The shipped **mail** is M3's: COUR-3a only provides the number and the helper (M3's idempotency key `order.shipped:{orderId}:{tracking}` already covers a later number).

**«Изпратена» (owner decision).** It is **never set automatically**. The order's own «Маркирай като изпратена» action in the Actions dropdown stays the only way, with its existing rules and guard (`guardBankTransferSettled`). Creating, cancelling or resolving a voucher never changes the order's status. The owner will review the whole process (create, return, cancel, courier actions, accounting documents) once all couriers work, and only then optimise steps.

**Order edits while a voucher is live (decision, Q2).** A change that alters the amount or the delivery of an order with a live shipment (`OrderEditor`: lines, discount, shipping, delivery) is **refused** with «Първо анулирайте ваучера». The COD amount, the locker and the parcels are facts at the courier; silently editing the order would make them disagree and, for COD, mean the courier collects a wrong sum. Notes, the customer note, status moves, refunds and payment confirmation are unaffected. Enforcing it is a guard in the app-layer editor services, not in the Order aggregate.

**Cancelling the order (decision, Q3).** The order's «Откажи» dialog shows, when a live shipment exists, a tick «Анулирай и ваучера» (**ticked by default**). The order is cancelled **first** (its transaction does not wait for a courier); then, outside it, the voucher cancel runs, and its clear of the tracking number is accepted although the order is now `cancelled` (the recorder's one exception, above). A live shipment in state `unknown` **cannot** be cancelled through the API (its parcel ids are not known): the dialog then shows no tick but the warning «Има ваучер с неизвестен резултат — проверете го в профила на BOX NOW», and the order is still cancelled; the `unknown` row stays in «Нуждае се от внимание» until staff resolve it. If that fails, the order stays cancelled and the shipment appears in «Нуждае се от внимание» as `cancel_requested`. Never automatic and never silent. A voucher whose parcel is already in a locker is reported by `cannot_cancel`.

**Hooks:** see §15.13 (`shipment.created`, `shipment.creation_failed`, `shipment.cancelled`, `order.tracking_recorded`; `shipment.status_changed` and `shipment.cod_remitted` reserved).

### 15.8 Security (item 8)

- **Credentials:** BOX NOW's `client_id`/`client_secret` stay as built (encrypted, write-only, per environment). The stage and production credentials are separate keys: switching the environment never sends one to the other.
- **Token:** `POST /api/v1/auth-sessions` with `client_id` / `client_secret` (client credentials; the answer holds `access_token`, `token_type` Bearer and `expires_in` 3600; a read, retryable). The partner id, when set, travels as `X-PartnerID` on every later call (`P440` / `P441`). The token is cached for `expires_in − 60 s` under a key of a hash of the client id and the environment, **encrypted with `Crypt` before it goes to the cache** (the cache store is the database). The token port lives in the Shipping package (`TokenStore`, adapter-neutral); the app implements it. A token is never logged, never in a snapshot, never in a queue payload. Whether a new session invalidates the old token is **still VERIFY** (BN-11); until then one token per client id and environment is shared, and a 401 takes one fresh token and resends once. The 401 resend of a create is safe: a 401 proves the request was not processed.
- **Hosts:** unchanged. `BoxNowDescriptor::hosts()` already allows the API host (default `api-production.boxnow.bg`, `api-stage.boxnow.bg`, editable only within `boxnow.bg` / `boxnow.gr`) and the list host; the allowlist is per calling courier and refuses redirects. The paths `/api/v1/delivery-requests`, `/api/v1/delivery-requests/{orderNumber}/label.pdf|zpl`, `/api/v1/parcels` (the lookup's `?orderNumber=` goes in the query, never in the path), `/api/v1/parcels/{id}/label.pdf|zpl`, `/api/v1/parcels/{id}:cancel`, `/api/v1/labels:search`, `/api/v1/origins` pass the existing path check (`:` is allowed; `#`, `?`, a space, `..` and `//` are not; tested in COUR-3a.3). The gateway also refuses any id or reference that is not `[A-Za-z0-9_-]{1,64}` before sending. The token store (`TokenStore`) and a small cache for non-secret reads (`CourierCache`, the warehouse list) are ports in the Shipping package; the app implements them (`EncryptedTokenStore`, `LaravelCourierCache`).
- **Timeouts and retries:** create and cancel: `CallKind::ADMIN` (15 s), `HttpCall::write` (never retried by the client). Token, origins, label, `labels:search`: `HttpCall::read` (retried twice on connect errors and 502/503/504, not on a timeout). A label is binary: the 5 MB response cap is enough for a label; a merged PDF of the parcels of one voucher (at most 10) stays well under it (VERIFY the size of one label, BN-7).
- **Never a blind retry of `delivery-requests`:** by §15.4 only a 401, after a token refresh, is repeated, once.
- **Logging:** only the client's existing line (carrier, operation name, status, duration, correlation id). The service logs the shipment id, the state and the closed error code; **never a URL, body, header, name, phone or e-mail.**
- **Snapshots:** the request snapshot is stored without contact fields and without any header (§15.3); the response snapshot is a whitelist; both pass `CourierRedactor` (built in COUR-1b.1) as the last net. Pruned at 90 days (§11, `shipments:prune-snapshots`, a daily schedule entry).
- **Files:** labels are on the **private** disk (`shipments/<yyyy>/<mm>/<id>.pdf`), served only through a controller that checks `order_manage` and sends `Content-Disposition: inline`, `Cache-Control: no-store`. A label holds a name and a locker, so it is **pruned with the snapshots, 90 days after the shipment reached a final state**; a reprint after that fetches it again from BOX NOW (`label.pdf` is a read, BN-7).
- **Permissions:** create, cancel, print, manual number, resolving `unknown`: `order_manage` (as §6.7; no new permission). Courier settings: `settings_manage`. A merchant without `order_manage` sees no block and the label route answers 403.
- **Audit:** every create, cancel, resolve, manual number and locker change writes an activity-journal entry with the shipment id and carrier; never the recipient.

### 15.9 Stages (coder tasks)

Each task is small, useful alone, ends with a report and the targeted tests listed. None commits without the owner. Never the full suite; one test process at a time. Migrations: run on the dev database and read back with `SHOW CREATE TABLE` (CLAUDE.md); check for partial state before re-running a failed one (rule 6). Short names are checked before writing (rule 5).

| Stage | Goal (useful alone) | Main files | Targeted tests | Must not touch |
|---|---|---|---|---|
| **COUR-3a.1 — Tracking writer, the setting, the manual field** | `OrderTrackingRecorder` (+ amended E6 text), the `CourierOptions` mechanism, the per-courier `waybills` (default `manual`) and `cod_accounting` options on the «Куриери» page, the manual «Номер на товарителница» action, `TrackingLinks` + the port, the link in the admin and account order views. **Alone it already gives the owner the manual field and the link.** | `app/Services`, `app/Couriers/CourierSettings`, `CouriersSettings` page, `OrderResource` (one action + one infolist entry), Shipping (2 small contracts), `CourierBoxNow` (options + tracking URL) | recorder: set / manual edit allowed in `placed`, `confirmed`, `shipped` and refused in `delivered`, `cancelled`, `refunded`; a clear with source `shipment_cancelled` accepted in **every** status (also `cancelled`, `refunded`), and a clear with another source refused there; event written once; option default, unknown stored value → default, `one_click` hidden without a gateway; the field validates the pattern, one number per order; the link is built and escaped; no secret in the form | the Order package, checkout, shipments |
| **COUR-3a.2 — Shipments package and tables** | the package (aggregate, states that refuse bad transitions, repository, persistence), the tables of §15.3 with the generated `live_key`, `shipment_events`; no courier, no UI | `packages/EasyCo/Shipments`, migrations, `composer.json` path repo | each transition and each refusal; unique `(order_id, attempt)` and `live_key` both reject a second live shipment (read by SQLSTATE + driver code, **on MySQL and SQLite**); a cancelled / failed shipment allows attempt + 1; CHECKs; identifier lengths; `SHOW CREATE TABLE` read back | everything outside the package and its migrations |
| **COUR-3a.3 — BOX NOW gateway** | `ShipmentRequest` / `CreatedShipment` widened, `BoxNowGateway` (token, origins, create, cancel, label, merged labels), the `TokenStore` port (app: encrypted cache), the money edge function, the closed-error mapper, the redacted snapshots | `Shipping` contracts, `CourierBoxNow`, `app/Couriers` (token store) | recorded stage responses through a fake `CourierHttp`: every row of the §15.4 table, 401 → one refresh, money formatting without floats, currency refusal, a response with extra fields is whitelisted, no secret in any exception or snapshot, the allowlist accepts the new paths and refuses others | the service, the UI |
| **COUR-3a.4 — ShipmentService** | `ShipmentService::create / cancel / resolve`, the lock, the attempt row before the call, classification, label storage on the private disk, the tracking recorder call, hooks + Hook Reference, journal; works against a fake gateway; `create()` takes one order id + staff id + source (bulk-ready, no bulk built) | `app/Services` or `app/Shipments`, `routes` (label stream), Hook Reference doc | double click → one shipment; a concurrent pair → one (two processes against the DB); timeout → `unknown`, no second call; 4xx → `failed`, a new attempt allowed; resolve both ways; label failure leaves `created`; cancel clears the number; snapshots carry no contact field | the Order package, UI |
| **COUR-3a.5 — The order block** | the one-click block (three sizes, «Промени», locker change with the snapshot rewrite, nearby-locker suggestions, green number, red cancel, the `unknown` resolution, the COD receipt hint), the sender profile and warehouse on the settings page, `lang/bg|en/shipments.php` | `OrderResource` (the block), `CouriersSettings`, lang | the block only when mode = one click + enabled + gateway + BOX NOW locker order; **creation buttons only in `confirmed`**; in `shipped` the block shows number, print and cancel and **no** creation button; in `placed` no block; in `cancelled` / `refunded` read-only (cancel only for a live voucher); buttons disabled after `created`, enabled after cancel; the locker change rewrites both stores; suggestions are active, offerable, same courier, sorted; every closed code has a message in both languages; permission gate; the Playwright check on a real order (local) | checkout, other couriers |
| **COUR-3a.6 — Order interplay and attention** | the order-edit guard (**refuse edits while a voucher is live**); the cancel dialog tick «Анулирай и ваучера» (**ticked by default**); `ShipmentUnknownOutcomeSource`, `CourierAuthFailedSource`. **Nothing sets «Изпратена».** | `OrderResource` (cancel dialog), the order editor services, 2 sources, `AppServiceProvider` tag | an edit of lines, discount, shipping or delivery with a live voucher is refused and allowed after cancel; notes, status moves, refunds and payment confirmation are unaffected; **creating, cancelling or resolving a voucher never changes the order status**; cancel with the tick runs the voucher cancel after the order's commit, **the order is then `cancelled` and the tracking number is cleared (the recorder's `shipment_cancelled` exception), with `order.tracking_recorded` fired once** (`source = shipment_cancelled`, `number = null`); a voucher cancelled in a `refunded` order clears it the same way; a failed voucher cancel leaves the order cancelled and raises the item; auth failure raises the item once and clears | the Order aggregate |

**Hooks (item 11):** two small order-side tasks, **ORD-H1** (event context on the existing order hooks) and **ORD-H2** (Hook Reference corrections), are cut in §15.13.7; they have no courier dependency and should precede 3a.1. Every stage above also carries one hook test per event it adds (§15.13.7). **Bulk is not a stage** (version 2).

**COUR-3b (webhooks / statuses) stays after launch.** It is **not cheap and not needed now**: BOX NOW's signature scheme, the registration of the URL and the event list are unknown (Q-BN3), and in COUR-3a statuses are staff-driven. What COUR-3a leaves for it is free: the `shipment_events` table, `source = webhook`, the `carrier_status` column, and the dedupe key.

### 15.10 Hook Reference additions

**Superseded by §15.13** (the full event design: the existing order and refund hooks, the gaps, the rules, the four events built here and the two reserved).

### 15.11 Owner decisions (2026-11-30) and what is left

| Q | Decision | Where it is applied |
|---|---|---|
| Q1 | A voucher can be **created only in `confirmed`**. In `shipped` the block is still shown (number, print, cancel) but creation is not offered; in `placed` nothing is offered | §15.5, 3a.5 |
| Q2 | **Refuse** edits of lines, discount, shipping or delivery while a voucher is live | §15.7, 3a.6 |
| Q3 | The order's cancel dialog has a **ticked «Анулирай и ваучера»** | §15.7, 3a.6 |
| Q4 | **`OrderTrackingRecorder`** in `app/Services`; the waybill number is an order field shown in the admin and the account area | §15.7, 3a.1 |
| Q5 | **Bulk is out of scope** (version 2); `ShipmentService::create()` stays per-order callable | §15.5, §15.9 |
| Q6 | **Dropped**: no default size or weight options; a missing weight uses one documented constant (`FALLBACK_WEIGHT_GRAMS = 1000`, a placeholder) | §15.3 D3, §15.6 |
| — | «Изпратена» is **never** set automatically; `mark_shipped_on_create` is dropped | §15.7 |
| — | `invoiceValue` = `amountToBeCollected` = the full order total for COD, `0` for prepaid, as the plugin does, until BOX NOW answers | §15.3 D3, BN-4 |

**No owner question is open.** Already decided before and kept: mode default **manual**; no automatic creation (Q3 of §13.1); labels **A4**; snapshots **90 days**. One reminder: the weight constant (1000 g) is a placeholder, documented in the code and here until the owner picks a rule.

### 15.12 For BOX NOW: VERIFY items (partly answered on 2026-12-01 from BOX NOW's own documents, see the answers below)

| # | To verify | Needed by |
|---|---|---|
| BN-1 | API hosts and a stage account; the exact `auth-sessions` request and response (`access_token`, `expires_in`, header `Authorization: Bearer`) | 3a.3 |
| BN-2 | Does `delivery-requests` reject or de-duplicate a repeated `orderNumber` (which status, which structured error)? Is there a lookup by `orderNumber`? (Q-BN4) | 3a.3 / 3a.4 |
| BN-3 | May a COD request carry several `items`? How is `amountToBeCollected` applied then? | 3a.5 |
| BN-4 | **Must `invoiceValue` equal `amountToBeCollected` for a COD order, and may it be `0` for a prepaid one?** (we follow the plugin: equal / 0). What is `items[].value` for? Money format (string or number, decimals), the currency field and accepted currencies, weight unit, `compartmentSize` values, maximum items per request | 3a.3 |
| BN-5 | The error body: field names, the list of `code`s, the code and status for a locker that is full, closed or unknown, for an invalid origin, for an invalid phone | 3a.3 |
| BN-6 | Phone and e-mail rules (E.164 only? mobile only? e-mail required?), name length | 3a.3 |
| BN-7 | Label: formats (A4 / A6), content type, `labels:search` request shape and maximum, label size, whether it is available at once after creation | 3a.3 |
| BN-8 | Cancel: allowed states, the response, the result of cancelling twice, parcel vs delivery-request cancel | 3a.3 |
| BN-9 | `GET origins`: the shape (id, name, address, contact) and whether `origin.contactName/Number/Email` are needed beside `locationId` | 3a.3 / 3a.5 |
| BN-10 | Is the first parcel id the customer-facing and portal-visible number (the number the public tracking page takes)? **The public tracking URL is confirmed by the owner (2026-11-30): `https://boxnow.bg/?track=<number>`; whether the API's first parcel id is that number stays to verify.** | 3a.3 |
| BN-11 | Rate limits; does a new auth session invalidate the old token? | 3a.3 |
| BN-12 | Allowed characters and length of `orderNumber` (our `49-1`), and whether the customer sees it | 3a.3 |
| BN-13 | Does `destination.locationId` equal the locker list's `id` that we store in `shipping_pickup_points.external_ref`? | 3a.3 |
| BN-14 | What a locker's `state` (`boxnow-ready` / `only-delivery`) means for a **new** delivery request | 3a.5 |

#### Answers from BOX NOW's documents (2026-12-01)

Source: «Ръководство за работа с API на BOX NOW – BG v1.65» and «Webhook-Based Parcel Tracking Guide BG v1.4» (supplied by the owner). **The PDFs are not in the repository** (BOX NOW's copyright); only the facts are recorded here. **ANSWERED** = stated in the documents; **VERIFY** = still to be proved on the Sandbox.

**Access.** The partner registers with `integrationsupport@boxnow.bg` and receives `OAUTH_CLIENT_ID`, `OAUTH_CLIENT_SECRET` and `API_URL`. Two environments: **Sandbox** (test) and **production**. The public locker list: `https://locationapi-stage.boxnow.bg/v1/apms_bg-BG.json` and `https://locationapi-production.boxnow.bg/v1/apms_bg-BG.json`. The test locker is «Test Locker 1», id `5365`.

| # | Answer | Status |
|---|---|---|
| BN-1 | `POST /api/v1/auth-sessions` (client credentials) -> `access_token`, `token_type` Bearer, `expires_in` 3600. The API host is the `API_URL` the partner receives; the pre-filled `api-stage.boxnow.bg` / `api-production.boxnow.bg` stay editable within `boxnow.bg` / `boxnow.gr` | ANSWERED |
| BN-2 | `orderNumber` **must be unique**; a reuse is `P410` (400). There **is** a lookup: `GET /api/v1/parcels?orderNumber=...` (§15.4). Decision: `P410` on create -> `unknown`; one read lookup may resolve an `unknown` | ANSWERED |
| BN-3 | Not stated (several `items` are allowed in the body; how `amountToBeCollected` is applied to them is not). The shop keeps one parcel per COD order and the adapter refuses a COD request with several parcels (`cod_multi_parcel`) | VERIFY |
| BN-4 | `invoiceValue` is a **string** `"25.50"`; `paymentMode` `prepaid` or `cod`; `amountToBeCollected` a string, range **0-5000** (else `P408`); `allowReturn` boolean, **sent as `true` since COUR-3a.6** (the older guide said always `false`; the owner decided, §15.16); each item: `id` (unique in the shop, at most 100 characters; BOX NOW recommends the order number in it), `name` (at most 1000), `value` (a string with **exactly 2 decimals**; BOX NOW asks for the **real value and weight of every parcel**), `weight` (a **number in kg**, up to 3 decimals, range 0..10^6 else `P421`; example `1.75`), `compartmentSize` **1 / 2 / 3, required** (else `P406`). Contact name and e-mail: at most 255 characters. Their prepaid example: `invoiceValue` `"0.00"`, `amountToBeCollected` `"0.00"`, an item `value` `"15.10"`. The fallback for an **unknown weight is still not documented** (the older guide says send `1`, the web page `0`) -> one constant, `FALLBACK_WEIGHT_GRAMS = 1000`, **VERIFY on the Sandbox**. Whether `invoiceValue` must equal `amountToBeCollected` for COD, and whether `0` is accepted for prepaid, is **not** stated: we send equal / `0.00` and **VERIFY**. The currency is not a field of the request: EUR is assumed and checked locally (VERIFY). The maximum number of items is not stated | partly ANSWERED; weight unit, `invoiceValue` rule, currency, item limit: VERIFY |
| BN-5 | The closed list of error codes (HTTP 400 unless noted): `P400` bad data, `P401` bad origin, `P402` bad destination, `P403` AnyAPM-SameAPM not allowed, `P404` bad CSV, `P405` / `C404` bad phone, `P406` bad size, `P407` bad country, `P408` bad COD amount, `P409` bad partner parameter, `P410` duplicate `orderNumber`, `P411` COD not allowed, `P412` / `P413` / `P415` returns not allowed or bad return destination, `P416` COD to an address not allowed, `P420` cannot cancel, `P421` bad weight, `P422` / `P423` address / locker lookup, `P424` bad region, `P430` AnyAPM confirmation, `P440` ambiguous partner (send `X-PartnerID`), `P441` bad `X-PartnerID`, `P442` limit > 100; **403:** `X403` account deactivated, `P414` not your parcel, `P461` / `P462` / `P464` address fields, `P465` no address check, `P466` overdue debt (not for VIP); **503** service unavailable. Mapping: §15.6. The **exact JSON shape** of an error body is not in the documents: the adapter reads `code`, `error.code` and `errors[0].code`, and the field names from `errors[].field` | ANSWERED for codes; body shape VERIFY |
| BN-6 | Phone **international**, `+359 ...` (else `P405`). Whether the e-mail is required is not stated: both contacts are sent and the adapter refuses a request without a recipient e-mail. Name length: not stated | partly ANSWERED |
| BN-7 | Labels: `GET /api/v1/parcels/{id}/label.pdf\|zpl` (one parcel); `GET /api/v1/delivery-requests/{orderNumber}/label.pdf\|zpl` (**all parcels of one request**: this is the per-request label, so no merging and no `labels:search` is needed); `POST /api/v1/labels:search` also exists (shape not recorded, not used). **PDF and ZPL only: no A4 / A6 choice is documented**, so the `label_format` option of §15.6 stays out until BOX NOW says more. Whether a label is ready at once, and its size, are not stated (the 5 MB cap applies) | ANSWERED for paths; formats and readiness VERIFY |
| BN-8 | `POST /api/v1/parcels/{id}:cancel`. Cancelling an already cancelled parcel **has no effect** (safe to repeat). **Only the states `new` and `undelivered` can be cancelled**, else `P420`; `404` = not found. Cancel is **per parcel** (there is no cancel per delivery request). `PUT /api/v1/delivery-requests:{orderNumber}` can update **only** `allowReturn` (not used) | ANSWERED |
| BN-9 | `GET /api/v1/origins` (`locationType` `warehouse` or `any-apm`) and `GET /api/v1/destinations` exist. The item shape is not recorded; the adapter keeps `id`, `name`, address line and type. The request example has `contactNumber`, `contactEmail`, `contactName` and `locationId` for the origin: all four are sent, the contact from the sender profile | partly ANSWERED; shape VERIFY |
| BN-10 | **ANSWERED (OpenAPI v1.72):** create answers `200` `{"id": "<request id>", "parcels": [{"id": "<10 digits>"}]}`; `referenceNumber` (older guide) is still accepted, `id` wins. **The parcel id is the number "needed for the label and for tracking"**: it is the waybill number (`orders.tracking_number`) and what the public tracking page takes. Whether the page URL stays `https://boxnow.bg/?track=<number>` is the owner's confirmed pattern | ANSWERED |
| BN-11 | Token life 3600 s. Rate limits, and whether a new session invalidates the old token: not stated | VERIFY |
| BN-12 | `orderNumber`: unique; BOX NOW **recommends a unique number (a timestamp suffix)** and the order number also in `items[].id`; our `<prefix><orderId>-<attempt>` is unique by construction (the attempt grows). Allowed characters and length are not stated: ours is plain ASCII, kept to `[A-Za-z0-9_-]{1,64}` because it goes into a URL path. Whether the customer sees it: not stated | partly ANSWERED |
| BN-13 | Not stated. `destination.locationId` is sent as the locker list's `id` (what we keep in `external_ref`); the test locker is `5365` | VERIFY on the Sandbox |
| BN-14 | Not stated | VERIFY |

**Parcel states.** OpenAPI **v1.72** (the one that wins): `new`, `in-transit`, `expired-return`, `returned`, `in-final-destination`, `delivered`, `lost`, `canceled` (single "l"), `missing`. The older guide (v1.65) listed `new`, `in-transit`, `in-depot`, `final-destination`, `delivered`, `expired-return`, `returned`, `cancelled`, `cancelled-return`, `wait-for-load`, `lost`, `missing`: **both spellings are read** wherever a state is compared.

**Testing (BOX NOW support, via the owner, 2026-12-01).** The stage has only a few test lockers; support advised to **test on production and cancel the parcel afterwards**. So a production test uses a real account, a real (cheap) parcel and the cancel button; a test site sets `order_number_prefix` (e.g. `TEST`) so its numbers never collide with real ones.

**Webhooks (record only, for COUR-3b; nothing is built).** CloudEvents JSON, type `bg.boxnow.parcel_event_change`, `subject` = the parcel id, `data` = `{parcelId, parcelState, parcelReferenceNumber, orderNumber, event, eventLocation?, customer {name, email, phoneNumber}, time}`; **read `event`, not `parcelState`**. v1.72 `event` values: `new`, `delivered`, `expired`, `returned`, `in-depot`, `final-destination`, `canceled`, `accepted-for-return`, `missing`, `accepted-to-locker`, `lost`. The customer phone field is `phone` in v1.72 and `phoneNumber` in the BG guide: **accept both**. **One URL per partner**, configured by BOX NOW, public HTTPS. **Authentication (corrected 2026-12-01):** a public URL, or authentication **by URL parameters**; BOX NOW support told the owner there is **no custom header**, so COUR-3b authenticates with **a secret in the URL**, which is never written to a log (nor to the access log line or an exception). v1.72 also shows `datasignature` (HMAC SHA256 of `data`); **the key is unknown: ask BOX NOW** before relying on it. Retries after 5 min, 10 min, 1 h, 2 h and the last at 24 h; failed ones are re-sent in order; de-duplicate with `data.time`. **The payload carries customer personal data: it is never stored** (COUR-3b keeps the event, the parcel id, the time and the state only). This answers the signature, registration and event-list part of Q-BN3; COUR-3b stays after launch.

### 15.13 Hooks (domain events) for later modules

**Why:** the owner wants order documents, the N-18 audit file, reports and tracking pixels to be separate modules that **react** to facts, never code that sits inside the courier or order code. This section supersedes §15.10 and the hook lines of §6.7 (those listed `shipment.created` / `shipment.cancelled` only).

#### 15.13.1 What already exists (V)

- **The mechanism.** `EasyCo\Extensibility` (`Hook::fire()` for actions, `Hook::apply()` for filters, `HookRegistry`). Actions are **contained** (P8a, hooks doc §4): every listener runs in its own `try/catch`, a throw is logged without the arguments and the next listener still runs; the caller never sees it. Hooks are fired from `app/` only, never from a domain package (CLAUDE.md rule 10), **after the transaction closed** (V: `OrderStatusChanger.php:416-438`, `ShippingZoneWriter::create()`). Listeners run **synchronously**; the only real listener today is `SendOrderConfirmation`, which merely dispatches a queued job.
- **Order and refund facts that are already hooks** (rows in the Hook Reference of `extensibility-design-and-hooks.md` §3):

| Fact a document / the audit file needs | Existing hook | What the payload gives | Verdict |
|---|---|---|---|
| order placed | `order.placed(Order)` | the aggregate | covered |
| any status change | `order.status_changed(Order, from, to)` | both statuses, the order after the change | covered, no actor, time or reason |
| cancelled (before the goods left) | `order.cancelled(Order, ?reason)` | the reason text | covered; no previous status, no actor, no time |
| **refused whole order** (the parcel came back) | **none of its own.** The model has no separate "refused" status: a refusal is a cancellation **from `shipped`** (order-lifecycle §1: `cancelled` = called off, refused or lost). It fires `order.status_changed(shipped → cancelled)`, `order.returned` and `order.cancelled` in **one call** | see the three | **derivable, not a gap in events**; a gap in correlation (G1) |
| partial or full return | `order.returned(Order, Transaction)` | the REFUND `SaleLine`s the call wrote: quantity, amount, `priceableId`, `originatingSaleLineId` (the line returned) | covered for lines, quantities and amounts; no reason, actor or time |
| refund decided | `order.refund_recorded(Order, PaymentRefund)` | amount, `channel` (cash / bank), breakdown, reason, `refundedBy`, status, `paymentId` (the payment method is one read away) | covered; **`PaymentRefund` has no "recorded at" date** (G3) |
| refund paid out / cancelled | `order.refund_paid_out`, `order.refund_cancelled` | `paidOutAt`, reference, by whom / `cancelledAt`, reason | covered |
| payment received, receipt, mismatch | `order.payment_confirmed`, `order.payment_receipt_recorded`, `…_corrected`, `…_mismatch_accepted` | the payment / receipt aggregates | covered |
| order edited, anonymised | `order.edited(Order, revision)`, `order.anonymised(orderId)` | | covered |

#### 15.13.2 Gaps, each with its fix

| # | Gap | Fix | Task |
|---|---|---|---|
| G1 | The status, return and refund hooks carry **no "when / who / why" and no id of the history row**, and the three hooks of one refusal cannot be tied together. A document module would query `order_events` and guess the row. | A small plain value `HookEventContext` (`eventKey` = the `order_events` row id as `oe:<id>`, `occurredAt`, `staffId` (id, not name), `reason`) added as a **trailing** argument to `order.status_changed`, `order.returned`, `order.cancelled`, `order.refund_recorded`, `order.refund_paid_out`, `order.refund_cancelled`. The same context object goes to every hook of one call, so one refusal is one `eventKey` seen three times. Extra trailing arguments change nothing for the one existing listener (it takes fewer parameters), and no signature is removed. | **ORD-H1** |
| G2 | "Refused" has no event of its own. | **None added** (a second event would duplicate three). The Hook Reference gets one sentence: refused = `order.status_changed` with `from = shipped`, `to = cancelled`, plus `order.returned`. | ORD-H2 (docs) |
| G3 | `PaymentRefund` has no recorded date (V: no such accessor). | Solved by G1: `occurredAt` of the context. No change to `PaymentRefund`. | ORD-H1 |
| G4 | Existing hooks pass **aggregates** (`Order`, `PaymentRefund`), which a queued job should not serialise. | A documented rule: a listener passes **ids** to its job (`$order->id()`, `$refund->id()`), exactly as `SendOrderConfirmation` does. The new shipment hooks pass a plain, serialisable snapshot (below). | ORD-H2 (docs) |
| G5 | The Hook Reference row of `order.payment_confirmed` still says "the exception propagates, per §4", but §4 (P8a) says actions are contained. | Correct the row. | ORD-H2 (docs) |
| G6 | A refund's **method**: only the channel is on the refund. | Not a gap: the payment method is `Payment` by `paymentId()`; documented in the row. | ORD-H2 |

Nothing else is missing for documents or the N-18 file: **cancelled, refused, partially returned (lines, quantities, amounts) and refunded (channel, amount, date through the context)** are all covered once ORD-H1 is in.

#### 15.13.3 Rules for every new hook (R1–R7)

1. **Fired by the app layer** (`ShipmentService`, `OrderTrackingRecorder`, later the R4b importer), never by the `Shipments` package or an adapter.
2. **After commit, always.** The firing is wrapped in `DB::afterCommit()`: with no transaction open it runs at once; inside an outer transaction (a test, a future caller) it waits for the outermost commit and is **dropped on a rollback**. The service itself never holds a transaction across a courier call (§6.3), so a hook can never describe something the database does not hold.
3. **Once per fact, and safe to receive twice.** Each hook carries `eventKey`: the id of the history row written in the same transaction (`shpe:<id>` from `shipment_events`, `oe:<id>` from `order_events`). The key is unique and stable. Listeners **must** key their work on it (a queued job can be retried; a module can be registered twice).
4. **A failing listener changes nothing.** The registry already contains a throw (P8a). The admin action has finished before the hook fires.
5. **A slow listener must not hold the request.** PHP cannot bound a synchronous listener, so the rule is: **a listener validates and dispatches a queued job, nothing else** (the `SendOrderConfirmation` pattern). A listener that does real work inline fails review. The queue is the database queue; after changing a job class `php artisan queue:restart` is run (CLAUDE.md).
6. **Payload = ids and a plain snapshot.** Never credentials, a token or a header. **No recipient name, phone or e-mail**, no address: a listener that needs them reads the order by `orderId` through the order's own reader and gets the anonymised values automatically after retention (§11). Staff are ids, not names.
7. **Registered in `HookRegistry` and written in the Hook Reference in the same commit** as the call site (CLAUDE.md rule 10); a small test fails when a `shipment.*` / `order.tracking_recorded` name is fired in `app/` and has no row in the document.

**The two plain payload values** (sketch; both are `final readonly`, JSON-serialisable, no framework):

```php
// app/Hooks — shared by the order hooks (ORD-H1) and the shipment hooks
final readonly class HookEventContext { public string $eventKey; public DateTimeImmutable $occurredAt; public ?string $staffId; public ?string $reason; }

// Shipments package — the only thing a shipment hook passes about the shipment
final readonly class ShipmentSnapshot {
    public string $id; public string $orderId; public string $carrierCode; public int $attempt; public string $reference;
    public string $state;                 // created | failed | unknown | cancelled
    public ?string $externalId; public ?string $trackingNumber;
    public string $destinationKind; public ?string $destinationRef;   // a locker reference is a public location, not personal data
    public ?int $codMinor; public string $currency; public ?int $declaredValueMinor;
    public int $weightGrams; public int $parcelCount;
    /** @var list<array{seq:int, externalParcelId:?string, trackingNumber:?string, sizeCode:?string, weightGrams:int}> */
    public array $parcels;
    public ?string $errorCode; public ?string $createdBy; public DateTimeImmutable $createdAt;
}
```

#### 15.13.4 The events built in COUR-3a

| Hook (`Hook::fire`) | Signature | Fires when | Does **not** fire when | `eventKey` |
|---|---|---|---|---|
| **`shipment.created`** | `(ShipmentSnapshot $shipment, string $source, HookEventContext $ctx)`; `$source` = `click` \| `resolved` (a later bulk would add `bulk`) | the shipment reached `created` and was committed: a size button, or staff resolving an `unknown` as «Създаден е». One call **per shipment**, with all its parcels in the snapshot | a refusal, `failed`, `unknown`; **not held back by a label failure** (the label is a separate step); creating a voucher never touches the order's status | `shpe:<id>` of the `created` / `resolved_created` event |
| **`shipment.creation_failed`** | `(ShipmentSnapshot $shipment, string $outcome, string $source, HookEventContext $ctx)`; `$outcome` = `failed` \| `unknown`; `$source` = `click` \| `resolved` | an attempt row existed and ended `failed` or `unknown`, **and** when staff resolve an `unknown` as «Не е създаден» (`failed`, source `resolved`). `errorCode` in the snapshot is a **closed code** (§15.6), never the courier's text | a local refusal before any row (bad phone, locker gone, COD unclear): nothing was attempted, the admin sees a message only | `shpe:<id>` |
| **`shipment.cancelled`** | `(ShipmentSnapshot $shipment, HookEventContext $ctx)` | every parcel answered cancel and the shipment became `cancelled`. `ctx` holds who and when | a partial or timed-out cancel (state `cancel_requested`: no fact yet); a refused cancel | `shpe:<id>` |
| **`order.tracking_recorded`** | `(string $orderId, ?string $carrierCode, ?string $number, ?string $previous, string $source, ?string $shipmentId, HookEventContext $ctx)`; `$source` = `manual` \| `shipment_created` \| `shipment_cancelled` | `OrderTrackingRecorder` committed a **change** of `orders.tracking_number`: a number typed in **manual mode** (the "waybill number entered manually" event), a number set by a created voucher, a number cleared by a voucher cancel (accepted in **every** order status, also `cancelled` / `refunded`, as the recorder's one exception), or a manual correction (only in `placed`, `confirmed`, `shipped`). This is the **order-side** fact, because manual mode creates no shipment row | the same number written again (no change); a refused write (a set or a manual edit in `delivered` / `cancelled` / `refunded`) | `oe:<id>` of the `TRACKING_RECORDED` event |

**Why `order.tracking_recorded` and not `shipment.waybill_entered`:** in manual mode there is no shipment, so a shipment hook could not fire; and the recorder is the one place that writes the number, so one hook there covers manual entry, creation and cancellation without a second code path. A module that wants "a voucher was made" listens to `shipment.created`; one that wants "the order now has / lost a tracking number" (a tracking pixel, the shipped mail M3) listens to `order.tracking_recorded`.

**Label printed: not built, on purpose.** The server only knows a label was **opened** (an inline PDF); it cannot know it was printed, and every reprint would fire it. The history row `label_stored` in `shipment_events` records that the file exists. A `shipment.label_opened` hook can be added later if a module really needs "who opened it".

#### 15.13.5 Reserved, not built, not fired in COUR-3a

| Hook | Signature (fixed now so modules can plan) | Owner stage |
|---|---|---|
| `shipment.status_changed` | `(ShipmentSnapshot $shipment, ?string $from, string $to, string $source, HookEventContext $ctx)`; `$source` = `webhook` \| `poll` \| `staff`; fired once per **forward** change of `carrier_status`, after commit, `eventKey` = `shpe:<id>` | COUR-3b (BOX NOW webhooks), COUR-5 |
| `shipment.cod_remitted` | `(ShipmentSnapshot $shipment, CodRemittance $remittance, HookEventContext $ctx)`; `CodRemittance` = `reportId`, `collectedMinor`, `feeMinor`, `netMinor`, `remittedOn`; fired by the **R4b importer** once per shipment per courier report line, `eventKey` = `rem:<reportId>:<externalId>` | R4b (§9.2) |

**The link to R4b.** `shipment.cod_remitted` is the courier-side fact ("the courier paid us for shipment X in report Y"). The **money fact for the order** is not duplicated: the R4b importer confirms the order's COD payment through the existing `OrderPaymentConfirmer`, which already fires `order.payment_confirmed`. The facts R4b needs are already in the design: `shipments.external_id`, `shipment_events.cod_collected_minor`, and `shipment_events.source`. A reserved hook is **not** added to the Hook Reference table (the table lists call sites that exist); it is listed here until it is built.

#### 15.13.6 Hook Reference rows to add (same commit as the code)

| Hook | Type | Fired from | Signature | Purpose |
|---|---|---|---|---|
| `shipment.created` | Action | `App\Shipments\ShipmentService::create()` / `::resolveUnknown()` (source `click` / `resolved`), after commit | `(ShipmentSnapshot, string $source, HookEventContext)` | A voucher exists. One call per shipment with its parcels. No listener registered. Listeners key on `$ctx->eventKey` and dispatch a queued job. |
| `shipment.creation_failed` | Action | `App\Shipments\ShipmentService::create()` (`failed` / `unknown`), after commit; the staff move «Не е създаден» is not built yet | `(ShipmentSnapshot, string $outcome, string $source, HookEventContext)` | An attempt ended `failed` or `unknown`; closed error code only. No listener registered. |
| `shipment.cancelled` | Action | `App\Shipments\ShipmentService::cancel()`, after commit | `(ShipmentSnapshot, HookEventContext)` | A voucher was cancelled at the courier. No listener registered. |
| `order.tracking_recorded` | Action | `App\Services\OrderTrackingRecorder`, after commit | `(string $orderId, ?string $carrierCode, ?string $number, ?string $previous, string $source, ?string $shipmentId, HookEventContext)` | The order's tracking number changed (manual entry, voucher created, voucher cancelled, correction). No listener registered. |

ORD-H1 also edits the six existing rows listed in G1 (a trailing `HookEventContext` argument) and ORD-H2 edits the rows of G2, G4, G5, G6.

#### 15.13.7 Changes to the stage cut and the targeted tests

Two small order-side tasks are **new** (they have no courier dependency and can run before or beside COUR-3a):

| Stage | Goal | Targeted tests | Must not touch |
|---|---|---|---|
| **ORD-H1 — Event context on the order hooks** | `HookEventContext` (app) and a trailing argument on `order.status_changed`, `order.returned`, `order.cancelled`, `order.refund_recorded`, `order.refund_paid_out`, `order.refund_cancelled`; the recorder/changer return the `order_events` row ids they write so the context is built from the real row | one test **per hook**: it fires once, after commit, with the documented payload and a context whose `eventKey` is the real `order_events` row id, `occurredAt` and `staffId` match that row; a refusal (full cancel from `shipped`) gives the **same** `eventKey` on `status_changed`, `returned` and `cancelled`; a rolled-back call fires nothing; a throwing listener leaves the order change in place | the Order and Payment packages, the order flow's behaviour |
| **ORD-H2 — Hook Reference corrections** | the docs of G2, G4, G5, G6; the small "every fired `shipment.*` / `order.tracking_recorded` name has a row" test | the coverage test; no other test | code |

In the existing COUR-3a stages (§15.9) one **hook test per new event** is added to the targeted tests (each asserts: fires **once**, **after commit** (not when an outer transaction rolls back), with the **documented payload** and no personal field, with a stable `eventKey`; and that a throwing listener leaves the action done):
- **3a.1:** `order.tracking_recorded` for manual entry (`source = manual`), a correction, and the no-op (no event).
- **3a.6:** cancelling a voucher (from the order block, or by the automatic cancel of a refused `confirmed` order) fires `order.tracking_recorded` **once** (`source = shipment_cancelled`, `number = null`) although the order may already be `cancelled`; a set or manual edit in `cancelled` / `refunded` fires nothing.
- **3a.4:** `shipment.created` (`click` and `resolved`), `shipment.creation_failed` (`failed`, `unknown`, resolved-not-created), `shipment.cancelled`, and `order.tracking_recorded` with `shipment_created` / `shipment_cancelled`; no `shipment.created` after a refusal or a label failure.

**Not in COUR-3a:** `shipment.status_changed` and `shipment.cod_remitted` (reserved), a `shipment.label_*` hook, and the `shipment.request` filter of §6.7 (no real user yet).


### 15.14 COUR-3a.4 as built: the shipments service (`App\Shipments\ShipmentService`)

**Status:** built in COUR-3a.4. No UI (3a.5), no webhooks (3b), no change of an order's status. (COUR-3a.6 later made a cancel that ends in `cancelled` clear the order's tracking number: §15.16.)

**Parts.** `ShipmentService` (create, resolveUnknown, cancel, label); `ShipmentRequestAssembler` (Order -> `ShipmentDraft`, the one place that reads an order for a voucher); `ShipmentDraft` (in memory only: it holds the recipient's contact; it makes the stored snapshot and the gateway request); `ShipmentResult` (a typed result, never a raw exception for a business outcome). The port is `EasyCo\Shipping\Contracts\ShipmentVoucherGateway` (`create`, `findByReference`, `cancel`, `label`, `labelForReference`; every answer is a closed `ShipmentOutcome`), bound as `shipping.carrier.<code>.vouchers`; `BoxNowGateway` implements it and the BOX NOW provider binds it. Since COUR-3a.5 it is **also** registered as the `label` capability (the same class is bound under `shipping.carrier.boxnow.label`), which is what makes the settings page offer «С един клик» for BOX NOW (`CourierDirectory::hasGateway()`); Econt and Speedy do not have it and stay manual-only. The older exception-based `ShipmentGateway` stays unimplemented: nothing resolves the `label` binding through `ShippingProviderResolver::shipmentGateway()`, the service reads the `vouchers` binding.

**create** (`create(orderId, courier, sizeCode, originRef, sender, staffId)`):
1. *Refusals, no row, no call:* the order exists; it has no live shipment; it is `confirmed` (Q1); **the bank-transfer rule is the existing one**: `OrderStatusChanger::assertPaymentAllowsShipping()`, a thin public entry to the same private `guardBankTransferSettled()` that `ship()` runs (not a copy); the courier is installed, enabled, has a bound voucher gateway and readable credentials; the order is a locker order of THIS courier (a row in `order_pickup_points` with the courier's `external_ref`, kind `locker`); the phone is a valid, non-fixed-line number (`PhoneNumbers`); the COD state is clear; the size is `1`-`99` as digits (the courier decides which sizes it accepts). Refusal reasons are the constants of `ShipmentResult` (`order_not_confirmed`, `bank_transfer_unpaid`, `courier_not_ready`, `not_configured`, `not_a_locker_order`, `phone_invalid`, `cod_state_unclear`, `order_incomplete`, `bad_size`, `already_live`, ...).
2. *The attempt, in ONE short transaction:* attempt = next free number; `Shipment::request()` in `requesting`, with its **request snapshot saved BEFORE the call**: `courier`, `reference`, `order_number_prefix` (empty string when none), `order_number` (= prefix + `Shipment::reference()`), `size_code`, `currency`, `cod_minor`, `declared_value_minor`, `goods_value_minor`, `weight_grams`, `destination_ref`, `origin_ref`. **No name, phone, e-mail, token or header.** The chosen size lives in this snapshot, in `options.size_codes` and in `shipment_parcels.size_code`: **no schema change**. If the database guard refuses (`live_key`, SQLSTATE 23000 read in the repository) the result is the typed refusal `already_live` carrying the live shipment; a taken attempt number is re-read up to three times.
3. *The call:* the gateway is called ONCE, **outside any transaction**, never retried by the service (the gateway's own single 401 refresh is its business). A gateway that throws is `unknown` (it may have reached the courier).
4. *The outcome, in ONE transaction, through the aggregate's moves:* `OK` -> `markCreated` (courier id, first parcel id as the tracking number, one `CreatedParcel` per parcel, the whitelisted response snapshot); `FAILED` -> `markFailed(closed code)` (a gateway **local refusal** such as `cod_not_allowed`, `phone_invalid`, `field_too_long` is recorded the same way, for the audit trail; its short courier code is kept in the response snapshot as `courier_code`); `UNKNOWN` -> `markUnknown`. A `created` answer with another number of parcels than asked is **unknown**, not created (the courier made something we cannot match).
5. *The tracking number* goes to the order through `OrderTrackingRecorder` (source `shipment_created`), after the shipment is committed. The recorder sets the number in `placed`, `confirmed`, `shipped` and **refuses** it in `delivered`, `cancelled`, `refunded` (a `TrackingRecordRefusedException`): the service then returns `created` with `trackingRecorded = false`; the voucher is never undone. It writes one `TRACKING_RECORDED` event and fires `order.tracking_recorded` once; writing the same number again is a no-op. It **can** also clear the number (source `shipment_cancelled`, accepted in every status): the service does **not** use that in 3a.4.
6. *Hooks* are queued with `AfterCommit` (fired after the outermost commit, dropped on a rollback), from app/ only; payload = `ShipmentSnapshot` (ids, codes, amounts, parcel ids; no contact), the source and a `HookEventContext` (`shpe:<event id>`, who, when).

**resolveUnknown(shipmentId, staffId)** - exactly ONE `findByReference` with the prefix **stored in the shipment's request snapshot** (never the current setting, so a later prefix change cannot break an old shipment). Found, not cancelled (the gateway already skips `canceled` parcels), and the number of ids equals the number of parcels -> `resolveCreated` (history row `resolved_created`, recorded as staff: a person asked; `external_id` = the first parcel id, since a lookup answer holds no request id), tracking number recorded, `shipment.created` with source `resolved`. **Nothing found, a failed lookup, or ids that do not match our parcels -> the shipment is left exactly as it is** (no state change, **no new history row**: the aggregate has no move for it and the table's CHECK lists no such transition; a log line with the shipment id and the closed code only). **An `unknown` is never turned into `failed` here.** The `parcel_ids` a `P410` answer left in the response snapshot are a hint for staff, never a result. «Не е създаден» (staff) is not built here.

**Stale `requesting` (resolveUnknown).** `resolveUnknown` also takes a `requesting` shipment, but only one that is older than `ShipmentService::REQUESTING_STALE_AFTER_SECONDS` (300 s, longer than the first call can really run: the courier may have answered while recording failed or the process died). It is first moved to `unknown` (closed code `unknown_outcome`, note `stale_requesting`, source `staff`, hook `shipment.creation_failed` with `$source` = `resolved`, journal line `requesting -> unknown`) and then looked up ONCE exactly like an unknown one. A younger `requesting` is refused as `still_requesting` and nothing is called (the UI shows it as a friendly «заявката се обработва», not as an error).

**cancel(shipmentId, staffId)** - one `:cancel` per parcel. All parcels succeeded -> `requestCancel` (when `created`) + `markCancelled`, one transaction, hook `shipment.cancelled`. Some succeeded or an answer was lost -> the shipment is `cancel_requested` (asking again is allowed and finishes it; cancelling twice is harmless at BOX NOW). **Every** parcel clearly refused (`cannot_cancel`, ...) -> **nothing changes**: no row, no state, the closed code in the result (this differs from §15.4's "write the intent first": a refusal must not strand a shipment in `cancel_requested`, which has no way back to `created`). A repeat on a `cancelled` shipment is a no-op. When it ends in `cancelled` the order's tracking number is cleared in the same transaction through `OrderTrackingRecorder` (source `shipment_cancelled`), but only if it still equals this shipment's number (COUR-3a.6, §15.16); `cancel_requested` leaves it.

**label(shipmentId, format)** - the labels of the whole request through `labelForReference` with the stored prefix; the bytes are returned, **nothing is stored** (no file, no `label_path`, no `label_stored` row). `label_unavailable` when it is not ready; the shipment stays `created`.

**The `live_key` guard and `unknown`.** `unknown` is a LIVE state (with `requesting`, `created`, `cancel_requested`): the generated `live_key` of an `unknown` shipment equals its order id, so the unique `shp_one_live_uq` refuses any second live shipment of the order while it exists. A newer attempt is therefore impossible until staff resolve it (found -> `created`, or «Не е създаден» -> `failed`). The guard was **not changed**.

**What stays `unknown`, always:** a create that timed out, lost its connection, came back too large, redirected, was 409 / 5xx / 503, was `P410`, had a body we cannot read, had another number of parcels than asked, could not store the courier's id, or made the gateway throw. A lookup that finds nothing or fails never changes it.

**The one placeholder:** an order with no known weight sends `ParcelSpec::UNKNOWN_WEIGHT_FALLBACK_GRAMS` = **1000 g**, defined once (the BOX NOW request uses the same constant). BOX NOW does not document the fallback (the older guide says send `1`, the web page `0`): **to be confirmed with BOX NOW** (BN-4).

**COD amount.** The pending `cash_on_delivery` payment's amount (the design of §15.3 D3), not the order total: they are equal until an edit reissues the payment. **Voided pending payments are ignored** (an order edit voids the pending payment and issues a new one, so a voided row is history, not a second payment): the amount comes from the single NON-voided, pending `cash_on_delivery` payment. No COD payment at all = prepaid. If every COD payment is voided, or there are several live ones, or the live one is already settled -> refusal `cod_state_unclear` (never treated as prepaid: the parcel might have to collect money).

**Not built (left for later stages):** the staff moves «Създаден е» (typed numbers) and «Не е създаден»; clearing the order's number on a cancel; any UI (3a.5 builds it, §15.15); the sender-profile settings (the sender contact comes in as a parameter; 3a.5 adds the settings); a per-order lock (the unique `live_key` is the guard); the history rows for a failed lookup or a refused cancel (no transition exists for them).

### 15.15 COUR-3a.5: the order block «Товарителница / ваучер», the sender profile, the `label` capability

**Status:** built in COUR-3a.5. It is the UI on top of the finished service (§15.14); the state machine, the gateway, the error mapping and the service API were not changed. The one touch of 3a.4 code: `ShipmentRequestAssembler::codMinor()` went from private to public, so the block can SHOW the amount from the very same rule (no second calculation, no behaviour change).

**Where it is.** A section on the admin order page (`ViewOrder`, the first card of the sidebar since COUR-3a.6, §15.16), shown **only** when the order's courier has the one-click mode in effect (`CourierDirectory::waybillMode() === one_click`: the stored choice AND a voucher gateway behind it) and a voucher gateway is bound. An Econt or Speedy order, or BOX NOW set to «Ръчно», has no block and nothing changes for it. The page shows the aggregate's state (`App\Shipments\VoucherBlock` builds the data; the view `filament/orders/voucher-block` only draws it) and forwards every click to `ShipmentService`.

**States (of the order's LATEST shipment).**

| State | The block shows |
|---|---|
| none, order `confirmed` | the create form |
| none, other status | no form; one line: `shipped` -> «Ваучер вече не се създава за изпратена поръчка»; any other -> «Ваучер се създава за потвърдена поръчка». The block stays visible in `shipped` |
| `requesting` | «Заявката се обработва…»; once older than 300 s the same «Провери при BOX NOW» as for `unknown` (a younger one answers `still_requesting`, shown as a calm notice) |
| `created` | tracking number (copyable), parcel id, size, amount to pay, recipient phone; «Етикет» (COUR-3a.7: a link that opens `GET admin/orders/{order}/voucher-label` in a new tab; the PDF is served `inline`, fetched from the courier on every press, never stored; login + `order_manage`, 20 per minute per member of staff; a refusal is a small localized page with status 404 / 409 / 502) and «Анулирай ваучера» (confirm modal) |
| `failed` | the closed reason in plain words, what to do, and the create form again (the attempt number comes from the aggregate) |
| `unknown` | «Не знаем дали BOX NOW е създал ваучера» and «Провери при BOX NOW»; no form while it is unknown (the `live_key` guard would refuse a second voucher anyway) |
| `cancel_requested` | explanation and «Анулирай отново»: the service has no separate resolve for it, asking `cancel()` again is its documented way (repeating a cancel is harmless at BOX NOW) |
| `cancelled` | history; the form again if the order is `confirmed` |

Under the state: a compact history (time, event, source `staff` / `system`, attempt number; **no** personal data, no request or response body, no event `detail`), collapsed when it has more than three rows.

**The create form.** Three sizes side by side (BOX NOW: small / medium / large), **no preselected size and no default**; the button is disabled until one is chosen and while the request runs, and the server refuses a missing size too (`size_missing`). The recipient's name and phone are shown read-only with the neutral «BOX NOW изпраща съобщенията към получателя на този телефон» (COUR-3a.6: the UI promises no message and no timing, that is BOX NOW's business); a phone that is not a valid mobile shows `phone_invalid` at once (the service refuses it anyway) and the hint says to correct it with «Редактиране» of the order. **There is no payment-method choice anywhere:** BOX NOW collects the money. The amount to collect on delivery («Сума за събиране при доставка») is read through `ShipmentRequestAssembler::codMinor()` (prepaid -> «няма сума», unclear -> `cod_state_unclear`). A second click is safe: the `live_key` guard is the real protection, and a lost race is shown as the `already_live` message, never as an exception. **The block never changes the order status** (an info icon says «Изпратена» is set by hand from the status dropdown); a successful create records the tracking number on the order through `OrderTrackingRecorder` (source `shipment_created`).

**Permissions.** The state is visible with `order_view`; the buttons and the form need `order_manage` (the same gate as the neighbouring order actions, `OrderResource::staffHasPermission()`); every page method and action handler re-checks it on the server.

**Messages.** Every refusal reason of `ShipmentResult`, every closed code of `ShipmentError` and the few codes the service adds have a bg and an en sentence for a shop assistant under `shipments.reason.<code>`; a code with no text shows a generic sentence and only the CODE is logged (never a payload). A test lists the codes from the code. The texts of the `cod_accounting` option were not touched (an accountant decision is pending).

**Sender profile and warehouse («Подател и склад»).** `BoxNowDescriptor` declares four more fields with `CourierField::SECTION_SENDER`; the «Куриери» card shows them in their own section (two per row, info-icon hints), saved by the card's own «Запази» (only the shown courier):

- **Номер на склад / Warehouse number** (`origin_id`): a plain text input, **no default, no placeholder, no list, no hard-coded id anywhere**; the merchant types the number BOX NOW gave for the place they send from. The pattern lives in the descriptor (`BoxNowDescriptor::ORIGIN_ID_PATTERN`: letters, digits, dash, underscore, 1-20 characters; BOX NOW ids are strings) and is checked on save and again on every read. It is stored per ENVIRONMENT (`couriers.boxnow.<env>.origin_id`) because the stage and the production site have different numbers; the example «2» is only in the info hint.
- **Sender name, phone, e-mail** (`sender_name`, `sender_phone`, `sender_email`): once, not per environment (`couriers.boxnow.<field>`); the phone is read with the one phone parser and stored as E.164, the e-mail is validated. They are what the gateway needs (`origin.contactName/contactNumber/contactEmail` and `locationId`); nothing here is a secret and nothing is pre-filled.

`App\Shipments\SenderProfile` reads them for the courier's CURRENT environment and hands them to `ShipmentService::create()`. While any is missing the block shows «Липсват данни за подател — задайте ги в Куриери → BOX NOW» instead of the form. The sender section never changes the tab's state («Включен» / «Липсват данни» speaks of the access data only).

**Known limit: ONE warehouse per installation (per environment).** Several warehouses would need a choice per voucher; that is not supported here. The gateway's `origins()` call exists but is not used by the UI: there is no «Зареди складовете» action (the merchant types the number).

**The `label` capability.** `CarrierRegistration('boxnow', ...)` now declares `PICKUP` and `LABEL` and the provider binds the gateway under the `label` key as well; «Товарителници» therefore offers «С един клик» for BOX NOW only. Tests pin that Econt and Speedy stay manual-only.

**First real test (docs only, nothing to build).** The first real parcel on production is made with the owner's own phone: first set the order-number prefix to `TEST` («Куриери» → BOX NOW → «Представка на номера»), confirm a locker order whose phone is the owner's, choose the size by hand and press «Създай ваучер». **No SMS is expected at this moment** (BOX NOW sends its messages later, when the courier takes the parcel and delivers it; that is BOX NOW's business). The check is that the voucher is visible in the BOX NOW partner portal: the parcel is «New» and its order number is the prefix + our reference (for example `TEST49-1`). Then press «Анулирай ваучера» and confirm the block shows «Анулиран» and the portal shows the parcel «Canceled». Only then clear the prefix.

### 15.16 COUR-3a.6 as built: the voucher rules around the order's lifecycle, the orders list, attention, the page layout

**Status:** built in COUR-3a.6. It changes 3a.4 / 3a.5 only where listed here. It supersedes the «COUR-3a.6» row of §15.9 and Q3 of §15.11 (a ticked «Анулирай и ваучера» in the cancel dialog was NOT built: the cancel is automatic, see E). **Nothing here ever sets «Изпратена»**: the shop's flow is confirm, pick the goods, voucher, «Изпратена» (by hand), «Доставена».

**The owner's rules (not redesigned here).** A voucher exists only for a `confirmed` order. Returns are NOT automatic: a parcel the customer never collects, or collects and sends back (whole or part), is the courier's matter and the shop's; the shop only changes order statuses (marks the whole order «Отказана», or edits the order to remove the returned products and leaves it «Доставена»). Refunds are paid by hand from the company bank app. **Nothing is ever changed at BOX NOW after the parcel has left, because BOX NOW has collected the money.**

**A. What is sent to BOX NOW (BN-3).**

| Field | Value | Why |
|---|---|---|
| `allowReturn` | `true` | owner decision; the parcel may come back to the shop through BOX NOW |
| item `value` | the order's **items subtotal** (`Order::subtotal()`: price x quantity per line with the line's own discount, **before** an order-level discount such as a promo code, **without** delivery) | what the goods are worth; BOX NOW asks for the real value. One order = one parcel, so the whole order's goods value (several parcels would share it) |
| `invoiceValue`, `amountToBeCollected` | what the customer pays (the order's single pending, non-voided `cash_on_delivery` payment); `0.00` when prepaid | unchanged |

Example from the real shop: items 50.00, promo -5.00, delivery 0.00, total 45.00 -> item `value` 50.00, `invoiceValue` 45.00, `amountToBeCollected` 45.00. Paid delivery is NOT in the item value. The value is read from the order through the assembler (`goodsValueMinor`), no second calculation. When the goods value is zero or unknown the old behaviour stays (a COD item carries the collected amount, a prepaid one `0.00`). The request snapshot keeps `goods_value_minor`.

**B. The order block's wording** promises no timing. `shipments.block.sms` is «BOX NOW изпраща съобщенията към получателя на този телефон.», `collect_cod` is «Сума за събиране при доставка: :amount.», `collect_prepaid` says there is nothing to collect on delivery. BOX NOW may send the recipient's payment link only later (when the courier takes the parcel and delivers it): not ours to promise.

**C. A cancel clears the order's tracking number, and the history shows it.** When `ShipmentService::cancel()` ends in `cancelled` (not `cancel_requested`) it clears the order's number **inside the cancel's own transaction** (never inside a courier call) through `OrderTrackingRecorder` with source `shipment_cancelled`, **only when the order's current number equals the shipment's** (a number typed by hand is never wiped). The recorder writes the `order_events` row and fires `order.tracking_recorded` after commit. The order page's history already printed every `tracking_recorded` row with its stored `reason`; no new event type and no new renderer: the three reasons were reworded (stored in Bulgarian): `manual` -> «Номерът за проследяване е записан: …» (a correction and a removal have their own words), `shipment_created` -> «Ваучерът е създаден, номер …», `shipment_cancelled` -> «Ваучерът е анулиран, номерът е премахнат (беше …)». Rows written before 3a.6 keep their old text.

**D. The edit guard (server side).** `App\Shipments\OrderEditGuard`, called by `OrderEditor::apply()` right after its status gate, refuses an edit (every kind: lines, discount, shipping, delivery, promotion code) with `OrderEditBlockedByVoucherException` (reason `voucher_live`) when the order has a **LIVE** shipment (`isLive()`: requesting, created, unknown, cancel_requested) **and** its status is `confirmed` or `shipped`. A refused edit changes nothing. The text (also the tooltip of the greyed «Редактиране» button) is `shipments.edit_blocked`: «За поръчката има създаден ваучер. Анулирайте го от блока «Товарителница / ваучер», за да я редактирате.»

| Status \ latest shipment | none | requesting | created | unknown | cancel_requested | failed | cancelled |
|---|---|---|---|---|---|---|---|
| `confirmed` | allowed | refused | refused | refused | refused | allowed | allowed |
| `shipped` | allowed | refused | refused | refused | refused | allowed | allowed |
| `delivered` | allowed | allowed | allowed | allowed | allowed | allowed | allowed |

**Known fact, to be decided by the owner:** the editor's own status gate (`OrderEditor`, and `Order::reviseTotals()` / `reviseDelivery()` in the domain) lets only `placed` and `confirmed` orders be edited. So today a `shipped` or `delivered` order is refused by that gate before the guard matters; the matrix is the GUARD's rule and is tested on the guard itself. A «delivered, partly returned order must stay editable» therefore needs a separate decision on the Order domain's status gate: it was not changed here.

**E. Automatic voucher cancel when a confirmed order is refused.** `App\Shipments\VoucherAutoCancel` listens on `order.status_changed` (fired by `OrderStatusChanger` through `AfterCommit`, so after the commit, never inside the transaction). When the change is `confirmed` -> `cancelled` («Отказана») and the order has a live voucher, it calls `ShipmentService::cancel()` with the staff id from the hook context. The status change is **never** blocked or undone by the courier's answer; any exception is caught and only a closed code is logged. The staff member sees a notification from the same sentences as the block: cancelled («Ваучерът е анулиран»), a refusal by BOX NOW, an unconfirmed answer (`cancel_requested`), or an unclear voucher (`requesting` / `unknown`: nothing is sent, the text says to check it). A change with no staff (the system) only logs the closed code. From `shipped` and `delivered` **nothing is attempted and nothing is said** about vouchers. Entry points: `OrderStatusChanger::cancel()` is the only caller that sets `cancelled` today (the admin «Откажи» action on the order page; there are no bulk actions and no API path); the listener covers every future caller of the changer without a change. The state machine allows `placed` / `confirmed` / `shipped` -> `cancelled` only: **`delivered` -> `cancelled` is NOT a legal move today** (`delivered` goes only to `refunded`, through a return of every unit). That was checked and not changed.

**F. «Изисква внимание».** `App\NeedsAttention` (the page «Изискват внимание») is a page of money that waits for someone, not a per-order flag; it was not touched. `App\Orders\OrderAttention` is the new per-order mechanism: a closed list of reason codes computed in SQL, so the orders list gets them as 0/1 columns of the SAME query (no extra query, no N+1), the «Изисква внимание» filter uses the same conditions, and the order page shows the same reasons as one line under its header.

| Reason | Condition (the order's LATEST shipment = the highest attempt) |
|---|---|
| `voucher_failed` | `failed`, order `confirmed` |
| `voucher_unknown` | `unknown`, order `confirmed` or `shipped` |
| `voucher_requesting_stale` | `requesting` for more than `ShipmentService::REQUESTING_STALE_AFTER_SECONDS`, order `confirmed` or `shipped` |
| `voucher_cancel_unconfirmed` | `cancel_requested`, order `confirmed` or `shipped` |
| `office_closed` | the chosen point (courier + the courier's own reference) is `is_active = 0` in `shipping_pickup_points` (the data the office sync keeps), order `placed` or `confirmed` |

`delivered`, `cancelled` and `refunded` orders never carry a reason.

**G. The orders list.** Column «Куриер» (visible, toggleable, not sortable) shows the courier through `CourierDirectory::displayName()` (the order page's and the e-mails' mapping); a non-empty text that matches no installed courier is shown as it is; empty -> «—». The multi-select filter «Куриер» offers each installed courier, «Друг куриер» and «Без куриер». The stored values are not uniform, so it never compares the column to a code: it reads the distinct stored values once, maps each through `CourierDirectory::canonicalCode()` and filters with `whereIn` on the RAW values of the chosen couriers (`speedy`, `Speedy`, `Спиди` all belong to Speedy).

**H. The order page layout.** Main (wide) column: «Доставка», «Плащане и доставка», «Артикули», «Плащане», then as before. Sidebar: «Товарителница / ваучер» first (shown only for a one-click courier, as before), then the client, matches, order details, invoice and origin.

**Known limits.** A voucher of a `delivered` order stays `created` until webhooks exist (3b): that is expected and carries no attention reason. A voucher created between the guard's check and the edit's commit is not locked against (the edit holds the order row lock, a voucher create does not take it): the window is the length of one edit.

**The pickup point match and the check under the order lock (COUR-2c).** `App\Couriers\PickupPointMatch` is the one rule for whether an order's `order_pickup_points` row still describes where the order goes: the order's delivery type is a pick-up point, its `carrier_code` is the row's `carrier_code`, and its `pickup_point_reference` is the row's `external_ref` (exact comparison). A row that does not match is a leftover and nothing acts on it. Three readers use it: the voucher assembler (`ShipmentRequestAssembler`, which then refuses `not_a_locker_order`), the `office_closed` reason of `OrderAttention`, and the read-only command `orders:stale-pickup-points`. Separately, `ShipmentService` re-checks the order under its row lock, in the transaction that writes the attempt: no longer `confirmed` -> `order_not_confirmed`; `edit_revision` different from the one the draft was built from -> `order_changed`. In both cases there is no courier call and no shipment row.
