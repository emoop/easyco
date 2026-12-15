[![Tests](https://github.com/emoop/easyco/actions/workflows/tests.yml/badge.svg)](https://github.com/emoop/easyco/actions/workflows/tests.yml)

# EasyCo

## What it is

EasyCo is a modular Laravel commerce platform for a single shop. Each business domain (pricing, catalog, cart, order, payment, shipping, …) is its own composer package under `packages/EasyCo/`, with its own tests and migrations, and talks to the others through small contracts and plain ids. The Laravel application in `app/` holds the pieces that join them: the admin panel, the storefront, the HTTP API, checkout, mail, and the console commands.

The project was rebuilt on a plain Laravel install after an earlier attempt on top of [Bagisto](https://bagisto.com/): wiring well-isolated domain packages into Bagisto would have meant changing its core or copying its admin views.

## Status: what runs today

- **Storefront:** server-rendered Blade pages (home, categories, brands, seasons, collections, product pages, search (opt-in, `STOREFRONT_SEARCH`), cart, checkout, customer account, content pages), behind an optional Varnish page cache.
- **Admin:** a Filament panel at `/admin` with its own `staff` login: catalog, prices and promotions, stock, orders, payments and refunds, shipments, customers, content, design, settings, staff and roles.
- **Checkout and orders:** guest and account checkout, discount codes, shipping methods, offline payment methods (cash on delivery, bank transfer), order editing, refunds, order history.
- **Shipping:** zones, classes and methods, pick-up points, and courier adapters for BoxNow, Econt and Speedy.
- **Mail:** transactional mail queued on its own queues, with the transport chosen in the admin.
- **Privacy:** data export, erasure and retention anonymisation for customers and orders.
- **Modules:** optional paid modules installed as composer packages through a documented API.
- **Deployment:** a Docker stack (nginx, php-fpm, queue and scheduler containers, MySQL, Redis, Varnish).

## Requirements

For local work without Docker:

- **PHP `^8.3`** with the extensions `intl`, `mbstring`, `gd`, `exif` and `bcmath` (plus `pdo_mysql`, `zip`, `fileinfo`, `curl`, `sodium` as in the CI image). Source: `composer.json` (`php`, `ext-intl`, `ext-mbstring`), `.github/workflows/tests.yml` (PHP 8.3 and the extension list), `Dockerfile` (`PHP_VERSION=8.3`).
- **MySQL 8.4.** The app and the test suite rely on row locks and DB constraints, so SQLite is not supported. Source: `.github/workflows/tests.yml` (`mysql:8.4`), `docker-compose.yml`.
- **Node 24** and npm, for the Vite build. Source: `.github/workflows/tests.yml` (`node-version: '24'`); the `Dockerfile` builds the assets with the same version (`NODE_VERSION=24`).
- **Composer 2.**
- **Docker** (Compose v2) only for the server stack or to try it locally.

## Quick start without Docker

```bash
composer install
cp .env.example .env
php artisan key:generate
```

Edit `.env`: `.env.example` defaults to `DB_CONNECTION=sqlite`, so set `DB_CONNECTION=mysql` and `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` for an empty MySQL database you created first (`migrate` creates the tables, not the database). `composer setup` runs the same steps (install, `.env`, key, migrate, `npm install`, `npm run build`) in one go once the database settings are in `.env`.

```bash
php artisan migrate
php artisan storage:link

# the data a fresh database needs (the same three seeders docker/install.sh runs)
php artisan db:seed --class='EasyCo\Pricing\Seeders\PricingSystemListsSeeder'
php artisan db:seed --class='EasyCo\Staff\Seeders\StaffSystemRolesSeeder'
php artisan db:seed --class='Database\Seeders\ContentDraftsSeeder'

php artisan staff:create-administrator      # asks for name, email and password

npm install && npm run build
php artisan serve                           # or the web server of your choice (Laragon, …)
```

Sign in at `/admin/login`.

**Queue worker.** Image processing and all mail run on the queue. Start a worker that serves the mail queues too:

```bash
php artisan queue:work --queue=mail-transactional,default,mail-marketing --tries=3
```

`composer dev` (`php artisan dev`) starts the dev server, a queue listener on the `default` queue only, and Vite; add the worker above when you want mail to be sent. Scheduled tasks run with `php artisan schedule:work`. How to run the worker as a service (NSSM on Windows, Supervisor on Linux) is in [ai-installation-assistant.md](packages/EasyCo/documents/ai-installation-assistant.md) and [production-requirements.md](packages/EasyCo/documents/production-requirements.md).

`php artisan db:seed` (the full `DatabaseSeeder`) also creates a demo `test@example.com` user and is meant for local use only.

## Quick start with Docker

The full guide (server preparation, Coolify, backups, first install) is [deploy-docker.md](packages/EasyCo/documents/deploy-docker.md). To run the stack on one machine:

```bash
cp .env.docker.example .env.docker          # edit: APP_URL, DB_PASSWORD, DB_ROOT_PASSWORD, PRIVACY_HASH_KEY
docker compose --env-file .env.docker --profile staging up -d --build
docker compose --env-file .env.docker exec app easyco-install     # first install, once
```

- The **`staging`** profile adds **Mailpit**, which catches mail; its web UI is bound to `127.0.0.1:8025`. There is no separate "local" profile.
- `EASYCO_MAIL_SANDBOX=true` (set in `.env.docker.example`) sends every outgoing mail to Mailpit, whatever transport the admin chose.
- `varnish` publishes no port; to open the site without a proxy, add a `docker-compose.override.yml` with `ports: ["8080:80"]` for it.
- Never commit `.env.docker`.

## Project layout

**Packages** (`packages/EasyCo/`), one line each:

| Package | What it owns |
|---|---|
| `Pricing` | `Money`, `Currency`, `Price`; price lists and resolution; product costs; the default currency |
| `Catalog` | products and variations; attributes; brands, categories, tags, seasons, collections; templates and measurements |
| `Media` | images and videos, the processing pipeline, the upload type check |
| `Inventory` | one stock quantity per variation |
| `Cart` | guest and account carts, expiry, the checkout claim |
| `Promotions` | discount codes, eligibility scopes, redemptions |
| `Order` | the web order envelope and its address snapshot |
| `OperationalSales` | the sale ledger: transactions, immutable sale lines, clients, instalment plans |
| `Payment` | payments, refunds, receipts, payment adapters |
| `Account` | customer accounts, password policy, reset and email-change tokens |
| `Address` | delivery addresses (street or pick-up point) |
| `Staff` | staff, roles and the permission vocabulary |
| `Shipping` | zones, classes, methods, rates, pick-up points, settlements, the carrier contracts |
| `Shipments` | waybills: shipments, parcels, events |
| `CourierBoxNow`, `CourierEcont`, `CourierSpeedy` | one courier adapter each, built on `Shipping` |
| `Extensibility` | hooks (actions and filters) |
| `Modules` | the module manifest, registry, gate and licence check |

**Application** (`app/`): `Services` (checkout, writers and other doors), `Filament` (the admin), `Storefront` (read layer and page cache), `Http` (storefront and `/api` controllers), `Mail`, `Media`, `Content`, `Privacy`, `Couriers` and `Shipments`, `Settings`, `Security`, `Hooks` and `Modules`, `Console`, `Jobs`. The map [architecture-map.md](packages/EasyCo/documents/architecture-map.md) describes each area.

**Modules** are optional composer packages of type `easyco-module` that plug in through the manifest and the API in [module-api.md](packages/EasyCo/documents/module-api.md). They are installed locally or through the Docker build as described in [deploy-docker.md](packages/EasyCo/documents/deploy-docker.md), "Installing a module".

Other folders: `docker/` (nginx, php, varnish, entrypoint and install scripts), `tests/`, `lang/` (Bulgarian and English), `scripts/`.

## Architecture rules

- Hard rules and working agreements: [CLAUDE.md](CLAUDE.md).
- Rules, owners and doors for every value and state change: [validation-architecture.md](packages/EasyCo/documents/validation-architecture.md).
- The layers, packages, doors and flows on one page: [architecture-map.md](packages/EasyCo/documents/architecture-map.md).
- What a module may call: [module-api.md](packages/EasyCo/documents/module-api.md).
- Each domain's design: the `*-domain-design.md` files in [packages/EasyCo/documents](packages/EasyCo/documents).

## How a request flows

An entry point (storefront page, `/api` call, admin form, console command, queue job) validates its input at the boundary and calls a door in `app/Services` (or another named writer), which holds the locks, writes through the package's repository, records the audit line, fires hooks and queues the cache purge. Reads may go straight to the read layer. Checkout runs as one database transaction followed by an after-commit phase (payment adapter, the `order.placed` hook, the confirmation mail). The flows are drawn step by step in [architecture-map.md](packages/EasyCo/documents/architecture-map.md), section 6.

## Caching

Storefront pages are cacheable behind Varnish with `xkey` keys; a write purges the keys it touched through `CachePurgeCollector`. Application caches (appearance, filters, sitemaps, courier tokens) have their own owners. See [storefront-cache-contract.md](packages/EasyCo/documents/storefront-cache-contract.md) and the page-cache appendix of [deploy-docker.md](packages/EasyCo/documents/deploy-docker.md).

## Tests

The suite runs against a real MySQL database. Copy [`.env.testing.example`](.env.testing.example) to `.env.testing`, give it its own throwaway database name and create that database once; `RefreshDatabase` drops and recreates its tables, so never point it at a database you use.

```bash
# a file or folder (shows PHPUnit warnings too)
PAO_DISABLE=1 php artisan test tests/Unit/Architecture --display-warnings

# the whole suite, in parallel (two processes, about half an hour)
PAO_DISABLE=1 php artisan test --parallel --processes=2 --display-warnings

# the whole suite, one process: clears the config cache first
composer test
```

- `PAO_DISABLE=1` keeps the full PHPUnit output; do not run two test runs at once, they share the test database.
- **CI** runs the whole suite on every push to `main` and every pull request, split into 8 shards, plus a Varnish VCL job and a weekly dependency audit: see [ci.md](packages/EasyCo/documents/ci.md).
- **Architecture tests** are in [tests/Unit/Architecture](tests/Unit/Architecture); they pin the doors and the package boundaries. The registry is `validation-architecture.md`, section 6.
- Each package also has its own tests under `packages/EasyCo/*/tests/`.

## Deployment

The server stack, Coolify setup, first install, backups and the page cache are in [deploy-docker.md](packages/EasyCo/documents/deploy-docker.md). What any server needs, host-agnostic: [production-requirements.md](packages/EasyCo/documents/production-requirements.md).

## Documentation map

[packages/EasyCo/documents/architecture-map.md](packages/EasyCo/documents/architecture-map.md) is the entry point: it links the binding documents and says which one answers which question.

## Licences

EasyCo is released under the MIT licence ([LICENSE](LICENSE)). Notes on third-party licences that need a word beyond "MIT / BSD / Apache" are in [THIRD-PARTY-NOTICES.md](THIRD-PARTY-NOTICES.md); the full lists are `composer.lock` and `package-lock.json`.
