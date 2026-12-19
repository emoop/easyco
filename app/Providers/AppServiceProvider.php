<?php

namespace App\Providers;

use App\Http\ApiRateLimits;
use App\Mail\SendOrderConfirmation;
use App\NeedsAttention\NeedsAttentionSource;
use App\NeedsAttention\OwedRefundSource;
use App\NeedsAttention\PaymentStepUnfinishedSource;
use App\NeedsAttention\ReceiptMismatchSource;
use App\Services\AuthenticatedStaffResolver;
use App\Services\OrderAdminReader;
use App\Services\PriceDisplayFormatter;
use App\Services\ProductPriceRangeProvider;
use EasyCo\Extensibility\Hook;
use EasyCo\Order\Order;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // VAL-2e: what the core accepts of what a filter listener returns (set once, on the one registry every caller shares)
        $this->app->resolving(\EasyCo\Extensibility\HookRegistry::class, static function (\EasyCo\Extensibility\HookRegistry $hooks): void {
            \App\Hooks\HookReturnGuards::register($hooks);
        });

        // P8b: the page-cache purger (`null` by default: nothing is queued; `varnish` from P8c).
        $this->app->singleton(\App\Storefront\Cache\CachePurger::class, static fn (): \App\Storefront\Cache\CachePurger => config('cache_purge.purger') === 'varnish'
            ? new \App\Storefront\Cache\VarnishPurger((string) config('cache_purge.url'), (int) config('cache_purge.timeout', 3))
            : new \App\Storefront\Cache\NullPurger);

        // VAL-4a: a cart read from storage never holds more on a line than the cap (the package knows no number: the app gives it the one it has).
        $this->app->when(\EasyCo\Cart\Persistence\Eloquent\EloquentCartRepository::class)->needs('$maxLineQuantity')->give(\App\Services\Quantities::CART_LINE_MAX);

        // VAL-3: the Order package keys a phone through this reader; the app's one reads numbers with the delivery country.
        $this->app->bind(\EasyCo\Order\Contracts\PhoneKeyReader::class, \App\Services\PhoneKeys::class);

        // P8d: the edge's bot-challenge switch (a null switch until the Varnish one of P8c)
        $this->app->bind(\App\Security\BotChallenge\BotChallengeSwitch::class, \App\Security\BotChallenge\NullBotChallengeSwitch::class);

        // SRCH-1: the storefront search depends on the interface; this is the one line to change to plug in another engine (search.md).
        $this->app->bind(\App\Storefront\Search\ProductSearch::class, \App\Storefront\Search\DatabaseProductSearch::class);

        // Shipping stage 5g-2a: where a pickup point's kind comes from. A client CLAIM today; the courier stage rebinds this to a
        // record-derived source (shipping-domain-design.md 9.3.7).
        $this->app->bind(\App\Services\PickupKindSource::class, \App\Services\ClientClaimedPickupKindSource::class);

        // P6a: a stock change that can change what is AVAILABLE queues a refresh of the product's stored sort price (an app-layer decorator: the Inventory package is untouched)
        $this->app->extend(\EasyCo\Inventory\Contracts\StockLevelRepository::class, static fn (\EasyCo\Inventory\Contracts\StockLevelRepository $inner, $app) => new \App\Services\PriceSort\StockRefreshingRepository($inner, $app->make(\App\Services\PriceSort\SortPriceRefreshDispatcher::class)));

        // This project's first scoped() binding — deliberately NOT
        // singleton(): ProductPriceRangeProvider itself holds no mutable
        // state of its own, but per-REQUEST memoization is exactly what
        // a future admin product-listing grid needs when it calls
        // forProduct()/forProducts() repeatedly while rendering many
        // rows (Prompt B's own scope) — scoped() gives one instance per
        // request/job without any caching logic inside the class itself
        // (its collaborators, PriceRangeResolver/CatalogScopeResolver,
        // are plain bind()s with no cross-call state, so scoping THIS
        // class costs nothing beyond what Laravel already does for a
        // singleton, while never leaking a resolved value across
        // requests in a persistent worker or Octane-style long-lived
        // process — a real singleton() would risk exactly that, serving
        // a stale price to a later, unrelated request).
        $this->app->scoped(ProductPriceRangeProvider::class);

        // Same real "N rows -> N queries" shape as ProductPriceRangeProvider
        // above, confirmed while building the Orders admin read-path. The memo
        // that finding produced now lives in the SiteSettingsRepository binding
        // instead (scoped(), in SiteSettingsServiceProvider), because it belongs
        // to the SETTINGS, not to this one formatter — PriceDisplayFormatter is
        // stateless now. Its scoped() binding is kept only so the two have one
        // consistent lifetime: removing it would change nothing observable for a
        // stateless service, and this comment would then have nothing to attach
        // the "where did the memo go" answer to.
        $this->app->scoped(PriceDisplayFormatter::class);

        // OrderAdminReader::forOrder()'s own per-instance cache
        // ($orderViewCache) only pays off across separate
        // app(OrderAdminReader::class) calls if they all reach the SAME
        // instance — the Orders View page's infolist has several
        // TextEntry/RepeatableEntry closures that each independently
        // resolve the reader for the same order id (see that method's
        // own docblock).
        $this->app->scoped(OrderAdminReader::class);

        // The fix for the "reload Staff via the repository on every
        // permission check" cost flagged three times over (Staff's own
        // class docblock, EnsureStaffHasPermission's docblock,
        // AuthorizesViaStaffPermission's docblock) — see
        // AuthenticatedStaffResolver's own docblock for the full
        // reasoning, including why scoped() (not singleton()) is the
        // only safe lifetime here too.
        $this->app->scoped(AuthenticatedStaffResolver::class);

        // The "Needs attention" page's sources (shipping-domain-design.md §7.2.20 §6). TAGGED, not
        // listed in the page: the tag's own array order IS the order of the page's sections, and
        // R4b adds its two cash-on-delivery sources here, by this same one line, without touching
        // App\Filament\Pages\NeedsAttention. The page reads them with app()->tagged(TAG).
        // The content pages the storefront reads (pages-design.md section 4): ONE query per request (the footer, the checkout's page lookup
        // and the settings selects all share it), so scoped(): a fresh list for every request and every queue job.
        $this->app->scoped(\App\Storefront\Pages\PageReader::class);

        // D3: the debounced rebuild of the compiled menus keeps its asked-for flag for the whole process.
        $this->app->singleton(\App\Storefront\Menu\MenuRecompiler::class);
        $this->app->singleton(\App\Storefront\Home\HomeTilesRecompiler::class);

        // The order's context (origin, invoice request) is read ONCE per order per request and remembered, and the full client address
        // (order-context-design.md 7.1) is held only for a permitted reader: one instance per request, never shared across requests.
        $this->app->scoped(\App\Services\OrderContextReader::class);

        // Cash-on-delivery protection (cod-protection-design.md, stage C2-B): the active blocks of the order on the page and its matches, read ONCE
        // per request and shared by the block buttons, the hints and the red line of the matches card.
        $this->app->scoped(\App\Services\OrderBlockLookup::class);
        $this->app->scoped(\App\Services\OrderMatchReader::class);

        $this->app->tag([
            OwedRefundSource::class,
            ReceiptMismatchSource::class,
            PaymentStepUnfinishedSource::class,
            // COUR-1a: not about an order: one row per enabled courier whose points list stopped refreshing
            \App\NeedsAttention\CourierSyncStaleSource::class,
        ], NeedsAttentionSource::TAG);

        // COUR-1a (courier-integration-design.md §10.2): the ONE outbound client of the couriers' adapters
        $this->app->bind(\EasyCo\Shipping\Contracts\CourierHttp::class, \App\Couriers\AllowlistedCourierHttp::class);
        // MOD-1: the on/off switch of an installed module lives in the site settings; MOD-2: its licence key too (encrypted)
        $this->app->bind(\EasyCo\Modules\ModuleSettings::class, \App\Modules\SiteModuleSettings::class);
        // SEC-5d: the permission names a module manifest may use for its pages are the Staff domain's own
        $this->app->bind(\EasyCo\Modules\PermissionVocabulary::class, \App\Modules\StaffPermissionVocabulary::class);
        $this->app->bind(\EasyCo\Modules\LicenceStore::class, \App\Modules\SiteLicenceStore::class);

        // VAL-2e: one module per point. The container keys a courier's seat owns, so that a module refused a seat cannot leave its binding over the keeper's (ModulePoints::settle)
        $this->app->resolving(\EasyCo\Modules\ModulePoints::class, static function (\EasyCo\Modules\ModulePoints $points): void {
            $points->ownsContainerKeys(\EasyCo\Modules\ModulePoints::ASSEMBLER, static fn (string $courier): array => [\EasyCo\Shipping\Carrier\CarrierRegistration::assemblerKey($courier)]);
            $points->ownsContainerKeys(\EasyCo\Modules\ModulePoints::PANEL, static fn (string $courier): array => [\EasyCo\Shipping\Carrier\CarrierRegistration::panelKey($courier), \EasyCo\Shipping\Carrier\CarrierRegistration::panelDefaultsKey($courier)]);
        });
        // COUR-3a.3: the encrypted token cache and the small cache of non-secret courier reads (the gateway itself is wired in 3a.4)
        $this->app->bind(\EasyCo\Shipping\Contracts\TokenStore::class, \App\Couriers\EncryptedTokenStore::class);
        $this->app->bind(\EasyCo\Shipping\Contracts\CourierCache::class, \App\Couriers\LaravelCourierCache::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // MOD-1: the installed paid modules (packages of type easyco-module) boot once everything else has booted, so a module's provider can bind into the
        // couriers' registry like any package, whatever the discovery order. No module installed: nothing happens (no query, no file).
        $this->app->booted(static function (\Illuminate\Contracts\Foundation\Application $app): void {
            $app->make(\EasyCo\Modules\ModuleRegistry::class)->boot($app);
        });

        // An https APP_URL means https for every generated URL (the admin's stylesheets, Livewire's script), whatever the proxy headers say (App\Http\UrlScheme).
        \App\Http\UrlScheme::forceFromAppUrl(app('url'), config('app.url'));
        // SEC-5e: and its host: every absolute URL (canonical, og, sitemap, mail and signed links) is APP_URL's, whatever host the request carried.
        \App\Http\UrlScheme::pinRootFromAppUrl(app('url'), config('app.url'));

        // The named API rate limiters, in their one central place.
        ApiRateLimits::register();

        // DEP-1: `php artisan about` says whether the privacy hash key is set (it never takes the site down: only privacy requests need it)
        \Illuminate\Foundation\Console\AboutCommand::add('Privacy', static fn (): array => [
            'Hash key' => filled(config('privacy.hash_key')) ? '<fg=green;options=bold>SET</>' : (app()->environment(['local', 'testing']) ? 'not set (development key)' : '<fg=red;options=bold>MISSING: privacy requests are refused</>'),
        ]);

        // P8d: the `livewire` and `csp-report` limiters, and the Livewire update throttle
        \App\Security\SecurityLimiters::register();

        // P8b: the purge map of the page cache (what a change purges: storefront-cache-contract.md)
        \App\Storefront\Cache\CachePurgeListeners::register();

        // CT-3: the shop's filters are cached; an attribute or a value that is saved or deleted forgets them.
        \App\Storefront\Filters\FilterCatalog::listen();

        // P6a: the fast path of the stored sort price (`catalog_products.price_from_minor`): the persistence models' own saved / deleted events queue a refresh of the affected products
        \App\Services\PriceSort\SortPriceTriggers::register();

        // HB-4.1: a media asset that became ready recompiles the HTML blocks that use it as their background picture
        \Illuminate\Support\Facades\Event::listen(\EasyCo\Media\Events\MediaAssetReady::class, \App\Content\HtmlBlocks\RecompileBlockPicturesOnReady::class);

        // The footer of every storefront page is the `footer` menu (D3): compiled, and read with the appearance (no query of its own).
        \Illuminate\Support\Facades\View::composer('storefront.layout', static function ($view): void {
            // The merchant's appearance (storefront-customization-design.md 3.4): ONE read, cached; the token stylesheet, the font to preload and the banner.
            $view->with('appearance', app(\App\Storefront\Appearance\StorefrontAppearance::class)->forLayout());
        });

        // mail-design.md section 6.1: the order confirmation. The listener only DISPATCHES (after the order
        // transaction committed); domain packages never call Hook:: themselves, so the registration lives here.
        // D3: the compiled menus are rebuilt (debounced) when a page, a category, a product's visibility or a menu picture changes.
        \App\Storefront\Menu\MenuRecompileListeners::register();

        // HP-3: the published home layout's tiles (names, links, pictures) are recompiled when what they show changes
        \App\Storefront\Home\HomeTilesListeners::register();

        // CC-1: the cookie banner's policy link follows its page (rename, unpublish, delete)
        \App\Storefront\Cookies\CookiePolicyListeners::register();

        // P7-2: the card badge «Безплатна доставка» reads ONE cached threshold; it is recomputed when a shipping method or zone is saved (every write fires its hook after the commit; the store country has its own call in
        // the locale settings). A reorder of the methods cannot change the lowest threshold; a reorder of the ZONES can change which zone matches first.
        foreach (['shipping.method.created', 'shipping.method.updated', 'shipping.method.activated', 'shipping.method.deactivated', 'shipping.method.deleted', 'shipping.zone.created', 'shipping.zone.updated', 'shipping.zone.deleted', 'shipping.zone.reordered'] as $event) {
            Hook::action($event, static function (): void {
                app(\App\Services\FreeShippingThreshold::class)->refresh();
                // P8b: the card badge «Безплатна доставка» changes on every page that shows it (a write path: never inside refresh(), which a page view can reach)
                app(\App\Storefront\Cache\CachePurgeCollector::class)->add('all');
            });
        }

        Hook::action('order.placed', static fn (Order $order) => app(SendOrderConfirmation::class)->handle($order));

        // COUR-3a.6: a refused (cancelled) order that was `confirmed` with a live voucher cancels the voucher after the commit
        \App\Shipments\VoucherAutoCancel::register();

        // SEC-5d: the core's gate around every page a module registers (default: MODULES_MANAGE; the page's own canAccess() can only narrow it)
        \App\Modules\ModulePageGate::register();
    }
}
