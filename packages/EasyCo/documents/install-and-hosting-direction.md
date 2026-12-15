# Install and hosting direction (owner decision 2026-11-21; updates 2026-11-22; Cloudways probe 2026-11-22; capability levels 2026-11-23; cache component, bots, AI assistant 2026-11-23)

## The question

Today's dev.example.com setup (VPS hardening, Coolify, terminal, keys) is too hard for a non-developer.
The market expects WordPress-style installs: minutes, no hashes, no terminal. How does EasyCo get
there?

## Decision

1. **Now / next: a web installer.**
   - A browser wizard on first visit, instead of `easyco-install` in a terminal:
     - server check (PHP version and extensions, writable dirs, DB, cache, cron, queue, mail);
     - database credentials;
     - the installer **generates** APP_KEY and PRIVACY_HASH_KEY, shows them once with a
       download and a "keep this safe, never change it" warning;
     - migrations and system seeders;
     - first administrator; shop name, currency, locale;
     - a mail step with a «send a test mail» button and a plain reason when it fails.
   - **Redis and Varnish are RECOMMENDED, not required (owner 2026-11-23, replaces the earlier
     "stay requirements").** See «Capability levels» below: the core must run without them; the
     installer detects what the host has and switches each level on.
   - **Owner 2026-11-22:** the installer must install on **other server configurations too**,
     not only Cloudways, against a **clear, published list of requirements**.
     - Each requirement is checked by the installer. Red = cannot install, with a plain reason.
       Yellow = works with a stated limitation.
     - The same checks are shown later in the admin as «Състояние на системата».
2. **Hosting targets:**
   - Docker/Coolify, as today;
   - **traditional managed PHP hosting** of the Cloudways kind: nginx/Apache + PHP-FPM + MySQL +
     cron (Redis, Varnish and a supervisor for the queue worker when the host has them).

   The second target means EasyCo must not *require* Docker: zip/release with `vendor/` and
   built assets, cron `schedule:run`, a queue worker via the host's supervisor.
3. **Later, when the platform is stable: hosted EasyCo (SaaS)**, the income stream.
   - Start single-tenant: one stack per shop, created, updated and backed up automatically
     (e.g. through the Coolify API).
   - Multi-tenant only at hundreds of shops.
   - Non-code work: billing, support, a GDPR DPA with each merchant (we become the processor),
     uptime responsibility.

## Capability levels (owner agreed 2026-11-23)

**Why WordPress installs easily:** it asks almost nothing of the server. No cache unless added,
WP-Cron fires from page visits, mail goes through PHP `mail()`, no background process. EasyCo does
more (queue, cache, schedule, Varnish), so it is easy only if the core runs WITHOUT the extras and
each extra switches on only where the host has it. The installer detects the level; it never
fails because an optional extra is missing.

| Area | Lowest level (always works) | Better | Best |
|---|---|---|---|
| **Page cache** | app cache on file/database driver; no full-page cache (see «Cache component» for the file/static page-cache levels 1–2 that need nothing from the host) | Redis for cache, sessions, locks | full-page cache: our own Varnish (Docker, xkey), or the host's Varnish (purge by URL / full purge / host API) |
| **Schedule** | web-triggered scheduler (a request fires `schedule:run`, at most once a minute under a lock; yellow: weak at low traffic) | real cron `* * * * * php artisan schedule:run` (the installer shows the exact line to paste into the host panel) | — |
| **Queue** | `sync` (work in the request; yellow, slow and risky for mail) | `database` queue drained by the scheduler (`queue:work --stop-when-empty --max-time=50` every minute); works with cron alone | a worker under the host's supervisor |
| **Mail** | PHP `mail()` / local sendmail (yellow: often lands in spam) | SMTP | a transactional provider (recommended for a real shop) |

- **The system state page proves it, not only the installer:** `scheduler-heartbeat` and
  `queue-heartbeat` already exist. «Състояние на системата» shows «schedule: last ran 40 s ago»,
  «queue: alive», so nobody guesses whether cron really works.
- **Honest promise:** any server with PHP 8.3, MySQL and the listed extensions runs at the lowest
  level (slower, correct). Below the minimum (old PHP, a disabled function the core needs) is red
  with a plain reason. For a non-technical merchant on an unknown host the safest paths stay those
  where we control the environment: the Docker image and, later, hosted EasyCo.
- **Rule for coders from now on (in every prompt):** new code must not assume Redis, Varnish or a
  queue worker without a fallback. Locks use the cache `lock()` API, which works on file,
  database and Redis stores; keys that must survive Redis eviction (Cloudways uses
  `allkeys-lfu`) are not kept only in Redis. A «bare» profile (file cache, database queue, no
  Redis, no Varnish) gets a smoke test in CI once the installer work starts.
- **Second coder rule (2026-11-23, from the hosting check below):** no dependence on `proc_open`,
  `popen`, `exec`, `shell_exec` or `symlink` in anything the web request or the fallback
  scheduler/queue runs. The fallback scheduler and queue call commands **in the same PHP process**
  (`Artisan::call`), not as subprocesses. `storage:link` needs a fallback (copy, or serve the
  files through a route) for hosts without `symlink`. Self-update uses rename-swap.
- **Mail lesson:** a host can block outgoing mail (netcup blocks the SMTP port; dev uses
  Mailpit). The installer's test mail must name the reason.

## Hosting reality check (2026-11-23, quick check, no Bulgarian hosts yet)

- **Redis is not available on the cheapest tier.** Hostinger: its Web and Cloud plans lack the
  configuration/permissions Redis needs; Redis is VPS only (built in on their Agency plan).
  https://www.hostinger.com/support/9581774-is-redis-supported-at-hostinger/
- **Varnish is a higher-tier feature.** TransIP: only on Pro and Max web hosting, not on Core.
  https://transip.eu/knowledgebase/7279-enabling-varnish-for-wordpress-website
- **Shared hosting disables process/socket functions** (`proc_open`, `popen`, `pcntl_fork`,
  `fsockopen`...), so the Laravel scheduler (which runs commands as subprocesses) can fail there;
  a plain Laravel app with file cache and a cron scheduler otherwise runs fine.
  https://domainindia.com/support/kb/deploying-laravel-on-cpanel and
  https://packagist.org/packages/sinakl/laravel-inline-scheduler (an in-process scheduler exists).
- **Conclusion:** levels 0–2 of the cache component are the realistic default for the small
  craftsman shop; Redis and Varnish are a bonus. To do when the installer scenarios are written:
  probe 3–4 Bulgarian hosts (owner's market).

## Cache component and «Advanced caching» (owner agreed 2026-11-23)

**Idea.** One component with levels. The installer starts at the lowest level and with
«НАПРЕДНАЛО КЕШИРАНЕ» OFF (setting). When the merchant turns it on, an admin page «Кеширане»
appears:
- **a report of what the server offers** (Redis extension and a reachable server, OPcache,
  `mod_rewrite`/nginx, cron and queue by heartbeat, `symlink`/`proc_open`);
- **recommended settings** in two groups: «включи с един клик» (our own settings) and «поискай от
  хостинга» (Redis, Varnish: the button shows an exact instruction or snippet, the app cannot
  install them);
- apply buttons for the first group;
- a **«Копирай отчета»** button (no secrets) for support tickets or an AI assistant.
- The Help for the installer states the **minimum, medium and optimal** setups and the effect of each.
- The cache driver is read before the database is available, so the choice lives in a generated
  config file, not only in the settings table (design detail).

**Levels.**

| Level | What | Needs | Effect |
|---|---|---|---|
| 0 (default) | Laravel caches menus, filters, fragments on file/DB; pages are rendered on every visit | nothing | fine for low traffic |
| 1 File page cache | ready HTML returned by a very early middleware, no DB queries | writable storage | much cheaper page |
| 2 Static files | HTML stored in `public/`; Apache (rules in `.htaccess`, automatic) or nginx (a snippet the installer shows) serves it without PHP | a rewrite rule | like a static site |
| 3 + Redis | cache, rate-limit counters, locks, queue | Redis | busier shops |
| 4 + Varnish | our Docker scheme or the host's Varnish | | the full P8 scheme |

- Why it works: the storefront pages are sessionless, with no cookie or CSRF, the same for every
  visitor (P8-0 verified), so the HTML can be stored.
- **Purge:** a small shop does not need keys. Any change deletes the whole page cache (20 products
  rebuild in seconds). It is a third implementation of the same `CachePurger` contract from P8b
  (`FilePagePurger` next to `VarnishPurger`/`NullPurger`); the contract does not change.
- **Static files only for URLs without a query string.** `?page=2`, filters and search go through PHP.
- Target shop: a craftsman with 2–20 products, near-static, little traffic: no need for heavy
  optimisation.

## Bots without Traefik / Anubis / CrowdSec / Varnish (owner raised 2026-11-23)

- **Cached pages are cheap**, cheapest at level 2 (the web server serves them). For the small shop the page cache helps
  against bots more than Redis does.
- **The risk is the uncached routes:** filters, search, random URLs (404), cart/checkout API,
  login, Livewire. What remains there, anywhere: the app limiters we already have (counters on
  file by default; a DB counter writes on every refused request), a global cap, a cheap 404
  (fragment cache), early rejection of invalid filters, honeypot/lockout/safe mode (P8d).
- **Limit of PHP limits:** they run after Laravel boots. They protect the database from heavy
  work but not from sheer request volume.
- **Against volume:** nginx `limit_req` (a snippet in the installer); on Apache it depends on the
  host (`mod_evasive`/ModSecurity are rarely available on shared hosting); the host's own
  protection; a free CDN/WAF in front.
- **Cloudflare (owner 2026-11-23): only as an optional tip in the Help, never a dependency.** This
  is for customer installs; our own stack stays without it.
- **Anubis, CrowdSec, Traefik** stay features of our Docker/VPS stack. On a VPS with root,
  CrowdSec has a bouncer for nginx and Apache; that can be a Help level, not a requirement.
- **Filters and search as a catalog setting (owner 2026-11-23):** a setting in «Каталог» turns
  filtered listings and search on/off. For a small catalog (2–20 products) filters are pointless,
  so with them off the most expensive routes disappear. The default for a small catalog is
  decided in the design.
- Honest line for the Help: a shop on a cheap shared host will go down under a determined flood
  regardless of us. WordPress survives only thanks to the host or a CDN.

## Updates (owner agreed 2026-11-22)

**What the merchant sees.** An admin page «Обновления»:
- «Налична е версия X», with a short changelog;
- an «Обнови» button;
- optional: **automatic security-only updates** (like WordPress).

**What «Обнови» does, in order:**
1. **Maintenance mode** for a minute or two. No order may be taken half-way.
2. **Automatic database backup** before anything is touched.
3. **Download the release**: a ZIP with `vendor/` and built assets inside. No composer or npm on
   the host.
4. **Verify the release signature** with our public key, and stop if it does not match. This is
   mandatory: the code dir must be writable for self-update, so an unsigned update would be a
   way in.
5. **Atomic switch:** unpack into a new release directory, then switch to it
   (`releases/<version>` plus a `current` pointer, where the host allows; otherwise
   rename-swap). The old release stays on disk.
6. `migrate --force`, clear/rebuild caches, `queue:restart`.
7. **Health check:** storefront and admin respond.
8. Leave maintenance mode.

**On failure at any step:**
- switch back to the old release;
- if a migration already ran, restore the database from step 2;
- the merchant sees «Обновлението не успя, магазинът е върнат към версия X»;
- we get a report.

**What it demands from us:**
- **Versioning (semver).** Patch = fixes and security; minor = features; major = breaking.
  Release channels stable/beta are optional later.
- **Backward-compatible migrations (expand/contract).** Add the new column first and drop the old
  one a release later, so the previous code still runs on the new schema and a rollback is always
  possible.
- **Long steps** (backup, migrations) must survive PHP time limits on hosting. Run them in steps
  or in the background (queue/cron) with a progress view, not in one web request.
- **Update server:** where shops ask «is there a new version». GitHub Releases is enough at
  first. It also feeds the changelog and the signature.
- **Module/package compatibility:** each release declares which package versions it works with.
  Relevant once third-party modules exist.

**Per install type:**
- **Docker/Coolify:** a new image or commit, then Redeploy (as now).
- **Hosting with the installer:** the «Обнови» flow above.
- **SaaS:** we update all shops centrally; the merchant does nothing.

## AI installation assistant (owner 2026-11-23; to be done LAST, after the installer)

**What exists.** A briefing file in the repo (`ai-installation-assistant.md`, same folder as
`production-requirements.md`): meant to be pasted whole into any chat AI. It is good in tone and
in its firm boundary («a chat assistant cannot run commands; never pretend to»), language mirror
and an honest «what exists» list. It describes a developer's own machine and the early API-only
stage.

**What is outdated / missing (review 2026-11-23):**
- «What exists today» still says no orders, shipping or UI, promo codes not redeemable. Today
  there are admin, storefront, checkout, orders, prices, promotions, profile and GDPR. Move the
  state into a short **«Състояние на версията»** section with a version number, generated at
  release, so it cannot go stale again.
- The production section says Redis and a full-page cache are needed. Replace with the capability
  levels. Check that `production-requirements.md` and `performance-and-channel-strategy.md` still
  match reality.
- Steps with composer, npm and artisan are for a developer. Hosting installs go through the web
  installer from the release ZIP.
- `storage:link` needs the no-`symlink` fallback; the scheduler needs the no-`proc_open` path.
- Missing: interview and scenario choice (shared cPanel, managed like Cloudways, VPS with Docker,
  local), requirements and honest limits of each, a list of what to ask the host for (PHP 8.3,
  extensions, cron every minute, `disable_functions`, MySQL version), cache and protection
  levels, mail and DNS, the «Копирай отчета» input.
- **Secrets rule:** the AI never asks for passwords, tokens or keys; `.env` is pasted only with
  masked values; `PRIVACY_HASH_KEY` never changes after go-live.
- The briefing suggests a temporary `phpinfo` file: it must say «delete it right after».
- **Two modes:** a chat assistant (as now) and an agent with a shell (Claude Code and similar).
  The agent may run commands itself, but asks before anything destructive and never touches
  secrets.

**Hosts' own AI agents (owner 2026-11-23).** Hosts now offer AI that can manage the hosting;
Cloudways has several different things (checked 2026-11-23):
- **AI Copilot**: server/app insights and one-click «SmartFix», paid in credits;
- **MCP server**: lets the merchant's own AI assistant run Cloudways actions in natural language;
- **Managed AI Agents**: hosting FOR AI agents (OpenClaw, Hermes), not an assistant that manages
  your sites.
Owner's stance: he wants to stay in control, or use only a trusted agent that **advises**. Decision
for the briefing: a host's agent is the merchant's own choice and never a dependency of EasyCo; the
briefing recommends advice-first (the AI explains, the person acts), narrow tokens, read-only
first, approval for each change, and never giving a host token or password into a chat.
Sources: https://support.cloudways.com/en/articles/14654372-how-to-use-cloudways-mcp-server-for-ai-based-server-management ,
https://www.cloudways.com/en/cloudways-ai-copilot.php

**Acceptance test:** give the finished briefing to a fresh AI and see whether it leads a real
install on a test shared host, as a person would be led.

## Cloudways: what the probe showed (2026-11-22, empty Laravel app on the owner's server)

- **PHP** is per app on Cloudways (owner), not per server. The test app was on 8.2.36, FPM; it
  must go to 8.3+. `memory_limit` -1. The real `max_execution_time` is unknown (the probe set
  its own); read it in the panel.
- **Extensions:** all needed ones are present: bcmath, intl, gd and imagick (both with WebP and
  AVIF), redis, memcached, sodium, zip, opcache, exif, fileinfo, pdo_mysql. **pcntl missing**
  in FPM; the CLI is not checked yet.
- **Disabled in FPM:** `proc_open`, `exec`, `shell_exec`, `popen`, `symlink`, `putenv`,
  `system`, `passthru`, `tmpfile`, socket server functions.
  - The web side cannot run external programs (ffmpeg, image optimizers). Check what the media
    code uses.
  - Self-update cannot use symlinks: use rename-swap.
  - Laravel copes with the missing `putenv` (the env repository skips the adapter).
- **Uploads:** `upload_max_filesize` 30M, `post_max_size` 32M. Video needs 100M, which is raised
  per app in the panel (PHP-FPM settings).
- **Paths:**
  - `/home/<id>.cloudwaysapps.com/<app>/public_html`, with the web root at `public_html/public`
    for a Laravel app;
  - storage and `bootstrap/cache` are writable;
  - the host header looks like `phplaravel-<id>-<n>.cloudwaysapps.com`.
- **Chain:** TLS nginx → **Varnish** (request carries `X-Varnish`; listens on 127.0.0.1:8080;
  the admin port 6082 is open locally; 6081 is closed) → nginx 1.31 → PHP-FPM. The response had
  `x-cache: MISS`.
  - **The host's VCL is unknown.** xkey is probably not available.
- **Redis 8.10:**
  - **shared by all apps on the server**, maxmemory 198 MB, policy **`allkeys-lfu`** (it may
    evict any key, including locks and rate-limit counters);
  - no AOF; db0 is already in use.
  - EasyCo on such a host: its own Redis DB index + prefix, and locks / limiters must tolerate
    eviction.
- **Memcached 1.6.18** present. Not needed by EasyCo (Redis covers the cache).
- **Still to check (owner, later):**
  - MySQL vs MariaDB and its version (Cloudways → Server → Settings & Packages);
  - **CLI PHP** (pcntl, proc_open, disable_functions) by running the probe over SSH;
  - the Supervisor Jobs tab: it exists for Laravel apps per the Cloudways docs.

## Open points for the installer design (to discuss before a coder prompt)

- **Varnish on managed hosts:** Cloudways-type Varnish runs the host's own VCL, with only
  exclusion rules editable. P8 relies on **our** VCL (purge, bot-challenge mode, cookie rules).
  To decide:
  - what degrades gracefully when our VCL is absent (now part of «Capability levels»: no
    full-page cache is a valid lowest level, and levels 1–2 of the cache component work without
    it);
  - whether the installer detects which Varnish it has.
  - Planned cache modes: own Varnish (xkey, Docker) / host Varnish (purge by URL, full purge, or
    the host API) / file or static page cache / no page cache (app cache only).
- **Cache component design:** where the generated cache config lives and how the apply buttons
  write it safely; the static-file rewrite rules for Apache (`.htaccess`) and the nginx snippet;
  the default of the filters/search setting for a small catalog; counters for the app limiters on
  file vs database.
- **Web-triggered scheduler and database queue:** the design of the fallbacks (lock, one run a
  minute, the max-time of a drain, how the heartbeat files are written in that mode), running
  in-process (`Artisan::call`) where `proc_open` is disabled.
- **Where the generated keys live** when there is no Coolify UI: the `.env` written by the
  installer. File permissions, and the installer must lock itself after success.
- **Installer security:** reachable only while not installed. A one-time setup token, shown in
  the server log or a file, so a stranger cannot hijack a fresh install (the Coolify "first
  visitor owns it" lesson).
- **Updates:** see the section above. Open: the signing-key handling (where the private key
  lives, rotation), and the shape of the backup on hosting without Docker volumes.
- **Probe 3–4 Bulgarian hosts** (Redis, Varnish, `disable_functions`, cron, PHP version) before
  the scenarios of the AI briefing are written.
