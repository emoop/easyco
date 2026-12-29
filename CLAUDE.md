# CLAUDE.md — EasyCo

Persistent project context for Claude Code. Read this before touching
any file. This captures stable, cross-session principles — not
task-specific decisions (those live in packages/EasyCo/documents/*.md,
read the relevant one before working in that domain).

## What this project is

EasyCo: a modular Laravel commerce platform. Business domains are
independent composer packages under packages/EasyCo/{DomainName}/, each
with its own composer.json, src/, tests/, database/migrations/, wired
into the main app via Laravel path repositories and a
{Domain}ServiceProvider. Rebuilt from a clean Laravel install after an
earlier Bagisto-based attempt — see README.md's "What it is." The app layer
(app/: admin, storefront, API, checkout, mail, console) joins the packages;
packages/EasyCo/documents/architecture-map.md is the one-page map of layers,
packages, doors and flows (it changes in the same commit as a door, package
or layer rule).

Domains (packages/EasyCo/*), one line each:
- Pricing: Money/Currency/Price, DefaultCurrency, price lists and resolution, product costs.
- Catalog: Product/Variation aggregate (SIMPLE/VARIABLE), attributes, brands, categories, tags, seasons, collections, templates, measurements.
- Media: images and videos, the processing pipeline, the upload type check.
- Inventory: one stock quantity per variation.
- Cart: guest and account carts, expiry, the checkout claim.
- Promotions: discount codes, eligibility scopes, redemptions.
- Order: the web order envelope and its address snapshot.
- OperationalSales: the sale ledger (Client/Transaction/SaleLine/InstallmentPlan).
- Payment: payments, refunds, receipts, payment adapters.
- Account: customer accounts, password policy, account tokens.
- Address: delivery addresses (street or pick-up point).
- Staff: staff, roles, the Permission vocabulary.
- Shipping: zones, classes, methods, rates, pick-up points, settlements, carrier contracts.
- Shipments: waybills (shipment, parcels, events).
- CourierBoxNow / CourierEcont / CourierSpeedy: one courier adapter each, on Shipping.
- Values: shared pure-PHP value objects (`EmailAddress`, `PhoneNumber`, the phone keys), used by the domain packages and the app.
- Extensibility: WordPress-style Hook actions/filters.
- Modules: module manifest, registry, gate, licence (paid modules, module-api.md; writing a module: module-guide.md, starter in examples/module-skeleton/, not loaded by the core).

Read each domain's packages/EasyCo/documents/{domain}-domain-design.md
(where one exists) before working in it.

## Hard architectural rules (read the reasoning in the domain docs before deviating)

1. **Domain layer is pure PHP, framework-agnostic.** Product, Variation,
   Money, Client, SaleLine, InstallmentPlan etc. never import
   Illuminate\Support, never know about Eloquent, never know a cache or
   a Hook system exists. Persistence lives in a separate
   Persistence/Eloquent/ subfolder implementing Contracts/ interfaces
   the domain layer defines.

2. **Every business invariant enforced by app code must ALSO be a real
   DB constraint wherever physically possible** (unique indexes, FKs).
   Application-layer validation alone is never sufficient for
   correctness-critical invariants (uniqueness, referential integrity).
   See catalog-domain-design.md §"Variation combination uniqueness".

3. **Unique-constraint collision detection: check SQLSTATE (23000) +
   driver-specific error code (MySQL 1062, SQLite 19) via
   QueryException::$errorInfo — never $e->getMessage() string matching.**
   This is now the required pattern for any future unique-constraint
   handling (catalog-domain-design.md §7). Implemented twice already
   (attribute_signature, sku/slug) — both had to be fixed after an
   initial MySQL-only version silently failed against SQLite.

4. **Historical identity is never destroyed or reassigned.** No hard
   delete of any record that has HISTORY - history meaning a financial
   record references it by id, primarily an
   `operational_sales_sale_lines` row (`priceable_id`, any type: sale,
   refund, reservation, settlement). Such a record is never deleted and
   never orphaned: soft-delete / archive-status / append-only-new-row
   patterns only. A record referenced ONLY by configuration (a
   `pricing_price_list_items` row, a `pricing_product_costs` row, a
   `cart_lines` row, a product-scoped `promotion_scopes` /
   `pricing_price_list_scopes` row, a media or taxonomy pivot) is not
   protected by this rule and may be hard-deleted - but only through the
   sanctioned deletion operations, and only after the app-layer
   deletability check in catalog-domain-design.md §3.19. See Catalog's
   Variation lifecycle and operational-sales-domain-design.md §3.2
   (SaleLine immutability - a correction is always a NEW row referencing
   the old one, never an in-place rewrite).
   **The one exception (ACC-4b, acc-4-gdpr-design.md D8): the retention
   anonymisation of an order.** `Order::anonymise()` is the second
   allowed mutation of an order after `assignId()`, a narrow, documented
   exception of the same kind as rule 7's: PERSONAL fields only (name,
   email, phone, street, postcode, region, settlement, pick-up point
   description, customer note, second recipient email, plus the
   copies of them in the placement snapshot, the invoice details, the
   attribution and the free-text reasons); ONLY after the merchant's
   retention period (`privacy.order_retention_years`, default 10) and
   only for a FINISHED order (delivered, cancelled, refunded); ONE-WAY;
   recorded in the order history («анонимизирана на …»). Amounts, lines,
   statuses, dates, the number, shipping and the payment method never
   change. It is lawful erasure of data whose period has ended, not a
   rewrite of history; nothing else may rewrite an order in place.

5. **MySQL/MariaDB identifiers have a 64-char limit.** Laravel's
   auto-generated names can exceed it, especially on long table names
   with multi-word FK columns. ALWAYS give explicit short names to
   unique()/index()/foreignId()->constrained() calls proactively —
   don't wait for a migration to fail. Verify with a quick length check
   before writing the migration.

6. **MySQL's non-transactional DDL means a failed migration can leave
   partial state behind.** Never blindly re-run a fixed migration —
   check for and clean up any partially-created table/column first.

7. **A structural/ownership reference (e.g. an aggregate-owned child's
   parent-id) may get a narrow, one-time backfill method even on an
   otherwise-immutable class** (e.g. Variation::assignProductId(),
   SaleLine::assignTransactionId()) — this is NOT a violation of business
   -fact immutability, it's a different category of field. Document the
   distinction explicitly wherever it's used.

8. **Never hardcode a single default currency/locale/language.** Bulgaria
   adopted the euro on 1 Jan 2026 — a hardcoded BGN default already broke
   once in this codebase. Use EasyCo\Pricing\DefaultCurrency (fail-loud,
   configurable via config('services.pricing.default_currency')), and
   apply the same "configurable, fail-loud, no silent guessing" posture
   to any future default-value decision.
   **Tone (Bulgarian):** Admin texts use «вие»; storefront pages use «ти»; API answers and mails to customers use «Вие».

9. **Cross-domain references are always by id/string contract, never by
   direct package dependency**, UNLESS the referenced thing is a pure
   value object being legitimately reused (e.g. OperationalSales depends
   on Pricing for Money — a value object, not a domain aggregate — but
   OperationalSales must NEVER depend on Catalog; Variation references
   stay plain priceableId strings). Catalog never depends on Pricing
   either, for the same reason.

10. **Hooks (packages/EasyCo/Extensibility) are the extensibility
    mechanism** for anything a merchant should be able to customize
    without touching core code (see extensibility-design-and-hooks.md).
    Actions (Hook::fire/action) for "something happened, react" — filters
    (Hook::apply/filter) for "transform this value". Domain packages
    NEVER call Hook:: directly — only app/ layer code does. Add new hooks
    to the Hook Reference table in the same commit.

11. **Before writing any validation, normalisation, limit, or state change
    for money, stock, prices, promotions, phones, emails, dates, courier
    codes or tracking numbers, look it up in
    packages/EasyCo/documents/validation-architecture.md §3. If it has an
    owner, call the owner; never write the check again. A new rule gets an
    owner, a line in §3 and an architecture test in the same change.**

## Working relationship / expected behavior

- **Scope discipline: do NOT expand scope beyond what was explicitly
  asked**, even if you notice an adjacent problem. Instead, REPORT what
  you found and stop — flag it, don't silently fix it or silently ignore
  it. This has repeatedly caught real bugs before they compounded.
- **Never silently adjust a test's expected behavior to make it pass**
  if the actual behavior seems wrong — report the discrepancy and ask.
- **Never fabricate a test result.** Always actually run the suite and
  show real output.
- **Push back, in writing, when something looks like a real risk** —
  don't default to compliance for its own sake.
- When finishing a unit of work, report: what changed, why, what you
  explicitly did NOT do (and why), real test output, and any open
  concern needing a decision.
- Migrations, new columns, new unique constraints: run them against the
  real dev database and confirm (e.g. SHOW CREATE TABLE), don't just
  trust that the migration file "looks right."
- **A persistent queue worker boots the app once and keeps running that
  same booted state.** On the owner's Windows machine it is
  `easyco-queue-worker` (an NSSM service); in the Docker stack it is
  the `queue` container (same image as `app`, restarted by a deploy,
  and it exits by itself after `--max-time=3600`). After changing any
  queued job class (ProcessMediaAssetJob today, any future one), run
  `php artisan queue:restart` (every worker that shares the app's cache
  exits after its current job; the NSSM service and the container,
  `restart: unless-stopped`, start it again), or restart the service /
  container directly, before considering the change live —
  otherwise the running worker keeps executing the OLD code against
  real uploads even though the test suite and the source file both
  show the fix. State explicitly in the task report that this was
  done; never assume it's implied.

## Build / test

- `composer update {package} --with-dependencies` to wire a new/changed
  EasyCo package into the root app (not a full `composer update`).
- `php artisan migrate` for the app; each package's own PHPUnit suite can
  also run standalone via its own phpunit.xml (see
  packages/EasyCo/{Domain}/tests/bootstrap.php — a manual PSR-4
  autoloader, since this sandbox/environment has no packagist access for
  fresh `composer install` on new packages in some contexts — check
  whether that's still true before assuming it).
- Full app test suite: `php artisan test`. The owner runs the full suite
  once a day; in between, run the targeted tests.
- **Run tests with `PAO_DISABLE=1` and `--display-warnings`, so warnings
  and deprecations are seen locally as CI sees them.** (laravel/pao
  shortens the output of an agent's run to one JSON line and drops the
  PHPUnit warnings.)
- The full suite in parallel on this machine (PERF-T1), Git Bash:
  `PAO_DISABLE=1 php artisan test --parallel --processes=2 --display-warnings`
  (PowerShell: `$env:PAO_DISABLE=1; php artisan test --parallel --processes=2 --display-warnings`).
  Two processes on purpose (owner's choice, about 26 min): the machine
  stays usable for other work. 4 takes about 17 min and all four cores.
  Each process gets its own database `<test database>_p<N>` and its own
  storage and temp folder, created automatically
  (tests/Support/ProcessIsolation.php). Never two test runs at once: they
  share those. Do not go above 4: it is not faster here, and with
  MySQL's default `table_definition_cache` it fails with error 1615
  "Prepared statement needs to be re-prepared".
- `php artisan db:seed --class=DemoPromotionsSeeder` seeds four demo
  promotion codes (DEMO10, DEMOFIX, DEMOONCE, DEMOSCOPE) for manually
  exercising cart → checkout → order end to end — not registered in
  `DatabaseSeeder`, dev/staging only (refuses in production), idempotent
  to re-run. See admin-panel-design.md §14.

## Deferred, tracked (don't rebuild speculatively, don't lose track)

Only what is still open; each item names where it is tracked.

- Commerce Knowledge Layer — concept only, see
  commerce-knowledge-layer-concept.md.
- Abandoned-cart recovery via a `cart.abandoned` Hook (also flags a
  Pricing-owned single-use discount-code generation need, triggered by
  Cart, not owned by Cart) — see cart-abandoned-recovery-note.md.
- Barcode generation as a Hook listener on `catalog.variation.barcode`
  (the filter is applied, no listener is registered; the SKU listeners
  exist) and the scanner-driven bulk-entry UX — see
  barcode-bulk-entry-ux-note.md and catalog-domain-design.md.
- Embedded AI setup/config assistant — must route every suggested
  action through the domain layer like any other caller, never raw
  Eloquent; suggest-then-confirm only — see embedded-ai-assistant-note.md.
- Product/Brand slider widget (dynamic, Catalog/Pricing-backed, distinct
  from the static Hero Slider) — see product-brand-slider-widget-note.md.
- Media: an idea (not a decision) for SEO-driven variant pruning on
  archived products — see media-cleanup-and-storage-optimization-note.md §2.
- Product archival strategy (Catalog domain): two distinct out-of-stock
  archival modes ("Sold Out" page vs. redirect-to-category) — see
  product-archival-strategy-note.md.
- Notes written before the deployment and security work, to be read
  against what is built now (docker/, deploy-docker.md,
  validation-architecture.md) before acting on them:
  server-stability-observations.md, bot-traffic-and-rate-limiting-note.md.

## Do not touch without explicit instruction

Product.php, Variation.php, VariationSignature.php, and the SIMPLE↔VARIABLE
transition methods in Catalog are considered frozen/stable as of the v1
hardening pass — treat any request to modify them as needing extra
confirmation, not routine work.