<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Settings\AppearanceSettings;
use App\Storefront\Appearance\AppearanceCompiler;
use App\Storefront\Appearance\BannerDrafts;
use App\Storefront\Appearance\StorefrontAppearance;
use App\Storefront\CheckoutHeader\CheckoutHeaderCatalog;
use App\Storefront\CheckoutHeader\CheckoutHeaderCompiler;
use App\Storefront\CheckoutHeader\CheckoutHeaderDrafts;
use App\Storefront\ProductSummary\ProductSummaryCatalog;
use App\Storefront\ProductSummary\ProductSummaryCompiler;
use App\Storefront\ProductSummary\ProductSummaryDrafts;
use App\Storefront\ReadModels\CatalogSubjectKind;
use App\Storefront\PageDesign\PageDesign;
use App\Storefront\PageDesign\PageDesignStore;
use App\Storefront\Reader\CatalogReader;
use App\Storefront\Reader\CategoryIndex;
use App\Storefront\ReadModels\ListingQuery;
use App\Storefront\Support\NotFoundResponse;
use App\Storefront\Support\PaginationLinks;
use App\Storefront\Support\PriceFormatter;
use App\Storefront\Support\SeoMeta;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/**
 * GET /design-preview?zone=checkout_header|topbar|product_summary (route `storefront.design.preview`): the preview of a zone of the «Дизайн» screen that has no preview route of its own (DS-2b; the top banner since DS-5; the product page's right column since SC-1). Reached only through a
 * temporary SIGNED url (30 minutes); a missing or bad signature, or a zone that is not known here, is the storefront's own 404. `noindex` and `Cache-Control: private, no-store`: a draft is
 * never public and never cached. The zone `checkout_header` shows the CART page with the admin's DRAFT simplified header (an empty cart is fine: the header is what matters); its colours and
 * logo heights go into a small preview stylesheet (CSS variables, like the published ones) linked after the token stylesheet, deleted an hour later. The header and footer previews keep their
 * own routes.
 */
final class DesignPreviewController extends Controller
{
    public const MINUTES = 30;

    public function show(Request $request, CatalogReader $reader, PriceFormatter $prices, StorefrontAppearance $appearance): Response
    {
        $zone = $request->query('zone');

        if (! URL::hasValidSignature($request) || ! in_array($zone, [CheckoutHeaderCatalog::ZONE, 'topbar', ProductSummaryCatalog::ZONE, PageDesign::PAGE, PageDesign::CATALOG, \App\Storefront\Home\HomeCatalog::ZONE, \App\Filament\Design\Zones\SidebarZone::KEY, \App\Filament\Design\Zones\BadgesZone::KEY, \App\Filament\Design\Zones\ContentZone::KEY, \App\Filament\Design\Zones\NotFoundZone::KEY, \App\Filament\Design\Zones\BelowZone::KEY, \App\Filament\Design\Zones\SectionsZone::KEY], true)) {
            return NotFoundResponse::make();
        }

        if ($zone === 'topbar') {
            return $this->topbar($reader, $appearance);
        }

        if ($zone === PageDesign::PAGE || $zone === PageDesign::CATALOG) {
            return $this->plainSection($request, $zone, $reader, $appearance);
        }

        if ($zone === \App\Filament\Design\Zones\SidebarZone::KEY) {
            return $this->sidebar($request, $reader, $appearance);
        }

        if ($zone === \App\Filament\Design\Zones\BadgesZone::KEY) {
            return $this->badges($request, $reader, $appearance);
        }

        if ($zone === \App\Filament\Design\Zones\ContentZone::KEY) {
            return $this->content($request, $reader, $appearance);
        }

        if ($zone === \App\Filament\Design\Zones\NotFoundZone::KEY) {
            return $this->notFound($appearance);
        }

        if ($zone === \App\Filament\Design\Zones\BelowZone::KEY) {
            return $this->below($reader, $appearance);
        }

        if ($zone === \App\Filament\Design\Zones\SectionsZone::KEY) {
            return $this->sections($reader, $appearance);
        }

        if ($zone === ProductSummaryCatalog::ZONE) {
            return $this->productSummary($reader, $appearance);
        }

        if ($zone === \App\Storefront\Home\HomeCatalog::ZONE) {
            return $this->home($reader, $appearance);
        }

        $draft = CheckoutHeaderDrafts::draft();
        // LG-1: the draft's logo picture is looked up for the preview (it may query; the public page never does)
        $show = ($draft !== null ? CheckoutHeaderCompiler::withLogo($draft) : null) ?? CheckoutHeaderCompiler::published(app(\App\Settings\Contracts\SiteSettingsRepository::class)->get(\App\Settings\AppearanceSettings::DESIGN_COMPILED_KEY));
        $show = $show !== null && $show['enabled'] === true ? $show : null;

        $appearance->previewCheckoutHeader($show, $show === null ? null : $this->stylesheet($show));

        return app(CartPageController::class)->show($reader, $prices)
            ->header('X-Robots-Tag', 'noindex')
            ->header('Cache-Control', 'private, no-store');
    }

    /**
     * DS-5: the HOME page with the working copy of the top banner (its text, link, dates and colours), or the published banner when there is no draft. The draft is read raw and printed through the
     * published banner's own parser, its two colours go into a small preview stylesheet (CSS variables) linked after the token stylesheet. `noindex`, `no-store`.
     */
    private function topbar(CatalogReader $reader, StorefrontAppearance $appearance): Response
    {
        $draft = BannerDrafts::raw();

        if ($draft !== null) {
            $appearance->previewBanner(StorefrontAppearance::bannerFromValues($draft), $this->bannerStylesheet($draft));
        }

        $seo = app(SeoMeta::class);
        $view = app(HomeController::class)->index($reader, $seo);
        $view->with('seo', ['title' => $seo->forHome(route('storefront.home', [], false))['title'], 'description' => '', 'canonical' => null, 'noindex' => true]);

        return response($view)
            ->header('X-Robots-Tag', 'noindex')
            ->header('Cache-Control', 'private, no-store');
    }

    /**
     * HP-1: the HOME page with the working copy of the home layout (the draft, else the published layout, else the default one: no sections = the old home), injected for THIS request only
     * (StorefrontAppearance::previewHome). The storefront itself reads the published layout only. `noindex`, `no-store`.
     */
    private function home(CatalogReader $reader, StorefrontAppearance $appearance): Response
    {
        $layout = \App\Storefront\Home\HomeDrafts::draft() ?? \App\Storefront\Home\HomeDrafts::published();
        $appearance->previewHome(\App\Storefront\Home\HomeCompiler::compiled($layout));
        // DES-CONT: the working copy's custom colours are not in the published token stylesheet
        $appearance->previewStylesheet($this->containerStylesheet($layout['sections']));

        $seo = app(SeoMeta::class);
        $view = app(HomeController::class)->index($reader, $seo, $appearance);
        $view->with('seo', ['title' => $seo->forHome(route('storefront.home', [], false))['title'], 'description' => '', 'canonical' => null, 'noindex' => true]);

        return response($view)
            ->header('X-Robots-Tag', 'noindex')
            ->header('Cache-Control', 'private, no-store');
    }

    /**
     * SC-1: the product page of the FIRST visible product with the working copy of the right column (the draft, else the published layout, else the default one) injected for THIS request only
     * (StorefrontAppearance::previewProductSummary). The storefront itself reads the published layout only. An empty shop has no product to show: the storefront's own 404 (the panel says so under the
     * preview). `noindex`, `no-store`.
     */
    /**
     * NF-1: the storefront's 404 page with the working copy of «Страница 404» (the draft, else the published set) for THIS request only (StorefrontAppearance::previewNotFound; its fragment is not cached). A public
     * request never gets here (no valid signature: the storefront's 404). Status 404 like the page itself, `noindex`, `no-store`.
     */
    private function notFound(StorefrontAppearance $appearance): Response
    {
        $appearance->previewNotFound(\App\Storefront\NotFound\NotFoundCompiler::compiled(\App\Storefront\NotFound\NotFoundStore::startingValues()));

        return NotFoundResponse::make()
            ->header('X-Robots-Tag', 'noindex')
            ->header('Cache-Control', 'private, no-store');
    }

    /**
     * P4: the first product the shop shows, with the working copy of the slots below its main area (the draft, else the published set) for THIS request only (StorefrontAppearance::previewBelow). A public request
     * never gets here (no valid signature: the storefront's 404). `noindex`, `no-store`.
     */
    private function below(CatalogReader $reader, StorefrontAppearance $appearance): Response
    {
        $slug = $reader->listing(ListingQuery::fromRequestArray([]))->items[0]->slug ?? null;

        if ($slug === null) {
            return NotFoundResponse::make();
        }

        $set = \App\Storefront\Below\BelowStore::startingValues();
        $appearance->previewBelow(\App\Storefront\Below\BelowCompiler::compiled($set));
        $appearance->previewStylesheet($this->containerStylesheet($set['slots']));

        $page = app(ProductController::class)->show($slug, $reader, app(SeoMeta::class), app(\App\Settings\Contracts\SiteSettingsRepository::class), $appearance);

        return ($page instanceof \Illuminate\Contracts\View\View ? response($page) : $page)
            ->header('X-Robots-Tag', 'noindex')
            ->header('Cache-Control', 'private, no-store');
    }

    /**
     * P4b: the first product the shop shows, with the working copy of the section definitions (the draft, else the published set) for THIS request only (StorefrontAppearance::previewSections). A public request
     * never gets here (no valid signature: the storefront's 404). `noindex`, `no-store`.
     */
    private function sections(CatalogReader $reader, StorefrontAppearance $appearance): Response
    {
        $slug = $reader->listing(ListingQuery::fromRequestArray([]))->items[0]->slug ?? null;

        if ($slug === null) {
            return NotFoundResponse::make();
        }

        $appearance->previewSections(\App\Storefront\Sections\SectionCompiler::compiled(\App\Storefront\Sections\SectionStore::startingValues())['sections']);

        $page = app(ProductController::class)->show($slug, $reader, app(SeoMeta::class), app(\App\Settings\Contracts\SiteSettingsRepository::class), $appearance);

        return ($page instanceof \Illuminate\Contracts\View\View ? response($page) : $page)
            ->header('X-Robots-Tag', 'noindex')
            ->header('Cache-Control', 'private, no-store');
    }

    private function productSummary(CatalogReader $reader, StorefrontAppearance $appearance): Response
    {
        $slug = $reader->listing(ListingQuery::fromRequestArray([]))->items[0]->slug ?? null;

        if ($slug === null) {
            return NotFoundResponse::make();
        }

        $appearance->previewProductSummary(ProductSummaryCompiler::compiled(ProductSummaryDrafts::draft() ?? ProductSummaryDrafts::published()));

        $page = app(ProductController::class)->show($slug, $reader, app(SeoMeta::class), app(\App\Settings\Contracts\SiteSettingsRepository::class), $appearance);

        return ($page instanceof \Illuminate\Contracts\View\View ? response($page) : $page)
            ->header('X-Robots-Tag', 'noindex')
            ->header('Cache-Control', 'private, no-store');
    }

    /**
     * CD-1a.1: the working copy (else the published values) of a plain section: «Страница и карти» on the HOME page, «Каталог» on the first shown category (the home page when the shop has none). The
     * draft's variables go into a small preview stylesheet linked after the token stylesheet (an explicit default for a variable the published values set and the draft does not), and for «Каталог» the
     * draft's per-page size is the page's default, for THIS request only. A public request never gets here: without a valid signature it is the storefront's 404. `noindex`, `no-store`.
     */
    private function plainSection(Request $request, string $section, CatalogReader $reader, StorefrontAppearance $appearance): Response
    {
        $published = PageDesignStore::values($section);
        $values = PageDesignStore::draft($section) ?? $published;
        // P1: the kinds of the built-in filters are the «Сайдбар» zone's: this preview shows the published ones
        $section === PageDesign::CATALOG && $values = array_replace($values, array_intersect_key($published, array_flip(CatalogSubjectKind::CATALOG_FIELDS)));
        $css = $this->write(app(AppearanceCompiler::class)->css([], [], [], [], [], [], PageDesign::previewVars($section, $values, $published)));

        $section === PageDesign::CATALOG ? $appearance->previewCatalog($values, $css) : $appearance->previewStylesheet($css);

        $seo = app(SeoMeta::class);
        $first = $section === PageDesign::CATALOG ? (app(CategoryIndex::class)->tree()[0] ?? null) : null;
        $view = $first !== null
            ? app(CategoryController::class)->show($request, $first->path, $reader, new \App\Storefront\Listing\ListingPageRenderer($reader, $seo, app(PaginationLinks::class), $appearance, app(\App\Storefront\Filters\FilterCatalog::class)))
            : app(HomeController::class)->index($reader, $seo);

        if (! $view instanceof \Illuminate\Contracts\View\View) {
            return NotFoundResponse::make();
        }

        $view->with('seo', ['title' => $seo->forHome(route('storefront.home', [], false))['title'], 'description' => '', 'canonical' => null, 'noindex' => true]);

        return response($view)
            ->header('X-Robots-Tag', 'noindex')
            ->header('Cache-Control', 'private, no-store');
    }

    /**
     * P1: the first shown category with the working copy of «Сайдбар» (the draft, else the published list and kinds) for THIS request only (StorefrontAppearance::previewSidebar); the layout, the side and the
     * widths are the published «Каталог» ones. The home page when the shop has no category. A public request never gets here (no valid signature: the storefront's 404). `noindex`, `no-store`.
     */
    private function sidebar(Request $request, CatalogReader $reader, StorefrontAppearance $appearance): Response
    {
        $appearance->previewSidebar(\App\Storefront\Sidebar\SidebarStore::draft() ?? \App\Storefront\Sidebar\SidebarStore::values());

        return $this->firstCategory($request, $reader, $appearance);
    }

    /**
     * P7-1: the same page with the working copy of «Значки» (the draft, else the published set) for THIS request only (StorefrontAppearance::previewBadges): the cards of the first shown category print the badges the
     * merchant has just applied. A public request never gets here (no valid signature: the storefront's 404). `noindex`, `no-store`.
     */
    private function badges(Request $request, CatalogReader $reader, StorefrontAppearance $appearance): Response
    {
        $appearance->previewBadges(\App\Storefront\Badges\BadgeStore::draft() ?? \App\Storefront\Badges\BadgeStore::values());

        return $this->firstCategory($request, $reader, $appearance);
    }

    /** The first shown category (the home page when the shop has none), for the previews of the zones that change the listing's look. */
    private function firstCategory(Request $request, CatalogReader $reader, StorefrontAppearance $appearance): Response
    {
        $seo = app(SeoMeta::class);
        $first = app(CategoryIndex::class)->tree()[0] ?? null;
        $view = $first !== null
            ? app(CategoryController::class)->show($request, $first->path, $reader, new \App\Storefront\Listing\ListingPageRenderer($reader, $seo, app(PaginationLinks::class), $appearance, app(\App\Storefront\Filters\FilterCatalog::class)))
            : app(HomeController::class)->index($reader, $seo);

        if (! $view instanceof \Illuminate\Contracts\View\View) {
            return NotFoundResponse::make();
        }

        $view->with('seo', ['title' => $seo->forHome(route('storefront.home', [], false))['title'], 'description' => '', 'canonical' => null, 'noindex' => true]);

        return response($view)
            ->header('X-Robots-Tag', 'noindex')
            ->header('Cache-Control', 'private, no-store');
    }

    /**
     * P3: the first shown category with the working copy of the listing-page templates (the draft, else the published set) for THIS request only (StorefrontAppearance::previewContent). The home page when the shop
     * has no category. A public request never gets here (no valid signature: the storefront's 404). `noindex`, `no-store`.
     */
    private function content(Request $request, CatalogReader $reader, StorefrontAppearance $appearance): Response
    {
        $appearance->previewContent(\App\Storefront\Content\ContentCompiler::compiled(\App\Storefront\Content\ContentStore::draft() ?? \App\Storefront\Content\ContentStore::values()));

        $seo = app(SeoMeta::class);
        $first = app(CategoryIndex::class)->tree()[0] ?? null;
        $view = $first !== null
            ? app(CategoryController::class)->show($request, $first->path, $reader, new \App\Storefront\Listing\ListingPageRenderer($reader, $seo, app(PaginationLinks::class), $appearance, app(\App\Storefront\Filters\FilterCatalog::class)))
            : app(HomeController::class)->index($reader, $seo);

        if (! $view instanceof \Illuminate\Contracts\View\View) {
            return NotFoundResponse::make();
        }

        $view->with('seo', ['title' => $seo->forHome(route('storefront.home', [], false))['title'], 'description' => '', 'canonical' => null, 'noindex' => true]);

        return response($view)
            ->header('X-Robots-Tag', 'noindex')
            ->header('Cache-Control', 'private, no-store');
    }

    /** The draft banner's colours as a preview stylesheet, or null (no colour set, or one that is not `#rrggbb`: the shop's own colours then). @param array<string, mixed> $draft */
    private function bannerStylesheet(array $draft): ?string
    {
        $overrides = [];

        foreach ([AppearanceSettings::BANNER_COLOR_TEXT => 'text_color', AppearanceSettings::BANNER_COLOR_BG => 'bg_color'] as $key => $field) {
            $color = $draft[$field] ?? null;

            is_string($color) && AppearanceSettings::isHex($color) && $overrides[$key] = strtolower($color);
        }

        return $overrides === [] ? null : $this->write(app(AppearanceCompiler::class)->css($overrides));
    }

    /** A temporary signed url for the admin's preview frame. */
    public static function previewUrl(string $zone): string
    {
        return URL::temporarySignedRoute('storefront.design.preview', now()->addMinutes(self::MINUTES), ['zone' => $zone]);
    }

    /** The preview stylesheet (the draft's variables) or null when none is set. @param array<string, mixed> $values validated */
    private function stylesheet(array $values): ?string
    {
        return $this->write(app(AppearanceCompiler::class)->css([], [], [], [], [], CheckoutHeaderCompiler::vars($values)));
    }

    /** The custom colours of these sections' / slots' containers, or null when they set none. @param list<array<string, mixed>> $list */
    private function containerStylesheet(array $list): ?string
    {
        $overrides = \App\Storefront\Header\AppearanceRecompiler::overrides(app(\App\Settings\Contracts\SiteSettingsRepository::class));
        $rules = app(AppearanceCompiler::class)->containerRules(\App\Storefront\Home\ContainerBlock::settingsIn($list), $overrides);

        return $rules === [] ? null : $this->write(app(AppearanceCompiler::class)->css([], containerRules: $rules));
    }

    /** Stores a preview stylesheet (named by its content) and returns its url, or null for no css. */
    private function write(?string $css): ?string
    {
        $disk = Storage::disk('public');

        foreach ($disk->files(AppearanceCompiler::DIRECTORY) as $file) {
            if (str_contains($file, '/design-preview-') && $disk->lastModified($file) < time() - 3600) {
                $disk->delete($file);
            }
        }

        if ($css === null) {
            return null;
        }

        $path = AppearanceCompiler::DIRECTORY.'/design-preview-'.substr(sha1($css), 0, 12).'.css';
        Storage::disk('public')->put($path, $css);

        return '/storage/'.$path;
    }
}
