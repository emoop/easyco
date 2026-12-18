# Data boundary and validation architecture

Binding for the core and every module. Each VAL package updates §3 and §6 in the same change.

Source: the VAL-0 inventory (2026-12-12). `CLAUDE.md` and `module-api.md` link to this document.

This document is binding for the core and for every module or extension. A rule that is not followed here is enforced by an architecture test. A rule that has no test yet is marked **planned** and gets one in the package named next to it.

---

## 1. The rule

**Every rule about data has exactly one owner in the code. Everything else calls that owner. Nobody writes the check again.**

That covers how data comes in (parsing, validation, normalisation), how it is changed (stock, prices, limits), and how it goes out (display, keys, payloads to couriers).

Three consequences:

1. **Parse at the boundary.** Raw input (a request field, a form value, a console argument, a job payload, a module's return value, an external API response) is turned into a value object or a refusal **at the point where it enters**. Code inside the core never receives a raw phone, email, price or date string.
2. **Change state through one door.** A stock quantity, a price, a promotion's usage or a tracking number is changed only through its service. No direct `DB::table()` or repository write from anywhere else.
3. **Format at the exit.** Money, phone numbers and dates are shown through their formatter, never with `number_format()`, `/100` or a hand-written date format in a view.

---

## 2. The four kinds of owner

| Kind | What it owns | Example | Who may create or call it |
|---|---|---|---|
| **Value object** | the shape of one value: valid or not, its normal form, its key | `PhoneNumber`, `EmailAddress`, `Money` | built only through its own factory (`::from()` / `::parse()`); immutable |
| **Policy** | a business decision that needs data from the store | `SellabilityPolicy`, `PasswordPolicy`, `StaffPermissionPolicy` | called by services and boundaries; never re-implemented |
| **Writer / adjuster** | one kind of state change, with its locks, audit and hooks | `StockAdjuster`, `PromotionWriter`, `OrderTrackingRecorder` | the ONLY code that writes that state |
| **Formatter** | how a value is shown or sent out | `PriceFormatter`, store-time display | views, mails, PDFs, API resources |

### 2.1 How a value object is built

Every value object offers the same three entry points, so the form, the API and the domain run the **same code**:

```php
PhoneNumber::from(string $raw, ?CountryCode $country): PhoneNumber   // throws InvalidValue with a stable code
PhoneNumber::tryFrom(string $raw, ?CountryCode $country): ?PhoneNumber
PhoneNumber::rule(?CountryCode $country): ValidationRule              // for FormRequest and Filament; calls from() inside
```

- `rule()` never has its own regex. It calls `from()` and turns the error code into a message.
- The constructor is private. There is no other way to get the object.
- The object carries its normal form (`->e164()`), its key (`->key()`) and nothing that can change.

### 2.2 Errors and messages

- A value object or policy refuses with a **stable error code** (`phone.needs_country`, `stock.changed_meanwhile`), never with a finished sentence.
- The boundary turns the code into text from the language files:
  - pages use «ти»;
  - API answers and mails use «Вие».
- One code, one message in each register. A module adds its own codes under `modules.<code>.*`.

---

## 3. The registry

One line per rule. **Status** says whether the owner is in force today or arrives with a later package.

### 3.1 Values

| Value | Owner | Status | Forbidden elsewhere |
|---|---|---|---|
| Phone number + its identity key | `PhoneNumber` (`EasyCo\Values`, E.164 + region; built ONLY by `App\Services\PhoneNumbers::parse(raw, country)`: a national number needs the country); ONE key: `PhoneNumber::key()` = the E.164 (`+359888123456`), asked for through `PhoneKeys::for(raw, deliveryCountry)` | in force (VAL-3). The country of a key is the order's DELIVERY country (a block typed by hand asks for one), not the store's. `+359888…`, `0888…` (with BG), `00359888…` and `888…` (with BG) are one key; a Greek national number in a BG store is keyed by its delivery country. The order's key (`orders.phone_key`), the promotion identity, the checkout block check, the blocks, the block hint, the customer search, the privacy hash and the suppression list (now also CHECKED at checkout consent) all ask `PhoneKeys`. The saved-address path (`address_id`) writes the saved phone, in E.164, on the order. BOX NOW's `^\+[1-9]\d{7,14}$` stays the courier's own rule, applied to `PhoneNumber->e164()`. The stored keys were rebuilt by the migration `2026_12_18_000001_rekey_phone_identity_keys` (idempotent; `php artisan orders:rebuild-identity-keys` does the same; 10 000 test orders, a quarter of them already right, took about 27 s, and a second run about 1 s; `down()` gives the old shape back, the `u:` keys losing their prefix); the CHECK `ord_phone_key_check` is `^([+][1-9][0-9]{6,14}|u:[0-9]{9})$` | `IdentityKeys::phone(` (gone); `PhoneNumbers::identityKey` (gone); any `preg_replace('/\D` that builds a phone key; `new PhoneNumber(` / `fromVerifiedParts(` outside `PhoneNumbers`; `PhoneKey::forE164(` / `forUnverifiedDigits(` outside the value classes. Pinned by `PhoneNumberDoorTest` |
| A legacy phone that cannot be parsed | `UnverifiedPhone` (`EasyCo\Values`), with its own key type `u:` + the last nine digits (fewer than nine digits: no key) | in force (VAL-3). A value that does not read as a number in its country (an old order, a block typed by hand in a country where it does not read) is kept under this key and never compared with a `PhoneNumber` key | mixing it silently with `PhoneNumber`; a `u:` key built anywhere but `UnverifiedPhone`. Pinned by `PhoneNumberDoorTest` and `PhoneKeyTest` |
| Email | `EmailAddress` (`EasyCo\Values`): trim + `mb_strtolower`, max 254, ONE validator (`FILTER_VALIDATE_EMAIL`); gmail dots and `+tags` stay as typed | in force (VAL-3). Used by registration, login, forgot / reset / resend, the email change, the checkout email, `recipient_email`, the invoice email, the privacy requests and log, the lockouts, `IdentityKeys::email` (no cut to 255), the staff email, `Account` and the HTML `maxlength` of the forms (`EmailAddress::MAX_LENGTH`). In a form or an API field: the `App\Rules\ValidEmailAddress` rule (a too-long address gets `validation.max.string`, any other failure `validation.email`) | `strtolower(` / `mb_strtolower(` on an email; Laravel's bare `email` rule; Filament's `->email()`; `filter_var(..., FILTER_VALIDATE_EMAIL)`; a literal `maxlength` on an email input. Pinned by `EmailAddressDoorTest` |
| Postcode | `PostalCode(country)` through `BgPostcodes` | planned (VAL-3 part 3, proposed, not built). Today: only the checkout checks the format | a postcode regex outside it |
| Country code | `KnownCountryCode::normalize` → `CountryCode` | exists (rule); VO planned, VAL-3 | `strtoupper(` on a country |
| Money | `Money` + `Currency`; parsing admin input through `MoneyInput` | exists. VAL-2c: the upper bound of an amount that comes from a module, a courier or a hook is `MoneyInput::maxMinor(currency)` (9 integer digits and the currency's decimals: what `MoneyInput::parse()` also accepts), asked through `MoneyInput::withinBound()`. Planned: `Money` itself across the courier and shipment boundary | `float` for money; `number_format(` with `/ 100`; a raw `*_minor` int crossing a package boundary |
| Percent | `BasisPoints` + one `Rounding` policy | planned, VAL-4 | percent maths outside it |
| Quantity | `Quantity` (integer, 1 … the configured maximum) | planned, VAL-4. Today: the cart caps at 99, but the guest-cart merge and order editing do not | a quantity check outside it |
| Date and time typed by a person | `App\Support\StoreDateTime::parse(text)` → a UTC instant. Text without an offset is read in the store's time zone; ISO 8601 text with an offset keeps it. Dates after 2038-01-19 03:14:07 UTC are a validation message (`fitsTimestamp()`). A store date-time picker is pinned with `->timezone(StoreDateTime::pickerTimezone())` and filled with `StoreDateTime::toStoreText()` | in force (VAL-1): price lists, promotions (form and API), the top-bar banner. Planned, VAL-4: the date pickers outside the writers — the refund `paid_out_at` (not pinned, read as UTC) | `new DateTimeImmutable($input)` / `Carbon::parse($input)` on request or form data; a store date-time picker without `pickerTimezone()` |
| Courier code | `CarrierCode`, built only through `CourierDirectory::canonicalCode`; the three codes are written once, as the constants `CourierDirectory::BOXNOW`, `ECONT`, `SPEEDY` | exists (function and constants); VO planned. The literal ban is in force (VAL-2c): `CourierCodeLiteralTest` | a string literal `'boxnow'`, `'econt'` or `'speedy'` (any case, the whole literal) in `app/`, `config/`, `routes/`, a Blade view or a package other than the three courier packages, outside `CourierDirectory` |
| Tracking number | `EasyCo\Shipping\Carrier\TrackingNumber`: 4 to 64 characters, letters, digits and hyphens (64 = the narrowest column that stores it, `shipments` and `shipment_parcels`). Staff's manual entry, a gateway's answer (`CreatedShipment`, `ShipmentLabel`, a parcel's number) and `OrderTrackingRecorder` for every source call it | in force (SEC-5d); `ModuleBoundaryDoorsTest` pins that no other file writes a length or the pattern on a tracking-number line | a length or pattern check outside it |
| Free text from a person | the `PlainText` / `PlainMultilineText` rules plus a maximum length | exists; missing on order notes and refund reasons (VAL-4) | a text field that writes to the database without both |
| HTML from a person or a module | `DescriptionSanitizer`, `HtmlBlockSanitizer`, mail `HtmlSanitizer` | exists; a module's panel passes the panel profile of `DescriptionSanitizer` (`App\Modules\ModulePanelSanitizer`, called by `VoucherBlock::renderPanel()`) before it is printed: SEC-5d. VAL-2a: its `class` keeps only the tokens of ONE constant, `ModulePanelSanitizer::CLASSES` (the panel styling kit, module-api.md §9, `public/css/admin/module-panel.css`); the tooltip attributes (`tabindex="0"` on an `ec-tip`, `role="tooltip"` and an `ec-…` id on an `ec-tip__text`, `aria-describedby` with such ids) are kept only in that form; `style`, `on*`, Alpine and any other `aria-*` / `role` / `tabindex` are still dropped; `ModulePanelKitTest` pins the constant against the stylesheet and the document | `{!! !!}` on anything that did not pass a sanitiser; a class list of a module's panel written anywhere but the constant |

### 3.2 Decisions

| Decision | Owner | Status |
|---|---|---|
| Can this be sold, shown, counted as available | `SellabilityPolicy`, with one explicit mode per caller (storefront, cart, admin search, sort price) | planned, VAL-4. Today `PurchasableVariations` for selling, and separate copies for visibility |
| Is this on sale | `PriceQuote::isOnSale(regular, final)`: the final unit price is lower than the regular price. Checkout and the order editor (`exclude_sale_items`) and `PriceQuote::isDiscounted()` use it | in force (VAL-1) |
| Is a price allowed | `EasyCo\Pricing\RestrictedPriceWriteGuard` (sale < regular, including the product-level regular a variation falls back to), called by `ProductPricingAndStock` before every price write; ≥ 0.01 in the same write and in the product forms (`ProductResource::MIN_PRICE`, `saleBelowRegularRule()`) | in force (VAL-1). No API writes prices today |
| Is a promo code valid, and are its limits reached | `PromotionValidator` (soft check), `PromotionRedeemer::redeemAtomically()` (the final check under the lock). Counts that decide are locking reads. A code an order already carries (`validate(..., keptOnOrder: true)`, the order editor) is not re-checked for being active, its dates or its usage limits; its minimum and maximum spend are, and crossing one removes the discount (`OrderEditor::keptCodeRemovedByEdit()` announces it) | exists; limits fixed in SEC-5b; «new customers only» under the lock in VAL-1; the kept code in VAL-1 / VAL-1.1 |
| Who is «the same customer» | `PromotionCustomerHistory` (the account, the email key, the phone key); its locking reads `redemptionsForShare()` and `hasPreviousOrdersForShare()` lock only that customer's rows — one index lookup per identity | exists; the lookups in VAL-1.1 (`tests/Feature/Concurrency/CustomerLockScopeTest`) |
| Password strength | `EasyCo\Account\Security\PasswordPolicy`, configured by `PasswordAudience`: at least 8 characters for customers and 12 for staff, counted in UTF-8 characters (`mb_strlen`, a Cyrillic letter is one; STAFF-fix-1.1); at most 72 bytes (what bcrypt reads); not the email; not a common password. The Laravel/Filament boundary is `App\Rules\PasswordRule::staff()` / `::customer()`; `staff:create-administrator` uses `PasswordRule::staff()->message()`. Existing hashes are not re-checked | in force (customers ACC-1; staff STAFF-fix-1: admin create/edit and the console command) |
| Does the chosen mail setup work (may it be saved) | `App\Mail\Check\MailSetupCheck`; the provider or server itself is asked only through `MailTransport::verify()` behind `MailVerifier`; the sender address is `MailConfigurator::fromAddress()`. A blocking failure writes nothing | in force (MAIL-1) |
| May a `mail_log` row be sent from the log | `App\Mail\MailTemplates::canBeSentFromLog()`, asked by `SendMailJob`: the order confirmation only; the trace row of an account mail is never sent | in force (MAIL-1.1) |
| May this staff member do this | `StaffPermissionPolicy`, `RefundPermissionPolicy`, `PaymentReconcilePolicy`; fail-closed; checked inside the service, not only in the UI | exists; staff and role writes check it in `StaffAdministration` (SEC-5c); the tracking number on an order checks `ORDER_MANAGE` of the acting staff member inside `OrderTrackingRecorder` (SEC-5d); SEC-5e: marking a refund paid out, cancelling one and accepting a short or over bank transfer also need `ORDER_MANAGE` (checked in `RefundStatusChanger` and `PaymentReceiptRecorder::acceptMismatch()`, after the channel / `PAYMENT_RECONCILE` / `REFUND_CANCEL` check, not only by what the order page shows); a receipt correction that makes the payment settled needs `PAYMENT_RECONCILE` (`PaymentReceiptRecorder::correct()`); a queued job that acts for a staff member asks `App\Services\QueuedActorGuard` when it runs (§3.3 «A queued job»); the built-in Filament actions of a resource answer through `AuthorizesViaStaffPermission::getAuthorizationResponse()` (below, §6) |
| May this staff member's built-in Filament action (Create, Edit, View, Delete, bulk delete) run | `App\Filament\Concerns\AuthorizesViaStaffPermission::getAuthorizationResponse()` (the answer Filament asks for the ability `viewAny`, `create`, `update`, `view`, `delete`, `deleteAny`, `replicate`, `reorder`: the matching `…Permission()` of the resource; any other ability is refused), and a built-in action outside such a resource is tied to a permission on the action itself (`authorize()` / `visible()` / `hidden()`). Filament allows an action when no policy exists, so the resource has to answer | in force (SEC-5e); `BuiltInActionsAreAuthorizedTest` (§6) |
| Who may open a page after it was opened | a page whose access depends on a permission or a setting checks it in `mount()` AND in `hydrate()` (every later request of the component): `ProductActivityLog` (`COST_VIEW`), `ActivityLogJournal` (its on/off setting and permission) | in force (SEC-5e) |
| Which address a link or a redirect carries | `App\Http\UrlScheme`: the scheme AND host of every generated absolute URL (`url()`, `route()`, signed links, `asset()`, redirects, canonical, og, sitemap, mail links) are those of `APP_URL` (`pinRootFromAppUrl()`, called by `AppServiceProvider::boot()`); `X-Forwarded-Host` is not trusted (bootstrap/app.php honours For, Port and Proto of a trusted proxy only) and the Varnish template unsets it before the cache | in force (SEC-5e); `ForwardedHostTest`, `docker/varnish/tests/forwarded_host.vtc` |
| How many failed sign-ins lock a sign-in | `App\Security\Lockout\LoginLockout` (staff panel, customers; `OwnPasswordLockout` for the own-password check): two counters in the cache. Per (email, IP): 5 failures per step, locks of 5 min, 30 min, 24 h; per ACCOUNT (the email, whatever the IP): 20 failures per step, locks of 10 min, 1 h, 24 h; both reset after 24 h without a failure and on a successful sign-in. `SECURITY_MODE` is `block` unless it is exactly `log` (then the lock is only logged). The refusal is one neutral message that is the same for an address that has an account and one that has not; the customer's password-reset path is not behind the lock. `config/security.php` | in force (SEC-5e); `AccountLockoutCounterTest` |
| May this staff member open a module's page | `App\Modules\ModulePageGate`, around every page a manifest lists (Livewire mount and every later request): `MODULES_MANAGE`, or the one permission the manifest names (`ModulePagePermission`; an unknown one makes the module invalid at load). The page's own `canAccess()` can only narrow | in force (SEC-5d) |
| Isolation and locks | sessions at READ COMMITTED; `RepeatableRead::transaction` where gap locks are needed | exists (SEC-5b), with an architecture test |

### 3.3 State changes

| State | The only door | Status |
|---|---|---|
| Stock quantity | SET: `App\Services\StockAdjuster` — `setIfUnchanged(expected, new)` for the admin forms and the API with `expected_quantity`, `set()` for a source of truth (the API without it, a product being created). ± CHANGE: the atomic `StockLevelRepository::increase()` / `decrease()`, for sales, returns and order edits | in force (VAL-1; `delta()` removed in VAL-1.1) |
| Promotion redemption | `PromotionRedeemer` | exists |
| Price lists, promotions | `PriceListWriter`, `PromotionWriter` (the promotion API goes through the writer too) | the API bypass is fixed in VAL-4 |
| Order data | the order aggregate and its repository (`edit_revision` bump, events) | raw `DB::table('orders')` writes are removed or whitelisted in VAL-4 |
| A line added to an order in the editor | `App\Services\OrderEditor` resolves every "add" change itself (`OrderAddLinePricer::pricedChange()`: the variation must be sellable now, the price, the cost, the name and the sku are the live ones; what the caller carried is replaced). The manual discount stays the caller's and is guarded by `ORDER_DISCOUNT` in `OrderLineEditor`. A discount value the form cannot read (a list, a boolean, an unreadable amount) is a validation message («edit_invalid_discount»), nothing is written | in force (SEC-5e) |
| Saved delivery addresses of an account (the limit of 20) | `AddressController::store()`: one transaction that locks the account's row first, counts, then writes, so two requests of one account queue up | in force (SEC-5e); `AddressLimitRaceTest` (two real MySQL sessions) |
| May this staff member upload, change or delete a picture | `App\Media\MediaRights`, the one place; the picker (`MediaPickerBrowser`, its fields), the «Медия» library (upload, details, delete, delete selected, delete all unused) and `DeleteUnusedMediaJob` (through `QueuedActorGuard`) all ask it. UPLOAD: `CONTENT_MANAGE`, `PRODUCT_MANAGE` or `TAXONOMY_MANAGE`, in both. The alt text (shared by every place that shows the picture) and the deletion follow where the picture is USED and need the permission of EVERY place that uses it, by the use's `kind` (`MediaRights::USAGE_PERMISSIONS`: `product`, `variation` → `PRODUCT_MANAGE`; `brand`, `category`, `season`, `collection`, `attribute_value` → `TAXONOMY_MANAGE`; `html_block`, `html_block_body`, `html_block_background`, `html_block_card`, `design`, `site_icon`, `site_logo` → `CONTENT_MANAGE`). A use registered by a module through the `media.usages` hook needs `CONTENT_MANAGE` whatever kind it names (only the classes of the built-in providers are mapped by kind). A picture nothing uses: `CONTENT_MANAGE` or `PRODUCT_MANAGE` (the library rule); for the ALT TEXT alone (not for deleting), the member who uploaded it (`catalog_media.uploaded_by` = the acting staff member, who must still hold an upload permission) may also set it while nothing uses it, so a brand manager can describe the logo just uploaded; once any place uses it, only the usage rule applies to everyone, the uploader included (SEC-5f.1). Reading the alt text is not a change: the picker shows it for the pictures it lists and shows the field read-only when the member may not change it; a changed text is refused with a neutral message and nothing written. `MediaDeleter` still refuses a picture that is used | in force (SEC-5f, SEC-5f.1); `MediaRightsTest`, `MediaRightsMapTest` |
| A queued job that acts for a staff member | `App\Services\QueuedActorGuard`, asked by `ProductMassEditChunk` and `DeleteUnusedMediaJob` when they run: the staff member still exists, is active and still holds every permission of the job (`ProductMassEditor::permissionsFor()`, `MediaRights::UNUSED_ASSET`); otherwise the job skips, logs the code `actor_not_allowed` and its ids, and writes nothing | in force (SEC-5e) |
| The password a customer's open session holds | `AccountPasswordController::change()` gives the session that changed the password the new `password_hash_customer`; every other session still holds the old hash and the old session version and ends on its next request | in force (SEC-5e) |
| Tracking number on an order | `OrderTrackingRecorder`, with a permission check and the `TrackingNumber` rule for every source | in force (SEC-5d): `record()` checks `ORDER_MANAGE` of the acting staff member (the `$actingStaffId` a system source carries, else the panel user; nobody = refused) and applies `TrackingNumber` for every source |
| A waybill on an order that may not ship | `App\Shipments\ShipmentService::statusAllowsVoucher()` (`confirmed` and nothing else) with `OrderStatusChanger::assertPaymentAllowsShipping()` (an unpaid bank transfer; `paymentAllowsShipping()` is the same function as a yes / no, not a copy). `ShipmentService::create()` refuses first (`order_not_confirmed`, a neutral notice that does not tell staff to confirm), before any lock, row or courier call, and again under the order's row lock; `VoucherBlock` asks the SAME two functions for `showForm` (VAL-2a.1), so the create form, the create button and a module's panel are not drawn for a cancelled, refunded, delivered, shipped or placed order, nor for an unpaid bank transfer (the block says why, `bank_transfer_unpaid`), and `ViewOrder::createVoucher()` refuses a direct call | in force (VAL-2a); pinned by `OrderVoucherBlockTest` (cancelled, refunded, delivered and an unpaid bank transfer: no form, no button, no panel view run, a direct call refused, nothing written, no carrier call; a paid bank transfer: form shown) and `ShipmentServiceTest::refusals`; the unpaid-bank-transfer rule is enforced by BOTH the page and the service | a copy of the status list or of the payment rule in a view or a page; a create button that is not behind `showForm` |
| A shipment created from a module's draft | `ShipmentService`, which runs `ShipmentDraftVerifier` (order id, courier, cash on delivery, phone) | in force (SEC-5d): `App\Shipments\ShipmentDraftVerifier` runs on every draft before any lock, row or courier call; a mismatch is a named refusal (`draft_order_mismatch`, `draft_carrier_mismatch`, `draft_cod_mismatch`, `draft_phone_mismatch`). `ViewOrder::createVoucher()` also asks `VoucherBlock::appliesTo()` and the form's own rule first |
| Site settings | core settings through their own service; a module writes only its own `modules.<code>.<name>` through `ModuleSettings`, whose every method goes through `EasyCo\Modules\ModuleSettingKey` (another namespace, another module's key, `enabled` and `licence` are refused); a module reads core settings through the read-only `App\Settings\Contracts\SiteSettingsReader`. `SiteSettingsRepository` is not in the module API | in force (SEC-5d). A module is PHP in the shop's process: the fence is the API and the tests, not a sandbox |
| A staff member or a role (create, edit, role change, password set by another person, deactivate / reactivate) | `App\Services\Staff\StaffAdministration`. The actor's rights are checked inside it (`StaffPermissionPolicy`, fail closed, no acting staff member is a refusal): a role is given, created or edited only when its permissions are a subset of the actor's own; another member is changed only when their current role is within the actor's; nobody changes their own role or deactivates themself; a change that would leave no ACTIVE Administrator is refused, after a row lock on the active administrators in the same transaction. Every active staff member changes their OWN password through `changeOwnPassword()` («Моят профил», no `STAFF_MANAGE` needed): the current password is checked and the wrong ones are counted per staff member (`OwnPasswordLockout`, 5 wrong ones lock the check for 5 min, then 30 min, then 24 h), the new one passes the staff `PasswordRule` and differs from the current one. A password set on a staff member's row, by themself or by another person, ends every other session of that member (the panel's `AuthenticateSession` compares the password hash kept in each session with the stored one); the acting session keeps the new hash and gets a new id. Every successful change is one entry in the activity log (`ActivityLogger`, entity types `staff` and `role`: role, password by self / by another, active state; role name and permissions added / removed), with no password and no hash; a refusal writes none. The console command creates the first administrator as the system actor (no rights check; the email rules apply). `StaffRepository` / `RoleRepository` saves and the aggregates' mutators are called from the writer only (`StaffWriteDoorTest`) | in force (SEC-5c, STAFF-2) |
| The type and the stored name of an uploaded file | `EasyCo\Media\Storage\UploadedFileType`, asked by `MediaStorageAdapter::store()`. That is the only door: the media library, the picker (product / variation / category / attribute-value / season / brand / collection / HTML-block / logo pictures), `ImportHtmlBlockFiles` and `POST /api/media` all end there. The type is found from the CONTENT (finfo), never from the client's name or MIME. The list is closed: JPEG, PNG, WebP, GIF, AVIF, HEIC, MP4, WebM, MOV (SVG is not on it). The extension is the canonical one of the type (a converted picture is `.jpg`); the name is a random UUID. A type that is not on the list is an `UnsupportedFileTypeException`: a field error in a form, a 422 on the API, and nothing is written. Forbidden elsewhere: a client-given name or extension in a stored path; `put(` / `putFile(` / `storeAs(` of an uploaded file; a second list of the library's MIME types; a `FileUpload` that stores on its own. The web servers serve `/storage` only with the extensions of `UploadedFileType::servedExtensions()` and send `nosniff` (`docker/nginx/default.conf.template`, `storage/app/public/.htaccess`). `easyco:media-audit` lists stored files that differ (report only) | in force (SEC-MEDIA) |

### 3.3a What the core checks of what a module or a courier hands back (VAL-2c)

Each line is a door from a module or a courier into the core. «Checks» means: a bad value is refused for that one item, logged (class, code and reason only: no amount, no text, no personal data), and the rest goes on; it is never a 500 on the storefront and never a broken row.

| Door | What comes back | The core checks | Owner | Test | Status |
|---|---|---|---|---|---|
| Rate provider (`RATE`) | the quotes of a carrier | each quote's currency (as before) and its amount: `0 … MoneyInput::maxMinor(currency)`. A quote above the bound is left out of the answer (logged `amount_out_of_range`); an answer with nothing left is «no quote» (the method is unavailable, or priced by its fallback) | `CarrierCallGuard::quotes()`, `MoneyInput::withinBound()` | `ShippingQuoteEndpointTest` (carrier rate above the bound; one bad rate among good ones) | checks (VAL-2c) |
| `shipping.quotes` filter | the list of methods | as before (a named refusal for a changed field); and an amount above the bound: THAT method is not offered in this quote (logged), the rest of the answer stands | `ShippingQuoteService::validatedFilterOutput()`, `MoneyInput::withinBound()` | `ShippingQuoteEndpointTest` (filter result above the bound) | checks (VAL-2c) |
| Pickup catalogue | the points of a courier | before any insert, each point: `PlainText::passes` on the reference, name, settlement, address, courier type and external id, and the width of each column (`PickupPointRepository::MAX_*`, pinned to the real columns). A bad point is skipped and counted (`skipped`, the run is `partial`); the chunk and the sync go on; the 80 % rule counts the valid points. The postcode is the one value that does NOT skip the point (VAL-2c.1): one that fails the Bulgarian rule (`BgPostcodes::isPostcode`) or is wider than its column is dropped and the point is stored with `postcode = null`; how many were cleaned is in one log line of the run (`Courier points kept without a bad postcode.`, carrier and count only), there is no column for it | `PickupPointSyncer::usable()` | `PickupPointSyncTest` (bad points; a bad postcode keeps the point; the 80 % rule; the widths) | checks (VAL-2c) |
| Courier checkout map | `origin()` and `url()` of a `CheckoutMap` | the origin is `https://host[:port]` (`CspSources::isOrigin`, the registry's own shape) and does not throw; the url is https, on that origin, with no user and no whitespace. Otherwise there is NO map for that courier (button, quote flag, endpoint and headers all agree), logged by courier code and reason; the checkout answers 200 with the list | `CheckoutMaps::for()` / `resolved()` | `CourierCheckoutMapTest` (bad origins, bad urls) | checks (VAL-2c) |
| Tracking link | `TrackingLink::trackingUrl()` | an absolute `https` address, no user, port 443 only, on a host the courier itself declares: its `hosts()` (both environments), the parent domain of each and `www.` on it (the API host `api.speedy.bg` declares `speedy.bg` and `www.speedy.bg`); exact hosts, no wildcard. Otherwise no link (the number is plain text) | `CourierDirectory::trackingHosts()` | `TrackingLinksTest` (a host the courier does not declare) | checks (VAL-2c) |
| Shipment create answer | `CreatedShipment` in the gateway's outcome | its `carrierCode` equals the courier that was asked. A different one is a recorded FAILURE of the attempt (closed code `carrier_code_mismatch`, in words in `lang/*/shipments.php`): nothing is created, live or written to the order, and the staff member may try again | `ShipmentService::moveToCreated()` | `TrackingNumberRuleTest` (a create answer for another courier) | checks (VAL-2c) |

### 3.3b What a module's panel says to staff, and where its defaults come from (VAL-2d)

| Door | What comes from the module | The core checks | Owner | Test | Status |
|---|---|---|---|---|---|
| Module refusal → the staff notice | `ShipmentRefusedException::forField($code, $key, $label)` from an assembler | the key `[a-z][a-z0-9_]{0,31}` and that the panel the page drew binds it; the label `PlainText`, not blank, ≤ 60 characters. A field that fails is ignored (the refusal is shown as its code says; closed reason logged). The notice is the core's sentence (`shipments.notify.field`, both registers) around the label, escaped; the named inputs get `aria-invalid` | `App\Shipments\RefusedField`, `VoucherMessages::fieldNotice()`, `ViewOrder::boundRefusal()` | `tests/Feature/Shipments/ModulePanelFieldRefusalTest.php` | checks (VAL-2d) |
| Module defaults → `voucherInput` | an array bound at `CarrierRegistration::panelDefaultsKey($code)` | at most 20 keys; key `[a-z][a-z0-9_]{0,31}`; value an int, a bool or a plain-text string ≤ 100 characters; the rest is ignored (closed reason logged). Seeded only for a key still unset, when the create form is shown; a value staff chose is never overwritten. The module still validates what it receives | `App\Shipments\PanelDefaults`, `VoucherBlock::panelDefaults()`, `ViewOrder::seedVoucherInput()` | `tests/Feature/Shipments/ModulePanelFieldRefusalTest.php` | checks (VAL-2d) |

### 3.3c What the core accepts of what a filter listener returns (VAL-2e)

A filter hook lets a module or an extension change a value the core then uses. The core does not trust the return. The check is set once on the registry (`HookRegistry::guardFilter()`, wired in `AppServiceProvider` to `App\Hooks\HookReturnGuards`), so **every** caller of the hook has it, today's and a future one. A listener's return that fails is **discarded**: the value from before that listener goes on to the next, and one warning is logged with the hook name, a description of the listener and a closed reason. **Never the value** (it can hold personal data) and never an exception message. A listener that throws still fails the write loudly (a filter is not contained, as before).

| Filter | What reaches | The core accepts | Owner | Test | Status |
|---|---|---|---|---|---|
| `catalog.product.base_sku`, `catalog.variation.sku` | the database (a unique column) | a string, plain text (`PlainText::passes`, no control or bidirectional character), not empty, at most 255 characters (the column). The domain still asserts non-empty | `HookReturnGuards` (`text`), `PlainText` | `HookReturnGuardsTest` | guarded (VAL-2e) |
| `catalog.variation.barcode` | the database (a unique column) | a string, plain text, at most 255 characters; the empty string means «none». Before VAL-2e `Variation::setBarcode()` took whatever came back | `HookReturnGuards` (`text`), `PlainText` | `HookReturnGuardsTest` | guarded (VAL-2e) |
| `catalog.product.slug` | the product's address (URL) and the database | a string of at most 255 characters. The FORMAT stays with `Product` (it throws at the write): not written a second time | `HookReturnGuards` (`slug`); format: `Product::assertValidSlug` | `HookReturnGuardsTest`, the Catalog tests | guarded (VAL-2e) |
| `privacy.export.sections` | the personal-data export (HTML and JSON) | an array in which **no section that was there is removed or turned into a wrong shape** («a filter can never remove core data», §4). A new section of a wrong shape is dropped by the builder and the rest is kept (as before). The builder no longer logs the exception message of a listener that throws | `HookReturnGuards` (`exportSections`), `PrivacyExportBuilder` | `HookReturnGuardsTest`, `PrivacyExportBuilderTest` | guarded (VAL-2e) |
| `media.usages` | which pictures are «in use» (a picture no provider uses can be swept) | an array in which **no provider that was there is removed**; an entry that is not a `MediaUsageProvider` is skipped and logged once by the registry, as before | `HookReturnGuards` (`mediaProviders`), `MediaUsageRegistry` | `HookReturnGuardsTest` | guarded (VAL-2e) |
| `storefront.checkout.express` | the checkout page (Blade views rendered in the express slot) | an array (not a string or a number). The page keeps an entry only if it is a view name (`HookReturnGuards::isViewName()`: `a.b` or `pkg::a.b`, letters, digits, `_`, `-`, at most 190 characters) **and** the view exists; the others are skipped | `HookReturnGuards` (`viewNames`, `isViewName`), `CheckoutPageController` | `HookReturnGuardsTest` | guarded (VAL-2e) |

The filters whose consumer already validates the return, and are not repeated: `shipping.quotes` (§3.3a), `storefront.header.elements` and `storefront.footer.blocks` (built-ins must come back unchanged, extensions cleaned by `cleanExtension`), `privacy.customer.lists` (a wrong entry is dropped, the page escapes), `shipping.method.form_fields` (only form components are kept, a failure is reported). `HookReturnGuardsTest` scans `app/` for every filter the core applies and fails when one is neither guarded nor named here.

### 3.3d One module per point (VAL-2e)

| Door | What comes from the module | The core does | Owner | Test | Status |
|---|---|---|---|---|---|
| Module points (`ModulePoints::provide`) | the claim of a point (assembler, panel, address orders) for one courier | **the first registered module keeps the point**; a second module's claim is refused (not registered), logged by codes only (module, point, courier, holder) and shown on its card in «Модули» (bg and en). The same module twice is a no-op. The refused module's container bindings for that point (assembler, panel view, panel defaults) are put back to the keeper's when its provider has finished booting | `ModulePoints::provide()` / `settle()`, `ModuleRegistry::bootOne()`, `ModuleConflictLines` | `ModulePointClaimTest`, `ModulesPageTest` | in force (VAL-2e) |

### 3.4 Output

| Output | Owner | Status |
|---|---|---|
| A price shown to a person | `App\Services\PriceDisplayFormatter` (symbol and position from the site settings); views use `App\Storefront\Support\PriceFormatter`, which calls it for minor units; `Money::decimalValue` | exists; the voucher block's `/100` is fixed in VAL-4 |
| A date shown to a person | the store zone: `StoreDateTime::toStoreText()` (form fields), `StoreDateTime::toLabelledStoreText()` («01.01.2031 12:00 (Europe/Sofia)», the activity log) | exists for Filament; forms and the promotion audit in VAL-1 / VAL-1.1; a shared helper for views and mails is still planned |
| A phone sent to a courier | `PhoneNumber->e164()` | VAL-2/3 |
| Personal data passed to a module view | `VoucherBlock::PANEL_KEYS` (an allow-list: order id, courier, state, attempt, whether the form shows, sizes, the amount to collect, the destination place, the order's parcel weight in grams: VAL-2b). No recipient name, phone, email or person's address; `destination.address` is the place's, and null for a street-address order | in force (SEC-5d); VAL-2b adds `parcelWeightGrams` (an int or null, not personal), pinned by `ModulePanelOutputTest` (the exact key list) |

---

## 4. Where data enters, and what each entry must do

| Entry | Must |
|---|---|
| Storefront and `/api` requests | validate with the owners' `rule()`, build the value objects in the controller or FormRequest, pass only value objects to services |
| Filament forms and Livewire actions | the same `rule()` in the form schema; a form never has its own regex or limit. Form values that feed a state change (stock, price) go through the writer, with the value the form loaded when it matters |
| Console commands and jobs | build value objects from arguments and payloads; refuse with a clear message and exit code 1 |
| Hook filters (a value a listener returns) | the core validates the returned value with the same owner as the original, or with a guard of its own where there was no owner (§3.3c). A filter can never remove core data (GDPR export sections, media usage). A refused return keeps the value from before the listener |
| Hook actions | listeners receive read-only data or a copy. They change state only through the doors in §3.3 |
| A module's draft or response (courier gateway, rate provider, pickup catalogue) | the core verifies it against the order and the owners before anything is stored |
| Responses from external APIs | parsed into value objects; a value outside the limits is a logged, handled error, never an uncaught exception after the external side has already acted |

---

## 5. For module and extension developers

**You must:**
- Use the owners in §3 for every value, decision and state change. If the owner is not in the module API list (`module-api.md`), ask for it to be added. Do not copy it.
- Write your own settings only through `ModuleSettings` (your `modules.<code>.*` keys).
- Return value objects from your drafts and providers (`Money`, `PhoneNumber`, `CarrierCode`, `TrackingNumber`).
- Add your own rules the same way: a value object or policy in your module, with `from()` / `rule()` and stable error codes.

**You must not:**
- Write a regex, length limit or normal form for a value that already has an owner.
- Write to core tables directly, or call a core class that is not in the module API list.
- Print HTML that has not passed a sanitiser.
- Trust any amount, phone or order id that came from the browser.

**The core checks you anyway.** Whatever a module returns goes through `ShipmentDraftVerifier`, the hook-return validators and the settings fence, and what a courier or a module hands back for rates, pickup points, the checkout map, tracking links and a create answer is checked as §3.3a lists. A module that breaks a rule fails loudly in the places it is a developer's mistake (a draft), and quietly for the one item in the places a customer is waiting (a rate, a point, a map): that item is left out and logged, and the rest goes on.

**Check your module before release:** `php artisan easyco:check-module <path>` (VAL-2e). It never loads your code; it reads it. It fails (exit 1, one finding per line with `file:line` and the rule; `--json` for a machine) when your `src/` uses a class or member of the core that `module-api.md` does not list (`api.class`, `api.member`), writes to or changes the schema of a core table (`table.write`, `table.schema`; also `table.read`), has a panel view with a `<style>`, a `style=`, Alpine, a `<button>`, `<form>` or `<script>`, a class outside the panel kit or a `wire:model` that is not `voucherInput.*` (`panel.*`), asks for a `requiresModuleApi()` this core does not satisfy (`manifest.api-range`) or is not of composer type `easyco-module` (`composer.type`). The rules are listed in `module-api.md` §13.3. It uses the same scanner as the architecture tests (`App\Support\Scan\PackageSourceScanner`). A pass is not a certificate: the core still checks what you hand back.

---

## 6. How the rules are enforced

Architecture tests in `tests/Unit/Architecture/` scan `app/` and `packages/EasyCo/*/src` and fail the build when a bypass appears. Each one names the file and line.

| Test | Forbids | Status |
|---|---|---|
| `RepeatableReadCallersTest` | a gap-lock method called inside a plain transaction | in force |
| `StockWriteCallersTest` | a stock write (`StockLevelRepository::save()` / `setIfQuantityIs()`, `StockLevel::setQuantity()`, a raw write on `stock_levels`) outside `StockAdjuster` and the atomic repository methods | in force (VAL-1) |
| `StoreDateTimeParsingTest` | `new DateTimeImmutable($` / `Carbon::parse(` on input in `app/Services/*Writer.php` and `app/Http` | in force (VAL-1) |
| date pickers | a store date-time picker (`DateTimePicker`) not pinned with `StoreDateTime::pickerTimezone()` | planned, VAL-4 |
| `CourierCodeLiteralTest` | a courier code written as a string literal (`'boxnow'`, `'econt'`, `'speedy'`) outside `CourierDirectory` and the courier packages, in PHP and Blade (with a scanner that is itself tested); the directory's constants equal the descriptors' codes | in force (VAL-2c) |
| `HookReturnGuardsTest` | a filter the core applies that is neither guarded (§3.3c) nor named as validated by its consumer; a refused return that reaches the value, is logged with its value or lets a built-in section or media provider be removed | in force (VAL-2e) |
| `ModulePointClaimTest` | two modules that both claim a point for a courier: the first keeps it, the second is refused, logged by codes and shown on «Модули»; the second's bindings replacing the keeper's | in force (VAL-2e) |
| `CheckModuleCommandTest`, `CoreUseScannerTest` | `easyco:check-module`: a clean fixture module passes, a fixture with one finding per rule fails with each rule found, the module code never runs; the scanner's own cases; the documents name every rule | in force (VAL-2e) |
| `PhoneNumberDoorTest`, `EmailAddressDoorTest` | `IdentityKeys::phone(`; a phone built or keyed outside `PhoneNumbers` / `PhoneKeys` / the value classes; a hand-made lower-case, validator, bare `email` rule or Filament `->email()` on an email; a literal `maxlength` on an email input (each with a scanner that is itself tested) | in force (VAL-3) |
| `AccountWriteDoorTest` | a write of the customer account model (`forceFill`, `->save()`, `update(`, `delete(` …) outside the Account domain and its repository, other than the two pinned with a reason; the email change and the password change use the repository | in force (SEC-ACC) |
| raw writes | frozen by `RawTableWriteTest` (ARCH-1); their removal is VAL-4 / VAL-2 / SEC-5e, as pinned there | in force (ARCH-1) |
| views | `number_format(` with `/ 100` | VAL-4 |
| text fields | an order text field without PlainText and a maximum length | VAL-4 |
| `PasswordFieldsUsePolicyTest` | a Filament password field (staff or customer) without `PasswordRule` of its audience, or with its own length/pattern rule; every password field is pinned and classified | in force (STAFF-fix-1) |
| `MailProviderDoorTest` | a mail provider's API host outside its transport; a second HTTP client factory; `Mail::extend` outside `MailTransportsServiceProvider`; `verify()` called around `MailSetupCheck` | in force (MAIL-1) |
| `MailLogSendDoorTest` | `new SendMailJob(` outside `MailDispatcher` | in force (MAIL-1.1) |
| `UploadedFileDoorTest` | a file write to a disk outside the pinned call sites (with a scanner that is itself tested); a caller of `MediaStorageAdapter::store()` / `storeAt()` that is not pinned; the client's extension read anywhere; the list of types named outside `UploadedFileType`; a `FileUpload` that stores on its own; `/storage` rules in nginx or `.htaccess` that differ from the door's extensions | in force (SEC-MEDIA) |
| `RawTableWriteTest` | a direct write (`DB::table()->update/insert/delete…`, raw SQL, a static or instance write on a model) to a table a package migration creates, outside that package's `src/Persistence/`; the derived tables are counted and every current site is pinned with its reason | in force (ARCH-1) |
| `PackageBoundaryTest` | in `packages/EasyCo/*/src`: a reference to `App\`; a reference to another package outside the pinned pairs, or a composer `require` that differs from them; Illuminate, Filament, Livewire or a Laravel helper outside Persistence/, Providers/, Seeders/, Jobs/, Database/ and `Laravel*` files, except the pinned files | in force (ARCH-1) |
| `StaffWriteDoorTest` | a `StaffRepository` / `RoleRepository` save, an aggregate mutator (`changeRole`, `changePasswordHash`, `deactivate`, `reactivate`, `rename`, `updatePermissions`) or a `Staff::create` / `Role::create` outside `StaffAdministration` and the system-roles seeder (with a scanner that is itself tested) | in force (SEC-5c) |
| `ModuleBoundaryDoorsTest` | `ShipmentService::attemptCreate()` that opens a row or calls the courier before `ShipmentDraftVerifier::verify()`, or sends the draft's own `toRequest()`; a new caller of a module assembler; a length (40, 64, 100, 128) or the letters-digits-hyphen pattern on a tracking-number line outside `TrackingNumber`; `SiteSettingsRepository` named in module code (package `Modules`, `app/Modules`, the module fixtures) other than the three pinned core doors; the repository in `module-api.md` or in a public signature of a listed class; `ModuleSettings` methods that skip `ModuleSettingKey::of()`; a module panel printed without `ModulePanelSanitizer` or given the whole block. **Limits:** it reads names, not behaviour: a module is PHP in the shop's process and can still use the container or the database facade; a length that is computed, or on a line that does not say «tracking», is not found | in force (SEC-5d) |
| `ModulePageGateTest` | a module page (without `canAccess()`, or one that says yes to all, or one that says no) that opens to staff without `MODULES_MANAGE` or the manifest's permission; an unknown manifest permission that loads | in force (SEC-5d) |
| `ShipmentDraftVerifierTest` | a draft of another order, courier, cash-on-delivery amount or phone that is locked, written or sent; an address order opened for a module that does not declare it | in force (SEC-5d) |
| `TrackingNumberRuleTest` | a number outside the rule accepted from staff, a gateway or a module; the recorder without a permitted actor; a gateway's bad number that leaves a shipment `requesting` | in force (SEC-5d) |
| `ModulePanelOutputTest` | a script, a handler, a style, a foreign `wire:` / Alpine binding or an image of a module's panel in the order page; a personal value in the panel's data; a module panel drawn (or its view run) for an order that may not ship; the panel's data keys other than the listed ones (the exact list is pinned, `parcelWeightGrams` included) | in force (SEC-5d, VAL-2a) |
| `ModulePanelFieldRefusalTest` | a refusal's field that is not a bound key, or whose label is not plain text or is over 60 characters, reaching the notice; a label printed unescaped; a panel default that is not an int, a bool or a short plain string, a 21st key, a default that overwrites a value staff chose | in force (VAL-2d) |
| `ModulePanelKitTest` | a class outside `ModulePanelSanitizer::CLASSES` kept; a kit class missing from the stylesheet or from the table in `module-api.md` §9.1 (or one in either that is not in the constant); a rule outside `.ec-panel`; an outside resource in the stylesheet; a tooltip attribute kept in another form; `style` / `on*` / Alpine let through next to a kit class; `module_api` not 1.9; the `aria-invalid` rule of §12.1 outside `.ec-panel` | in force (VAL-2a, VAL-2b, VAL-2d) |
| `BuiltInActionsAreAuthorizedTest` | a built-in Filament action (`DeleteAction`, `EditAction`, `ViewAction`, `CreateAction`, `DeleteBulkAction`, `BulkActionGroup`…) in `app/Filament` that is neither in a resource that uses `AuthorizesViaStaffPermission` nor tied to a permission on the call (`authorize`, `visible`, `hidden`), with a self-test of its scanner. **Limits:** it reads the call chain, not the permission it names | in force (SEC-5e) |
| `ForwardedHostTest` | an absolute URL, a signed link, a redirect or the sitemap line that takes another host than `APP_URL`'s, whatever `X-Forwarded-Host` says; `X-Forwarded-For` / `-Proto` no longer honoured from a trusted proxy; the Varnish template that no longer drops the header before its first `return` | in force (SEC-5e) |
| `AccountLockoutCounterTest` | one counter (per account or per (email, IP)) missing for staff or customers; a mode that defaults to `log`; a refusal that differs for an unknown account; the reset-password path behind the lock | in force (SEC-5e) |
| `MediaRightsMapTest` (`tests/Feature/Media/`) | a usage kind that a built-in provider produces (read from the provider's source, with a self-test of the scanner) with no entry in `MediaRights::USAGE_PERMISSIONS`; an entry no provider produces; a provider whose kind is not a literal | in force (SEC-5f) |
| `MediaRightsTest` (`tests/Feature/Media/`) | the picker, the library or the queued run that lets a member change or delete a picture without the permission of every place that uses it; a module's place mapped by the kind it names; upload for a member without one of the three permissions; a refused change that writes | in force (SEC-5f) |
| `ModuleSettingsFenceTest` | a module write, read or forget of `couriers.*`, `admin.*`, another module's key, `enabled` or `licence`; a reader that can write | in force (SEC-5d) |

Every architecture test also pins the list of allowed call sites. A new call site fails the test until someone looks at it and adds it on purpose.

---

## 7. Adding a new rule

1. Look in §3. If the rule has an owner, use it.
2. If it does not: write the value object, policy or writer in the right package, with `from()` / `rule()` and stable error codes.
3. Add a line to §3 in the same change.
4. Add, or extend, the architecture test that forbids the bypass.
5. Add the messages in both registers to the language files.

## 8. Review checklist

Every review of a change that touches input, money, stock, limits or output asks:
- Does this rule already have an owner? Is it used?
- Where else in the code is the same rule? Do they agree?
- Can this be reached by another path (API, admin, module, console, job) that skips the check?
- Do the tests cover two sessions at once, where money or stock is decided, and the store's time zone, where dates are typed?

---

## 9. Open points

- **Where shared value objects live** (`PhoneNumber`, `EmailAddress`, `CountryCode`): decided in VAL-3: the core package `easyco/values` (`packages/EasyCo/Values/`, namespace `EasyCo\Values`, pure PHP, no framework). `EmailAddress`, `PhoneNumber`, `PhoneKey` and `UnverifiedPhone` are there; `CountryCode` and `PostalCode` follow. The domain packages that need one list it in their `composer.json` and in `PackageBoundaryTest`. Putting it in the module API list (`module-api.md`) is a separate API step (a version bump), not done in VAL-3.
- **Rounding:** one policy for percent maths (per unit vs on the summed base; half-up vs floor for refunds). Decided in VAL-4 with the owner, with examples.
- Each VAL package updates the status column of §3 and §6 as part of its own change.
