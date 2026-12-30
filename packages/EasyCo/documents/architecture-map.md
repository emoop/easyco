# EasyCo architecture map

> **Checked against the code at `15b57ff0` (2026-12-15).**
> - **Scope:** a map, not a registry. The binding rules are in [validation-architecture.md](validation-architecture.md) (rules and doors), the module surface in [module-api.md](module-api.md), the page cache in [storefront-cache-contract.md](storefront-cache-contract.md), the deployment in [deploy-docker.md](deploy-docker.md), the CI in [ci.md](ci.md). Where this map and one of them differ, that document is right.
> - **Rule index:** [rule-index.md](rule-index.md) answers «where is the rule for X?», one line per question.
> - **Upkeep:** when a door, a package or a layer rule changes, this map changes in the same commit.

---

## 1. The layers

```
 Entry points                Boundary                    Doors                      Domain packages             Database
 ─────────────               ────────                    ─────                      ───────────────             ────────
 Storefront (Blade)   ─┐     validation rules            writers / adjusters        packages/EasyCo/*           MySQL 8.4
 /api (JSON)          ─┤     (app/Rules: PlainText,      policies                   aggregates + repository     (each package owns
 Admin (Filament,      ├──▶   ValidPhone, PasswordRule,  ──▶ (app/Services, app/   ──▶ contracts                ──▶ its tables; the app
   Livewire)          ─┤     KnownCountryCode …)          Mail, app/Media,          Persistence/Eloquent         owns site_settings,
 Console + scheduler  ─┤     value objects (Money,        app/Content …)            implements them              mail_log, order_events…)
 Queue jobs           ─┤     StoreDateTime, MoneyInput)
 Modules (providers,  ─┘
   module points)
```

**Rules of the arrows:**
- **An entry point does not write the database itself.** It validates at the boundary and calls a door. Admin forms over package models override Filament's own save with a door.
- **A door is the only writer of its state** (`validation-architecture.md` §3.3). It holds the locks, the audit line, the hooks and the cache purge.
- **A package never imports `App\`.** It imports another package only when the package is a value object (Pricing's `Money`) or one of the explicitly allowed pairs (§3).
- **Reads may go straight to Eloquent** (Filament tables, storefront read models). Writes go through a door.

---

## 2. The domain packages

| Package | Owns | Main contracts / classes | Tables |
|---|---|---|---|
| Pricing | money, price lists, product costs, price resolution | `Money`, `Currency`, `PriceResolver`, `PriceRangeResolver`, `PriceQuote`, `RestrictedPriceWriteGuard`, `CostPriceProvider` | `pricing_price_lists`, `pricing_price_list_scopes`, `pricing_price_list_items`, `pricing_product_costs` |
| Catalog | products, variations, attributes and axes, brands, categories, tags, seasons, collections, groups, templates, measurements | `ProductRepository`, `VariationRepository`, … (20 contracts) | `catalog_*` (24) |
| Media | media assets, product and variation media, the upload type check, processing jobs | `MediaAssetRepository`, `MediaStorageAdapter`, `UploadedFileType`, `ProcessMediaAssetJob` | `catalog_media`, `catalog_product_media`, `catalog_variation_media` |
| Inventory | one stock quantity per variation | `StockLevelRepository` (`increase`, `decrease`, `setIfQuantityIs`) | `stock_levels` |
| Cart | carts and lines, the checkout claim | `CartRepository` | `carts`, `cart_lines` |
| Promotions | discount codes, scopes, redemptions | `PromotionRepository`, `PromotionScopeRepository`, `PromotionRedemptionRepository` | `promotions`, `promotion_scopes`, `promotion_redemptions` |
| Order | the web order envelope, identity keys | `OrderRepository`, `Order`, `IdentityKeys` | `orders`, `order_placement_snapshots` |
| OperationalSales | the sale ledger | `TransactionRepository`, `SaleLineRepository`, `ClientRepository`, `InstallmentPlanRepository` | `operational_sales_*` (4) |
| Payment | payments, refunds, receipts, provider payment sessions, adapters | `PaymentRepository`, `PaymentRefundRepository`, `PaymentReceiptRepository`, `PaymentSessionRepository`, `PaymentMethodAdapter` | `payments`, `payment_refunds`, `payment_refund_lines`, `payment_receipts`, `payment_sessions` |
| Account | customer accounts and their tokens; password policy | `AccountRepository`, `PasswordPolicy`, `PasswordAudience` | `accounts`, `account_password_reset_tokens`, `account_email_changes` |
| Address | delivery addresses (street or pick-up point) | `AddressRepository` | `addresses` |
| Staff | staff, roles, permissions | `StaffRepository`, `RoleRepository`, `Enums\Permission` | `staff`, `staff_roles` |
| Shipping | zones, classes, methods, rates, pick-up points, settlements; the carrier contracts | `ShippingRateProvider`, `ShipmentVoucherGateway`, `PickupPointCatalogue`, `CourierHttp`, `TrackingLink`, `Carrier\*` | `shipping_classes`, `shipping_zones`, `shipping_methods`, `shipping_method_class_rates`, `shipping_pickup_points`, `shipping_settlements` |
| Shipments | waybills: shipment, parcels, events | `ShipmentRepository`, `Shipment`, `ShipmentSpec` | `shipments`, `shipment_parcels`, `shipment_events` |
| CourierBoxNow / CourierEcont / CourierSpeedy | one courier adapter each | the descriptors and gateways, registered through `CarrierRegistration` | none |
| Extensibility | hooks (actions and filters) | `HookRegistry`, `Hook` | none |
| Modules | module manifest, registry, gate, licence, module points | `ModuleRegistry`, `ModuleGate`, `ModulePoints`, `ModuleSettings` | none |
| Values | shared value objects, pure PHP (VAL-3, VAL-3b, VAL-4a, VAL-4c): the email address, the phone number and the keys of both, the postal code, the quantity, the promo code's normal form | `EmailAddress`, `PhoneNumber`, `PhoneKey`, `UnverifiedPhone`, `PostalCode`, `Quantity`, `PromotionCode`, `InvalidValue` | none |

The package tables are exactly the tables a migration under `packages/EasyCo/*/database/migrations` creates (62 today; `RawTableWriteTest` derives and counts them).

**App-owned tables** (no package):
- **Settings and operations:** `site_settings`, `mail_log`, `activity_log`, `courier_sync_runs`.
- **Order context:** `order_events`, `order_blocks`, `order_attributions`, `order_invoice_details`, `order_attach_requests`, `order_pickup_points`.
- **Content:** `pages`, `page_revisions`, `html_blocks`, `menus`, `menu_items`, `product_section_texts`.
- **Privacy and customers:** `privacy_requests`, `privacy_suppressions`, `customer_notes`.
- **Framework:** `users`, `sessions`, `cache`, `jobs`, `failed_jobs`, …

---

## 3. Allowed package dependencies

| From | To | What |
|---|---|---|
| OperationalSales, Order, Payment, Promotions | Pricing | `Money`, `Currency`, `DefaultCurrency` (value objects and the default-currency door; rules 8 and 9); Promotions also `BasisPoints` (the percent's own maximum) |
| CourierBoxNow, CourierEcont, CourierSpeedy | Shipping | they implement Shipping's carrier contracts |
| Cart | Inventory | `Contracts\StockLevelRepository` |
| Shipments | Shipping | `Carrier\TrackingNumber` (the one rule for a tracking number; a pure value rule, SEC-5d) |
| Promotions, Cart | Values | `PromotionCode` (the one normal form of a promo code, VAL-4c) |

Every other pair is forbidden, and no package imports `App\`. A package's `composer.json` `require` of other `easyco/*` packages equals these pairs. All of it is pinned by `PackageBoundaryTest`.

**Laravel inside a package:** only in `Persistence/`, `Providers/`, `Seeders/`, `Jobs/`, `Database/` and files named `Laravel*`, plus the files `PackageBoundaryTest` pins by name.

---

## 4. The app layer

| Area | Holds |
|---|---|
| `app/Services` | the doors and orchestrators: checkout, order editing, status changes, refunds, payments, price / promotion / shipping writers, stock adjuster, staff administration (`app/Services/Staff`), deletion, delivery change |
| `app/Filament` | the admin: resources, settings pages, the «Дизайн» screen (`app/Filament/Design`) |
| `app/Storefront` | the storefront read layer, appearance compilers, menus, the page cache |
| `app/Http` | storefront and `/api` controllers, middleware |
| `app/Mail` | transactional mail: dispatcher, jobs, transports, setup check |
| `app/Media` | upload front door, alt text, bulk delete |
| `app/Content` | pages, HTML blocks, menus (writers and sanitisers) |
| `app/Privacy` | GDPR export, erase, retention anonymisation |
| `app/Couriers`, `app/Shipments` | courier glue and the shipment service |
| `app/Settings` | the settings store and typed settings readers |
| `app/Security` | lockouts, alarm, bot challenge |
| `app/Hooks`, `app/Modules` | hook context, after-commit firing and the filter-return guards; module access and the module check (`app/Modules/Check`) |
| `app/Support`, `app/Rules` | `StoreDateTime`, `RepeatableRead`; the shared validation rules; `app/Support/Scan` (the tokenizer scanners of the architecture tests and of the module check) |
| `app/Console`, `app/Jobs`, `app/Listeners` | commands, scheduled tasks, jobs, listeners |

---

## 5. The doors, by topic

A door is the one place that changes its state. The last column names the architecture test (in `tests/Unit/Architecture/` unless a folder is given) that pins it.

| Topic | Door | Pinned by |
|---|---|---|
| Price: resolve | `PriceListResolutionEngine` behind `PriceResolver`; `CartPricing`, `CheckoutLinePricer`, `OrderAddLinePricer` call it | — |
| Price: write | `ProductPricingAndStock` + `RestrictedPriceWriteGuard`; `PriceListWriter` | — |
| Stock | SET `StockAdjuster`; ± `StockLevelRepository::increase/decrease`; DELETE (a deleted variation's row) `StockLevelRepository::deleteForVariations` (VAL-4d.2: `CatalogDeletion`, the dev prune command) | `StockWriteCallersTest` |
| Category | `Category` aggregate + `CategoryRepository` (the picture and, since VAL-4d.2, the header block are written by its one `save()`) | `CategoryHeaderBlockWriteTest`, `RawTableWriteTest` |
| Promotion | `PromotionValidator` (soft), `PromotionRedeemer::redeemAtomically` (final), `PromotionWriter` (writes) | locks: `RepeatableReadCallersTest` |
| Order | the `Order` aggregate + `OrderRepository`; since VAL-4d the tracking number (`recordTracking()`), the owner of a guest order (`attachToAccount()`, `GuestOrderAttacher`) and the manual shipping price mark (`markShippingPriceManual()`) are written through it | `RawTableWriteTest` (raw writes to `orders`), `OrderWritesThroughAggregateTest`, `OrderSaveCallersTest` (every `save()` of an existing order loads with `findByIdForUpdate` in its transaction), `TrackingSurvivesOrderSavesTest` |
| Payment / refund | `OrderRefunder`, `RefundStatusChanger`, `PaymentReceiptRecorder`, `OrderPaymentConfirmer`; `RefundPermissionPolicy`, `PaymentReconcilePolicy`. Paying out or cancelling a refund and accepting a short or over bank transfer also need `ORDER_MANAGE`; a receipt correction that settles the payment needs `PAYMENT_RECONCILE` (SEC-5e, checked in the services) | `RefundStatusChangerTest`, `PaymentMismatchAcceptanceTest`, `PaymentReceiptCorrectionTest` (`tests/Feature/`) |
| Customer / login | `Account` + `AccountRepository`; `PasswordPolicy` via `PasswordRule`; `LoginLockout` (per (email, IP) and per account, `SECURITY_MODE` default `block`, SEC-5e); a password change keeps the new hash in the session that made it (`AccountPasswordController`) | passwords: `PasswordFieldsUsePolicyTest`; lock: `tests/Feature/Security/AccountLockoutCounterTest.php`; session: `tests/Feature/Account/AccountLoginSecurityTest.php` |
| Staff and roles | `App\Services\Staff\StaffAdministration` (create, edit, role change, password, deactivate / reactivate; role create / edit); the actor's rights are checked inside it by `StaffPermissionPolicy` | `StaffWriteDoorTest` |
| Staff / route rights | `AuthorizesViaStaffPermission` (also answers the built-in actions' `get*AuthorizationResponse()`, SEC-5e), `EnsureStaffHasPermission` (`staff.can:*`), `StaffPermissionPolicy` | routes: `tests/Feature/MerchantRoutesRequirePermissionTest.php`; built-in actions: `BuiltInActionsAreAuthorizedTest` |
| A queued job that acts for staff | `QueuedActorGuard`, asked by `ProductMassEditChunk` and `DeleteUnusedMediaJob` when they run: the staff member is active and still holds the permissions, else the job skips and writes nothing (SEC-5e) | `ProductMassEditTest`, `tests/Feature/Media/MediaDeletePageTest.php` |
| Page re-check | a Filament page that depends on a permission or a setting checks it in `mount()` and `hydrate()`: `ProductActivityLog`, `ActivityLogJournal` (SEC-5e) | `ProductActivityLogTest`, `ActivityLogJournalTest` |
| Absolute URLs | `UrlScheme::pinRootFromAppUrl()`: scheme and host of every generated URL are APP_URL's; `X-Forwarded-Host` is not trusted and the Varnish template unsets it (SEC-5e) | `tests/Feature/Security/ForwardedHostTest.php`, `docker/varnish/tests/forwarded_host.vtc` |
| Order editor: added line | `OrderEditor` resolves every added line through `OrderAddLinePricer` itself (live price, sellable now); an unreadable discount is a validation message (SEC-5e) | `OrderEditorTest`, `OrderEditActionTest` (`tests/Feature/`) |
| Saved addresses (the limit of 20) | `AddressController::store()`: lock on the account's row, count and write in one transaction (SEC-5e) | `tests/Feature/Concurrency/AddressLimitRaceTest.php` |
| Email address (VAL-3) | `EasyCo\Values\EmailAddress` (trim, `mb_strtolower`, max 254, one validator); the form / API rule is `App\Rules\ValidEmailAddress` | `EmailAddressDoorTest` |
| Postal code (VAL-3b) | `PostalCodes::parse(raw, country)` builds the one `PostalCode`; the rule is `ValidPostalCode` (address API, checkout and `address_id`, invoice, delivery change dialog and `OrderDeliveryChanger`, pickup sync); `PostcodeNormalizer` is `PostalCode::compact()` | `PostalCodeDoorTest`, `tests/Unit/PostalCodeTest.php` |
| Quantity (VAL-4a) | `Quantities::parse(raw, max)` builds the one `Quantity` (whole digits, 1 … max) and holds the one cart line cap (`Quantities::CART_LINE_MAX`); the rule is `ValidQuantity`. Cart add and change, the login merge, a cart read from storage (`EloquentCartRepository`), the product page's counter and an add in the order editor (`OrderLineEditor`) use it | `QuantityDoorTest` |
| Now (VAL-4f) | `now()` / `Carbon::now()` / `Date::now()` in `app/`; a parameter in the pure side of a package (`Psr\Clock\ClockInterface` if a package ever needs a clock) | `ClockDoorTest`, `OneClockTest` |
| Money shown as text (VAL-4e) | `App\Services\PriceDisplayFormatter` (`format()` with the shop's symbol, `withCode()` with the ISO code) on `Money::decimalValue()`; the storefront reaches it through `PriceFormatter`; a script is given the text, or `Currency::decimalPlacesByCode()` | `MoneyDisplayDoorTest`, `MoneyDisplayTest` |
| Store date-time pickers (VAL-4e) | every `DateTimePicker` pinned with `->timezone(StoreDateTime::pickerTimezone())`, filled with `StoreDateTime::toStoreText()`, read back by `StoreDateTime::parse()` | `StorePickerTimezoneTest` |
| Percent maths and rounding (VAL-4c) | `EasyCo\Pricing\Rounding` (`afterPercentOff`: campaign / price list, one unit; `percentOf`: promo code, the summed base, once; `wholePercentOff`: the badge, down; `cumulativeShare`: a refund unit by unit; `halfUp`: the primitive, also the tax of a `Price`) with `BasisPoints` (the one percent, `MAX` = 10000). `PriceListResolutionEngine`, `PromotionDiscountCalculator`, `BadgeResolver`, `CumulativeRefundShareCalculator` and `Price` call it | `RoundingDoorTest`, `RoundingCharacterisationTest` |
| Promo code spelling (VAL-4c) | `EasyCo\Values\PromotionCode::normalise()` (trim, `mb_strtolower`): `Promotion`, `Cart::applyPromotionCode()` and `PromotionRepository::findByCode()` use it; the promotion API writes through `PromotionWriter` like the admin | `PromotionCodeNormalFormTest`, `PromotionControllerTest` |
| Staff free texts (VAL-4b) | `App\Rules\StaffText`: the one set of limits for a note or reason staff type (`NOTE_MAX`, `REASON_MAX`, `LONG_REASON_MAX`) with `PlainText` / `PlainMultilineText`; asked by the form boxes and again by every service that stores such a text | `StaffTextDoorTest`, `tests/Feature/StaffTextTest.php` |
| Sellability (VAL-4a.2) | `SellabilityPolicy` («can this variation be sold / does it count», mode `CART`, `CATALOG` or `ADMIN`): cart add and change, `CartPricing`, checkout, the order editor, `CatalogReader`, `CardSizeReader`, `FilterConstraint`, `ProductSortPriceRefresher` (the stored sort price and `is_available`) | `SellabilityDoorTest` |
| Product visibility (VAL-4a.3) | `StorefrontVisibility`: LISTED (`products()`, `listed()`, `isProductListed()`: every list, search, sitemap, menus, counts) and REACHABLE (`reachable()`, `isProductReachable()`: the product page by its URL, hidden products included; the cart line's link; the admin's «view in store») | `ListedReachableDoorTest` |
| Phone number and its key (VAL-3) | `PhoneNumbers::parse(raw, country)` builds the one `PhoneNumber`; `PhoneKeys::for(raw, deliveryCountry)` is the one key (E.164, or `u:` + nine digits for a value that cannot be read); `PhoneKeyReader` is how the Order package asks it; the stored keys are rebuilt by `PhoneKeyRebuild` (the migration `2026_12_18_000001_rekey_phone_identity_keys`, `orders:rebuild-identity-keys`) | `PhoneNumberDoorTest`, `tests/Unit/PhoneKeyFormsTest.php` |
| Account row writes (SEC-ACC) | `Account` (`changeEmail`, `changePasswordHash`, `verifyEmail`) + `AccountRepository::save()`; the email change and the password change use them | `AccountWriteDoorTest`, `RawTableWriteTest` |
| Mail | `MailDispatcher` + `SendMailJob`; `AccountMails` + `SendAccountMailJob`; `MailConfigurator`; `MailSetupCheck` | `MailLogSendDoorTest`, `MailProviderDoorTest` |
| Media / upload | `UploadedFileType` via `MediaStorageAdapter::store()` | `UploadedFileDoorTest` |
| Media rights | `MediaRights`: upload for content, catalog or taxonomy (picker and library); alt text and delete need the permission of every place that uses the picture (`MediaRights::USAGE_PERMISSIONS`, by usage kind; a module's use needs content); an unused picture follows the library rule (content or catalog), and its uploader may also set its alt text while nothing uses it (SEC-5f.1). Asked by the picker, the library actions and `DeleteUnusedMediaJob` (SEC-5f) | `tests/Feature/Media/MediaRightsTest.php`, `MediaRightsMapTest.php` |
| Page cache | `CachePurgeCollector` ← `CachePurgeListeners`; `StorefrontCacheHeaders`; `CacheVersion` | — |
| Settings | `SiteSettingsRepository` for the core; a module writes only through `ModuleSettings` (own `modules.<code>.*`, fenced by `ModuleSettingKey`) and reads through `SiteSettingsReader` (read only); the repository is not in the module API (SEC-5d) | `ModuleBoundaryDoorsTest`, `tests/Feature/Modules/ModuleSettingsFenceTest.php` |
| Hooks / modules | `HookRegistry`, `AfterCommit`, `HookEventContext`; `ModuleRegistry`, `ModulePoints`, `ModuleGate` | `tests/Feature/Modules/ModuleApiListTest.php` (the listed surface) |
| Filter returns (VAL-2e) | what a filter listener returns is checked before it goes on: `HookRegistry::guardFilter()` holds one guard per hook, set in `App\Hooks\HookReturnGuards` (text for a column, export sections and media providers that cannot be removed, view names); a refused return keeps the value from before the listener (for export sections, plus the listener's good new sections, VAL-4b), logged by hook and reason only | `tests/Feature/Hooks/HookReturnGuardsTest.php` (also scans `app/` for a filter with no guard) |
| One module per point (VAL-2e) | `ModulePoints::provide()`: the first registered module keeps a `(point, courier)`, a second claim is refused, logged by codes and shown on «Модули» (`ModuleConflictLines`); `settle()` puts the refused module's container bindings back | `tests/Feature/Modules/ModulePointClaimTest.php` |
| Module pages | `ModulePageGate` around every page a manifest lists: `MODULES_MANAGE` or the manifest's `ModulePagePermission`; the page's `canAccess()` only narrows (SEC-5d) | `tests/Feature/Modules/ModulePageGateTest.php` |
| Module panel (order page) | `VoucherBlock::PANEL_KEYS` (what the panel gets: ids, state, the amount, the destination place and, from 1.7, the parcel weight in grams) and `ModulePanelSanitizer` (what of its HTML is printed; its classes are `ModulePanelSanitizer::CLASSES`, the styling kit of `public/css/admin/module-panel.css`, module-api.md §9) (SEC-5d, VAL-2a) | `ModuleBoundaryDoorsTest`, `tests/Feature/Modules/ModulePanelOutputTest.php`, `ModulePanelKitTest.php` |
| Module panel: refusal label and defaults (VAL-2d) | a module's refusal may name one field of its panel: `RefusedField` checks key and label, the page keeps it only for a key the panel binds and says it in the core's own words (`VoucherMessages::fieldNotice`); a module's panel defaults (`CarrierRegistration::panelDefaultsKey`) are checked by `PanelDefaults` and seeded by `ViewOrder` into unset `voucherInput` keys only (module-api.md §12) | `tests/Feature/Shipments/ModulePanelFieldRefusalTest.php` |
| Couriers / shipments | `CourierDirectory::canonicalCode` and its constants `BOXNOW` / `ECONT` / `SPEEDY`; `ShipmentService`; `CarrierCallGuard` | `CourierCodeLiteralTest` (VAL-2c: no courier-code literal elsewhere) |
| May a new waybill be created, what may be done with an existing one | `App\Couriers\WaybillRules` (the mode decides only the first); may a number be typed over it | `WaybillRulesDoorTest`, `tests/Feature/Shipments/ExistingWaybillTest.php` |
| The rows behind the amount to collect on delivery | `App\Shipments\CollectOnDeliveryRows::forOrder` (the amount itself: `CollectOnDelivery::minor`) | `CollectOnDeliveryRowsDoorTest`, `tests/Feature/Shipments/CollectOnDeliveryRowsTest.php` |
| Which of an order's payment rows | `App\Orders\OrderPayments` (`current`, `settled`, `newest`, `named`, `open`); its SQL twin in `OrderAdminReader` | `OrderPaymentsDoorTest`, `tests/Feature/OrderPaymentsSqlTwinTest.php` |
| What the customer is shown as still to pay | `App\Orders\AmountDue::of` | `OrderPaymentsDoorTest`, `tests/Feature/Storefront/OrderCurrentPaymentReadersTest.php` |
| How a payment method's money arrives | `App\Orders\PaymentMethodRules` (reads the registry's descriptor) | `PaymentMethodRulesDoorTest`, `PaymentMethodLiteralTest`, `tests/Unit/PaymentMethodRulesTest.php` |
| «Paid through a provider» | `App\Services\ProviderPaymentRecorder::record` (the only caller of `Payment::capture()`) | `ProviderPaymentDoorTest`, `tests/Feature/ProviderPaymentRecorderTest.php` |
| When a payment was paid | `Payment::settledAt()` | `PaymentCaptureTest` |
| What a module or courier hands back (VAL-2c) | rates: `CarrierCallGuard` and the `shipping.quotes` filter check the amount against `MoneyInput::maxMinor`; pickup points: `PickupPointSyncer` checks each point before insert; checkout map: `CheckoutMaps` checks the origin and url; tracking link: `CourierDirectory::trackingHosts`; create answer: `ShipmentService` compares `CreatedShipment::carrierCode` with the courier asked | `ShippingQuoteEndpointTest`, `PickupPointSyncTest`, `CourierCheckoutMapTest`, `TrackingLinksTest`, `TrackingNumberRuleTest` (in `tests/Feature/`) |
| A waybill on an order that may not ship | `ShipmentService::statusAllowsVoucher()` + `OrderStatusChanger::assertPaymentAllowsShipping()` (`paymentAllowsShipping()` = the same as a yes / no); `VoucherBlock` asks the same two rules for the create form (VAL-2a, VAL-2a.1) | `tests/Feature/Shipments/OrderVoucherBlockTest.php`, `ShipmentServiceTest.php` |
| A shipment from a module's draft | `ShipmentDraftVerifier`, run by `ShipmentService` on every draft before any lock, row or call (order, courier, cash on delivery, phone) (SEC-5d) | `ModuleBoundaryDoorsTest`, `tests/Feature/Shipments/ShipmentDraftVerifierTest.php` |
| Tracking number | the rule: `Shipping\Carrier\TrackingNumber`; the order's number: `OrderTrackingRecorder`, which checks `ORDER_MANAGE` of the acting staff member (SEC-5d) | `ModuleBoundaryDoorsTest`, `tests/Feature/Shipments/TrackingNumberRuleTest.php` |
| Dates | `StoreDateTime::parse / pickerTimezone / toStoreText` | parsing: `StoreDateTimeParsingTest` |
| Isolation | `RepeatableRead::transaction` | `RepeatableReadCallersTest` |
| Tables of a package | the package's own `src/Persistence/` | `RawTableWriteTest` |
| Package boundaries | the pairs of §3 | `PackageBoundaryTest` |
| Admin labels | a lang key on every Filament component | `AdminLabelsTest` |

The rules each door enforces are in `validation-architecture.md` §3; the full list of tests is its §6.

---

## 6. How the main flows run

1. **Storefront page.**
   - Route → controller (`app/Http/Controllers/Storefront`) → read layer (`app/Storefront/Reader`, `StorefrontVisibility`) → Blade.
   - `StorefrontCacheHeaders` marks it cacheable with `xkey` keys, and Varnish stores it.
   - A later write fires model events → `CachePurgeCollector` → soft purge at the end of the request or job.
2. **Cart and checkout.**
   - `/api/cart` (`CartController`) → `CartPricing` (prices live).
   - `/api/checkout` (`CheckoutController`) → `CheckoutOrchestrator`.
   - **Phase 1, one transaction:** re-price, validate the promotion, resolve the address and shipping, decrement stock atomically, write the sale lines, the order and the payment, claim the cart, redeem the promotion under a lock.
   - **Phase 2, after commit:** the payment adapter, then the `order.placed` hook → the confirmation mail through `MailDispatcher` (`SendOrderConfirmation`).
3. **Admin edit.**
   - Filament page → `canAccess()` / `staff.can` → the page's save override → the writer (`PromotionWriter`, `ProductPricingAndStock`, `StockAdjuster`, `StaffAdministration` …) → repository → events, hooks and cache purge.
4. **Order operations.**
   - The order page actions → `OrderEditor`, `OrderStatusChanger`, `OrderRefunder`, `ShipmentService`, `OrderDeliveryChanger` → aggregates and repositories → `order_events`.
5. **Queue and scheduler.**
   - The `queue` container serves `mail-transactional,default,mail-marketing`; the `scheduler` container runs `routes/console.php`.
   - Each queued job flushes the cache collector once.
   - Heartbeats are files in `storage/framework`.
6. **Modules.**
   - `ModuleRegistry` boots each enabled module's provider.
   - The module talks to the core only through `module-api.md` (the listed surface is checked by `ModuleApiListTest`) and its module points (`ASSEMBLER`, `PANEL`, `ADDRESS_ORDERS`).

---

## 7. Caching at a glance

| Layer | What | Invalidated by |
|---|---|---|
| Varnish | the routes in `StorefrontCacheHeaders::ROUTES`, 7 d, `xkey` keys | `VarnishPurger` (`xkey-softpurge`) from `CachePurgeCollector` |
| App cache: storefront | appearance, filter catalogue, free-shipping threshold, sitemaps, 404 fragment | `StorefrontAppearance::refresh()`, `FilterCatalog::forget()`, `FreeShippingThreshold::refresh()`, `CacheVersion::bump()` |
| App cache: operations | courier tokens and responses, carrier quotes, quote handles, upload details, locks | TTL / the owning class |
| Framework | config, route, view, event cache | a deploy |

Details: `storefront-cache-contract.md`.

---

## 8. How the map is enforced

The doors and the package boundaries are pinned by the tokenizer tests in `tests/Unit/Architecture/`. Each test pins its allow-list of call sites, with file and call, and has a test of its own scanner. They are:

| Test | Pins |
|---|---|
| `RawTableWriteTest` | direct writes to package tables outside a package's `Persistence/` |
| `PackageBoundaryTest` | the dependency pairs of §3 and Laravel inside a package |
| `StaffWriteDoorTest` | staff and role writes only through `StaffAdministration` |
| `StockWriteCallersTest`, `RepeatableReadCallersTest`, `StoreDateTimeParsingTest` | stock, locks, store date-times |
| `ClockDoorTest` | a «now» read outside the one clock: `new DateTimeImmutable()` with no date, `time()`, `date()` with no timestamp …; any «now» in a package's pure side (VAL-4f) |
| `RuleIndexTest` | a door, member or test named in `rule-index.md` that does not exist; a §6 test missing from the index (DOC-1) |
| `SourceEncodingTest` | a PHP / JS source under `app/`, `resources/`, `lang/`, `packages/EasyCo/*/src` that is not valid UTF-8 (FIX-1) |
| `MoneyDisplayDoorTest` | money turned into text by hand (`number_format(`, `/ 100`, `* 100`, `%.2f`, `toFixed(`) outside the one formatter (VAL-4e) |
| `StorePickerTimezoneTest` | a Filament date-time picker not pinned to the store's wall clock (VAL-4e) |
| `ListedReachableDoorTest` | a list that decides on `catalog_visibility` itself, or asks whether a page is reachable (VAL-4a.3) |
| `SellabilityDoorTest` | a decision on the «may be sold» flag outside `SellabilityPolicy` (VAL-4a.2) |
| `MailLogSendDoorTest`, `MailProviderDoorTest` | mail sending and providers |
| `UploadedFileDoorTest` | file type and stored name of an upload |
| `PasswordFieldsUsePolicyTest`, `AdminLabelsTest` | password fields, admin labels |
| `BuiltInActionsAreAuthorizedTest` | a built-in Filament action in `app/Filament` that is not tied to a permission (SEC-5e) |
| `CourierCodeLiteralTest` | a courier code written as a literal outside `CourierDirectory` and the courier packages, in PHP, Blade and `resources/js`; the map script's shapes come from `CourierDirectory::mapShapes()` (VAL-2c, FIX-1) |
| `WaybillRulesDoorTest` | a second reader of a courier's waybill mode (COUR-4c) |
| `CollectOnDeliveryRowsDoorTest` | a second builder of the rows behind the amount to collect (COUR-4e) |
| `OrderPaymentsDoorTest` | the readers of an order's payment rows, and no row chosen by its place or by the attempt time (PAY-1) |
| `PaymentMethodRulesDoorTest` | a second reader of how a payment method's money arrives (PAY-2) |
| `PaymentMethodLiteralTest` | a rule taken on a payment method's name instead of its descriptor (PAY-2) |
| `ProviderPaymentDoorTest` | a second writer of captured money or of a paid payment session (PAY-3) |
| `ModuleBoundaryDoorsTest` | the draft verifier before any write or call, the tracking-number rule's single home, the settings repository out of module code, the panel's sanitiser and data (SEC-5d) |
| `CheckModuleCommandTest`, `CoreUseScannerTest` | the module check `php artisan easyco:check-module <path>` (`app/Modules/Check`, VAL-2e): static, never runs the module; it shares the scanner of these tests (`app/Support/Scan`) |

`validation-architecture.md` §6 is the registry of these tests; a new test is added there in the same change.

---

## 9. Where to read next

| Question | Doc |
|---|---|
| What rule owns this value or state change? | [validation-architecture.md](validation-architecture.md) |
| What may a module call? | [module-api.md](module-api.md) |
| How do I write a module? (steps, rules, the check, a release; the starter is `examples/module-skeleton/`) | [module-guide.md](module-guide.md) |
| How does the page cache work? | [storefront-cache-contract.md](storefront-cache-contract.md) |
| How is it deployed? | [deploy-docker.md](deploy-docker.md) |
| How does CI run? | [ci.md](ci.md) |
| A domain in depth | the `*-domain-design.md` of that package (check its status line first) |
