<?php

namespace App\Storefront\Appearance;

use App\Rules\PlainText;
use App\Settings\AppearanceSettings;
use App\Settings\Contracts\SiteSettingsRepository;
use App\Settings\StoreTimezone;
use App\Storefront\Footer\FooterValidator;
use App\Storefront\Footer\FooterView;
use App\Storefront\Header\HeaderLayout;
use App\Storefront\Header\HeaderValidator;
use App\Storefront\Header\HeaderView;
use App\Storefront\Menu\CompiledMenus;
use App\Storefront\Menu\MenuRecompiler;
use App\Storefront\PageDesign\PageDesign;
use App\Support\StoreDateTime;
use DateTimeImmutable;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Facades\Cache;

/**
 * THE ONE READER of everything the storefront shows from the appearance settings (storefront-customization-design.md 3.4): the compiled token
 * stylesheet's hash and fonts, the theme key and the top banner. ONE `getMany` of AppearanceSettings::READ_KEYS (D2 adds `header.compiled` to the same
 * list), memoised for the request, and the result is kept in the APPLICATION CACHE under the stable key `storefront.appearance` (no expiry): the admin
 * save REPLACES that entry after a successful save (`refresh()`), and a cache miss falls back to the one `getMany` and fills the entry. A warm page pays
 * no query for appearance; a cold one pays exactly one, the same for every page.
 *
 * The banner's DATES are compared per request (a comparison, no query) in the store time zone. Every stored value is validated again when the payload
 * is built, so a hand-edited database row cannot print an unsafe link or a text with control characters: such a banner is simply not shown.
 */
#[Scoped]
final class StorefrontAppearance
{
    public const CACHE_KEY = 'storefront.appearance';

    /** @var array{theme: ?string, compiled: ?array{hash: string, fonts: list<string>, body: ?string}, banner: array<string, mixed>, header: ?array<string, mixed>}|null */
    private ?array $data = null;

    /** The layout the header preview shows (the admin's DRAFT), set for ONE request by the preview controller; null on every public request. */
    private ?array $headerOverride = null;

    private ?string $previewCss = null;

    /** LOGO-1: the `site` part read WITHOUT building the payload (see peekedSite()). @var array<string, mixed>|null */
    private ?array $peeked = null;

    /** CD-1a.1: the validated «Каталог» values of the admin's signed preview (the working copy), set for ONE request by the preview controller; null on every public request. @var array<string, mixed>|null */
    private ?array $catalogOverride = null;

    /** P7-1: the working copy of «Значки» (the ENABLED rows by kind) for ONE signed preview request; null on every public request. @var array<string, array<string, mixed>>|null */
    private ?array $badgesOverride = null;

    /** @var array<string, array<string, mixed>>|null the published enabled rows, memoised for the request */
    private ?array $badgeRows = null;

    /** P1: the working copy of «Сайдбар» for ONE signed preview request: {filters, kinds}. */
    private ?array $sidebarOverride = null;

    /** DS-5: the banner of the admin's signed preview of the top banner's draft (never set on a public request). @var array<string, mixed>|null */
    private ?array $bannerOverride = null;

    /** The simplified checkout header the Design screen's preview shows (the admin's DRAFT, or null = the full header), set for ONE request by the preview controller; false on every public request. */
    private array|false|null $checkoutHeaderOverride = false;

    /** The validated PUBLISHED simplified checkout header (null = off), memoised for the request; false = not read yet. */
    private array|false|null $checkoutHeader = false;

    /** The compiled footer the footer preview shows (the admin's DRAFT: {layout, menus, blocks}), set for ONE request by the preview controller; null on every public request. */
    private ?array $footerOverride = null;

    /** SC-1: the compiled right column of the product page ({layout, blocks}) the admin's signed preview shows (the DRAFT), set for ONE request by the preview controller; null on every public request. */
    private ?array $summaryOverride = null;

    /** HP-1: the home layout of a signed preview ({layout, blocks}, validated) and the prepared sections of this request. */
    private ?array $homeOverride = null;

    private bool $homePrepared = false;

    private ?array $homeSections = null;

    /** The prepared right column (what the product view loops over); null = not computed yet. @var list<array{type: string, html: string}>|null */
    private ?array $summaryPrepared = null;

    /** The prepared footer (what the views print) for this request; false = not computed yet. */
    private array|false|null $footerPrepared = false;

    /** The validated published layout (or the seeded default), memoised for the request. */
    private ?array $headerLayout = null;

    /** The validated compiled menus (menu key => items), memoised for the request. @var array<string, list<array<string, mixed>>>|null */
    private ?array $menus = null;

    public function __construct(
        private readonly SiteSettingsRepository $settings,
        private readonly StoreTimezone $timezone,
    ) {
    }

    /**
     * @return array{theme: ?string, compiled: ?array{hash: string, fonts: list<string>, body: ?string}, banner: array<string, mixed>}
     */
    public function data(): array
    {
        if ($this->data !== null) {
            return $this->data;
        }

        // A menu rebuild asked for earlier in this process (a page or category changed) runs before the first read, so nothing is read stale.
        $recompiler = app(MenuRecompiler::class);

        if ($recompiler->hasPending()) {
            $recompiler->flush();
        }

        if ($this->data !== null) {
            return $this->data;
        }

        $cached = Cache::get(self::CACHE_KEY);

        if (is_array($cached) && array_key_exists('theme', $cached) && array_key_exists('compiled', $cached) && array_key_exists('header', $cached) && array_key_exists('menus', $cached) && array_key_exists('locations', $cached) && array_key_exists('footer', $cached) && array_key_exists('design', $cached) && array_key_exists('page', $cached) && array_key_exists('catalog', $cached) && array_key_exists('sidebar', $cached) && array_key_exists('badges', $cached) && array_key_exists('cookies', $cached) && array_key_exists('site', $cached) && array_key_exists('mode', $cached) && is_array($cached['banner'] ?? null)) {
            return $this->data = $cached;
        }

        return $this->data = $this->rebuild();
    }

    /** Reads the settings (ONE query) and REPLACES the cache entry: what the admin save calls after a successful save. */
    public function refresh(): void
    {
        // P8b: an appearance-affecting publish / save: every page changes
        app(\App\Storefront\Cache\CachePurgeCollector::class)->add('all');
        $this->checkoutHeader = false;
        $this->headerLayout = null;
        $this->menus = null;
        $this->footerPrepared = false;
        $this->summaryPrepared = null;
        $this->homePrepared = false;
        $this->contentDoc = null;
        $this->belowDoc = null;
        $this->notFoundDoc = null;
        $this->sectionsDoc = null;
        $this->badgeRows = null;
        $this->data = $this->rebuild();
    }

    /** @return array{theme: ?string, compiled: ?array{hash: string, fonts: list<string>, body: ?string}, banner: array<string, mixed>} */
    private function rebuild(): array
    {
        $payload = self::build($this->settings->getMany(AppearanceSettings::READ_KEYS));
        Cache::forever(self::CACHE_KEY, $payload);

        return $payload;
    }

    /**
     * The payload for the raw stored values (pure: no query, no clock).
     *
     * @param  array<string, ?string>  $raw
     * @return array{theme: ?string, compiled: ?array{hash: string, fonts: list<string>, body: ?string}, banner: array<string, mixed>}
     */
    public static function build(array $raw): array
    {
        $theme = trim((string) ($raw[AppearanceSettings::THEME_KEY] ?? ''));

        return [
            'theme' => $theme === '' ? null : mb_substr($theme, 0, 40),
            'compiled' => self::parseCompiled($raw[AppearanceSettings::COMPILED_KEY] ?? null),
            'banner' => self::parseBanner($raw),
            'header' => self::parseHeader($raw[AppearanceSettings::HEADER_COMPILED_KEY] ?? null),
            'menus' => self::parseMenus($raw[AppearanceSettings::MENUS_COMPILED_KEY] ?? null),
            'locations' => self::parseLocations($raw[AppearanceSettings::MENUS_COMPILED_KEY] ?? null),
            'footer' => self::parseFooter($raw[AppearanceSettings::FOOTER_COMPILED_KEY] ?? null),
            // DS-2b: the Design screen's compiled document (the simplified checkout header today); validated again when it is read
            'design' => is_string($raw[AppearanceSettings::DESIGN_COMPILED_KEY] ?? null) ? $raw[AppearanceSettings::DESIGN_COMPILED_KEY] : null,
            // CD-1a: the published «Каталог» JSON (validated again when read: catalogPerPage)
            'catalog' => is_string($raw[AppearanceSettings::CATALOG_DESIGN_KEY] ?? null) ? $raw[AppearanceSettings::CATALOG_DESIGN_KEY] : null,
            // P1: the published «Сайдбар» JSON (the filters' order and switches; cleaned again when read: sidebarFilters)
            'sidebar' => is_string($raw[AppearanceSettings::SIDEBAR_FILTERS_KEY] ?? null) ? $raw[AppearanceSettings::SIDEBAR_FILTERS_KEY] : null,
            // P7-1: the published, COMPILED «Значки» set (only the enabled rows; null while no badge is on); validated again when read: badgeSet
            'badges' => is_string($raw[AppearanceSettings::BADGES_KEY] ?? null) ? $raw[AppearanceSettings::BADGES_KEY] : null,
            // GAP-1: the published «Страници и карти» JSON (validated again when read: catalogGapX); the card grid's horizontal gap reaches the image `sizes` from here, with no query of its own
            'page' => is_string($raw[AppearanceSettings::PAGE_DESIGN_KEY] ?? null) ? $raw[AppearanceSettings::PAGE_DESIGN_KEY] : null,
            // CC-1: the cookie banner (null while it is off): the settings, the texts of every shop language and the policy link; the colour rides on the token stylesheet
            'cookies' => \App\Settings\CookieSettings::payload($raw),
            // LOGO-1: the shop's name and the generated icon / logos (validated here and again by the readers); null = today's static files and APP_NAME
            'site' => \App\Settings\SiteLogo::payload($raw),
            // DM-1: the STORED mode, validated (`light` | `dark`; anything else is light)
            'mode' => \App\Settings\AppearanceSettings::storedMode($raw[\App\Settings\AppearanceSettings::MODE] ?? null),
        ];
    }

    /** The stored compiled menus as an array (NOT yet trusted: menus() validates them on every read), or null. */
    private static function parseMenus(?string $json): ?array
    {
        if ($json === null || $json === '') {
            return null;
        }

        $data = json_decode($json, true);

        return is_array($data) && is_array($data['menus'] ?? null) ? $data['menus'] : null;
    }

    /** The stored compiled footer ({layout, menus, blocks}; NOT yet trusted: footer() validates it on every read), or null. */
    private static function parseFooter(?string $json): ?array
    {
        if ($json === null || $json === '') {
            return null;
        }

        $data = json_decode($json, true);

        return is_array($data) && is_array($data['layout'] ?? null) ? ['layout' => $data['layout'], 'menus' => is_array($data['menus'] ?? null) ? $data['menus'] : [], 'blocks' => is_array($data['blocks'] ?? null) ? $data['blocks'] : []] : null;
    }

    /** The stored `locations` object of the compiled menus (NOT yet trusted: locations() validates it), or null. */
    private static function parseLocations(?string $json): ?array
    {
        if ($json === null || $json === '') {
            return null;
        }

        $data = json_decode($json, true);

        return is_array($data) && is_array($data['locations'] ?? null) ? $data['locations'] : null;
    }

    /** The stored published layout as an array (NOT yet trusted: header() validates it on every read), or null. */
    private static function parseHeader(?string $json): ?array
    {
        if ($json === null || $json === '') {
            return null;
        }

        $data = json_decode($json, true);

        return is_array($data) && is_array($data['layout'] ?? null) ? $data['layout'] : null;
    }

    /** @return array{hash: string, fonts: list<string>, body: ?string}|null */
    private static function parseCompiled(?string $json): ?array
    {
        if ($json === null || $json === '') {
            return null;
        }

        $data = json_decode($json, true);

        if (! is_array($data) || ! is_string($data['hash'] ?? null) || preg_match('/^[0-9a-f]{12}$/', $data['hash']) !== 1) {
            return null;
        }

        $fonts = array_values(array_filter((array) ($data['fonts'] ?? []), static fn ($font): bool => is_string($font) && array_key_exists($font, AppearanceSettings::FONTS) && $font !== 'system'));
        $body = $data['body'] ?? null;

        $body = is_string($body) && in_array($body, $fonts, true) ? $body : null;
        $compiled = ['hash' => $data['hash'], 'fonts' => $fonts, 'body' => $body];
        // FN-1: the file of a static body family (a file name of the closed form; else the old name pattern is used)
        $preload = $data['preload'] ?? null;
        $body !== null && is_string($preload) && preg_match('/^[a-z0-9-]{1,80}\.woff2$/', $preload) === 1 && $compiled['preload'] = $preload;

        return $compiled;
    }

    /**
     * The banner as stored, validated: `enabled` is false for anything that would not be safe to print.
     *
     * @param  array<string, ?string>  $raw
     * @return array<string, mixed>
     */
    private static function parseBanner(array $raw): array
    {
        $text = trim((string) ($raw[AppearanceSettings::BANNER_TEXT] ?? ''));
        $url = trim((string) ($raw[AppearanceSettings::BANNER_URL] ?? ''));
        $label = trim((string) ($raw[AppearanceSettings::BANNER_LINK_LABEL] ?? ''));
        $enabled = ($raw[AppearanceSettings::BANNER_ENABLED] ?? null) === '1'
            && $text !== '' && mb_strlen($text) <= AppearanceSettings::BANNER_TEXT_MAX && self::isPlain($text);

        if ($url !== '' && ! AppearanceSettings::isSafeBannerUrl($url)) {
            $url = '';
        }

        if ($label !== '' && (mb_strlen($label) > AppearanceSettings::BANNER_LABEL_MAX || ! self::isPlain($label))) {
            $label = '';
        }

        return [
            'enabled' => $enabled,
            'text' => $enabled ? $text : '',
            'url' => $enabled && $url !== '' ? $url : null,
            'label' => $enabled && $url !== '' && $label !== '' ? $label : null,
            'starts_at' => self::date($raw[AppearanceSettings::BANNER_STARTS_AT] ?? null),
            'ends_at' => self::date($raw[AppearanceSettings::BANNER_ENDS_AT] ?? null),
        ];
    }

    private static function isPlain(string $text): bool
    {
        $failed = false;
        (new PlainText)->validate('text', $text, static function () use (&$failed): void {
            $failed = true;
        });

        return ! $failed;
    }

    /** A stored `Y-m-d H:i` (store time zone) or null. */
    private static function date(?string $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $value) === 1 ? $value : null;
    }

    /**
     * The layout to print: the PUBLISHED one, re-validated against the catalog on every read (a hand-edited row or cache entry that does not validate
     * shows the seeded default instead), or the seeded default when nothing is published. During a header preview, the draft the controller set.
     *
     * @return array<string, mixed>
     */
    public function header(): array
    {
        if ($this->headerOverride !== null) {
            return $this->headerOverride;
        }

        if ($this->headerLayout !== null) {
            return $this->headerLayout;
        }

        $stored = $this->data()['header'];

        if ($stored !== null) {
            $validation = HeaderValidator::validate($stored);

            if ($validation->passes()) {
                return $this->headerLayout = $validation->layout;
            }
        }

        return $this->headerLayout = HeaderLayout::default();
    }

    /**
     * The compiled menus, validated again on every read (an invalid menu is empty and logged once).
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public function menus(): array
    {
        // CC-1: a `consent` item is resolved here (the banner's text, the policy page's URL; dropped while the banner is off)
        return $this->menus ??= \App\Storefront\Cookies\CookieMenuLink::apply(CompiledMenus::read($this->data()['menus']), $this->cookies());
    }

    /** One compiled menu by key ([] when there is none). @return list<array<string, mixed>> */
    public function menu(string $key): array
    {
        return $this->menus()[$key] ?? [];
    }

    /**
     * The menu key of each location (header, drawer, footer); a location with no menu is null and renders NOTHING.
     *
     * @return array<string, ?string>
     */
    public function locations(): array
    {
        return CompiledMenus::locations($this->data()['locations'] ?? null, $this->menus());
    }

    /** The menu of a location ([] when it has none). @return list<array<string, mixed>> */
    public function menuAt(string $location): array
    {
        $key = $this->locations()[$location] ?? null;

        return $key === null ? [] : $this->menu($key);
    }

    /**
     * The footer to print: the PUBLISHED layout with its menus and HTML blocks, validated again on every read (a layout that does not validate = null), prepared for the views
     * (FooterView; the year is put in later, by the view, at render time), or null when nothing is published: the shop then prints its OLD footer. During a footer preview, the draft.
     *
     * @return array{upper: ?array<string, mixed>, lower: ?array<string, mixed>}|null
     */
    public function footer(): ?array
    {
        if ($this->footerPrepared !== false) {
            return $this->footerPrepared;
        }

        $stored = $this->footerOverride ?? $this->data()['footer'];

        if ($stored === null) {
            return $this->footerPrepared = null;
        }

        $validation = FooterValidator::validate($stored['layout']);

        if (! $validation->passes()) {
            return $this->footerPrepared = null;
        }

        $blocks = [];

        foreach ($stored['blocks'] as $id => $html) {
            if (is_string($html) && strlen($html) <= 65_536) {
                $blocks[(string) $id] = $html;
            }
        }

        return $this->footerPrepared = FooterView::prepare($validation->layout, \App\Storefront\Cookies\CookieMenuLink::apply(CompiledMenus::read($stored['menus']), $this->cookies()), $blocks);
    }

    /**
     * SC-1: the components of the product page's right column, in order: the PUBLISHED layout (read from the one cached payload, no query, validated again on every read), or the default layout when
     * none is published or it does not validate. During a signed preview, the draft.
     *
     * @return list<array{type: string, html: string}>
     */
    public function productSummary(): array
    {
        if ($this->summaryPrepared !== null) {
            return $this->summaryPrepared;
        }

        $stored = $this->summaryOverride ?? \App\Storefront\ProductSummary\ProductSummaryCompiler::published($this->data()['design'] ?? null);

        return $this->summaryPrepared = \App\Storefront\ProductSummary\ProductSummaryView::prepare($stored);
    }

    /**
     * HP-1: the sections of the home page when a layout is PUBLISHED (read from the one cached payload, no query, validated again on every read), else null: the page prints the home it always printed.
     * During a signed preview, the working copy.
     *
     * @return array{gap: string, items: list<array<string, mixed>>}|null
     */
    /** @var array<string, mixed>|false|null P3: the compiled listing templates of this request (false = none published) */
    private array|false|null $contentDoc = null;

    /** @var array<string, mixed>|null */
    private ?array $contentOverride = null;

    public function homeSections(): ?array
    {
        if ($this->homePrepared) {
            return $this->homeSections;
        }

        $stored = $this->homeOverride ?? \App\Storefront\Home\HomeCompiler::published($this->data()['design'] ?? null);
        $this->homePrepared = true;

        return $this->homeSections = \App\Storefront\Home\HomeView::prepare($stored);
    }

    /**
     * P3: the template a LISTING page prints (the «Съдържание» zone) and the compiled HTML of its blocks, from the one cached payload (no query, the template validated again on every read): the page's own template
     * when it has one, else the kind's default, else null (no template). P3.1: the shop-wide `style` (the cloud's shape, the title's look) is always there. During a signed preview, the working copy.
     *
     * @return array{template: array{cloud: bool, title: bool, top: int|null, bottom: array<string, mixed>|null, bottom_heading: string}|null, blocks: array<string, string>, style: array{cloud_shape: string, title_style: string}}
     */
    public function listingContent(\App\Storefront\ReadModels\ListingScope $scope, int $id): array
    {
        $this->contentDoc ??= $this->contentOverride ?? \App\Storefront\Content\ContentCompiler::published($this->data()['design'] ?? null) ?? false;

        if ($this->contentDoc === false) {
            // nothing is published: no template, the default look of the title and the cloud
            return ['template' => null, 'blocks' => [], 'style' => \App\Storefront\Content\ContentSet::defaultStyle()];
        }

        $template = \App\Storefront\Content\ContentCompiler::template($this->contentDoc, \App\Storefront\Content\ContentTemplate::kindOf($scope), $id);

        return ['template' => $template, 'blocks' => $this->contentDoc['blocks'], 'style' => \App\Storefront\Content\ContentSet::style($this->contentDoc['style'] ?? null)];
    }

    /** @var array<string, mixed>|false|null P4: the compiled slots below the product page's main area of this request (false = none published) */
    private array|false|null $belowDoc = null;

    /** @var array<string, mixed>|null */
    private ?array $belowOverride = null;

    /**
     * P4: the slots a PRODUCT page prints below its main area («Под галерията»), from the one cached payload (no query, the slots validated again on every read), or null = none (the page it always was). During a
     * signed preview, the working copy.
     *
     * @return array{blocks: array<string, string>, conditions: array<string, mixed>, slots: list<array<string, mixed>>}|null
     */
    public function productBelow(): ?array
    {
        $this->belowDoc ??= $this->belowOverride ?? \App\Storefront\Below\BelowCompiler::published($this->data()['design'] ?? null) ?? false;

        return $this->belowDoc === false ? null : $this->belowDoc;
    }

    /** @var array<string, mixed>|null NF-1: the content of the 404 page of this request */
    private ?array $notFoundDoc = null;

    /** @var array<string, mixed>|null */
    private ?array $notFoundOverride = null;

    /**
     * NF-1: the content of the storefront 404 page («Страница 404»), from the one cached payload (no query, the set validated again on every read); the defaults when nothing is published. During a signed preview,
     * the working copy.
     *
     * @return array{title: string, text: string, search: bool, bottom: string, tiles: string, products: array<string, mixed>, block: int|null, button: bool}
     */
    public function notFound(): array
    {
        return $this->notFoundDoc ??= $this->notFoundOverride ?? \App\Storefront\NotFound\NotFoundCompiler::published($this->data()['design'] ?? null);
    }

    /** Is this request the admin's signed preview of the 404 page (its fragment is never cached)? */
    public function notFoundIsPreview(): bool
    {
        return $this->notFoundOverride !== null;
    }

    /** For ONE request (NF-1, the admin's signed preview): show this set instead of the published one. Never called on a public request. @param array<string, mixed> $set */
    public function previewNotFound(array $set): void
    {
        $this->notFoundOverride = $set;
        $this->notFoundDoc = null;
    }

    /** @var list<array<string, string>>|false|null P4b: the product sections' definitions of this request (false = none published) */
    private array|false|null $sectionsDoc = null;

    /** @var list<array<string, string>>|null */
    private ?array $sectionsOverride = null;

    /**
     * P4b: the sections of the product page (the definitions of «Секции на продукта»: key, title, source and the general text), from the one cached payload (no query, validated and cleaned again on every read), or
     * null = none (the page it always was). During a signed preview, the working copy.
     *
     * @return list<array{key: string, title: string, source: string, html: string}>|null
     */
    public function productSections(): ?array
    {
        $this->sectionsDoc ??= $this->sectionsOverride ?? \App\Storefront\Sections\SectionCompiler::published($this->data()['design'] ?? null) ?? false;

        return $this->sectionsDoc === false ? null : $this->sectionsDoc;
    }

    /** For ONE request (P4b, the admin's signed preview): show these compiled sections instead of the published ones. Never called on a public request. @param list<array<string, string>> $compiled */
    public function previewSections(array $compiled): void
    {
        $this->sectionsOverride = $compiled;
        $this->sectionsDoc = null;
    }

    /** For ONE request (P4, the admin's signed preview): show this compiled set of slots instead of the published one. Never called on a public request. @param array<string, mixed> $compiled */
    public function previewBelow(array $compiled): void
    {
        $this->belowOverride = $compiled;
        $this->belowDoc = null;
    }

    /** For ONE request (P3, the admin's signed preview): show this compiled set of listing templates ({blocks, kinds}) instead of the published one. Never called on a public request. @param array<string, mixed> $compiled */
    public function previewContent(array $compiled): void
    {
        $this->contentOverride = $compiled;
        $this->contentDoc = null;
    }

    /** For ONE request (HP-1, the admin's signed preview): show this compiled home layout ({layout, blocks}, validated) instead of the published one. Never called on a public request. @param array<string, mixed> $compiled */
    public function previewHome(array $compiled): void
    {
        $this->homeOverride = $compiled;
        $this->homePrepared = false;
    }

    /** For ONE request (SC-1, the admin's signed preview): show this compiled right column ({layout, blocks}, validated) instead of the published one. Never called on a public request. @param array<string, mixed> $compiled */
    public function previewProductSummary(array $compiled): void
    {
        $this->summaryOverride = $compiled;
        $this->summaryPrepared = null;
    }

    /** For ONE request: show this compiled footer ({layout, menus, blocks}) instead of the published one, and link the stylesheet with its colours. Never called on a public request. */
    public function previewFooter(array $compiled, ?string $cssUrl): void
    {
        $this->footerOverride = $compiled;
        $this->footerPrepared = false;
        $this->previewCss = $cssUrl;
    }

    /**
     * The simplified header of the cart and the checkout (DS-2b): the published one, read from the one cached payload (no query) and validated again, or null when it is off, never
     * published or invalid (the shop then keeps its full header).
     *
     * @return array<string, mixed>|null
     */
    public function checkoutHeader(): ?array
    {
        if ($this->checkoutHeaderOverride !== false) {
            return $this->checkoutHeaderOverride;
        }

        if ($this->checkoutHeader === false) {
            $values = \App\Storefront\CheckoutHeader\CheckoutHeaderCompiler::published($this->data()['design'] ?? null);
            $this->checkoutHeader = $values !== null && $values['enabled'] === true ? $values : null;
        }

        return $this->checkoutHeader;
    }

    /** For ONE request: show this (validated) simplified header on the cart page instead of the full one (null = the full one), and link the stylesheet with its variables. Never called on a public request. */
    public function previewCheckoutHeader(?array $values, ?string $cssUrl): void
    {
        $this->checkoutHeaderOverride = $values;
        $this->previewCss = $cssUrl;
    }

    /** For ONE request (CD-1a.1, the admin's signed preview): link this small stylesheet (the working copy's variables) after the token stylesheet; for a section whose values are only CSS variables. Never called on a public request. */
    public function previewStylesheet(?string $cssUrl): void
    {
        $this->previewCss = $cssUrl;
    }

    /** For ONE request (CD-1a.1): the working copy of «Каталог» (its per-page size is read by catalogPerPage) and the stylesheet with its variables. Never called on a public request. @param array<string, mixed> $values validated */
    public function previewCatalog(array $values, ?string $cssUrl): void
    {
        $this->catalogOverride = $values;
        $this->previewCss = $cssUrl;
    }

    /** For ONE request (DS-5, the admin's signed preview): show this banner (StorefrontAppearance::bannerFromValues) instead of the published one, and link the stylesheet with its colours. Never called on a public request. @param array<string, mixed> $banner */
    public function previewBanner(array $banner, ?string $cssUrl): void
    {
        $this->bannerOverride = $banner;
        $this->previewCss = $cssUrl;
    }

    /**
     * The banner of the Design screen's values (`enabled`, `text`, `url`, `link_label`, `starts_at`, `ends_at`), parsed by the SAME rules as the published one: anything that would not be safe to print
     * turns the banner off. For the admin's draft preview only.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public static function bannerFromValues(array $values): array
    {
        return self::parseBanner([
            AppearanceSettings::BANNER_ENABLED => ! empty($values['enabled']) ? '1' : null,
            AppearanceSettings::BANNER_TEXT => is_string($values['text'] ?? null) ? $values['text'] : '',
            AppearanceSettings::BANNER_URL => is_string($values['url'] ?? null) ? $values['url'] : '',
            AppearanceSettings::BANNER_LINK_LABEL => is_string($values['link_label'] ?? null) ? $values['link_label'] : '',
            AppearanceSettings::BANNER_STARTS_AT => is_string($values['starts_at'] ?? null) ? $values['starts_at'] : null,
            AppearanceSettings::BANNER_ENDS_AT => is_string($values['ends_at'] ?? null) ? $values['ends_at'] : null,
        ]);
    }

    /** For ONE request: show this (already validated) layout instead of the published one, and link the stylesheet with its sizes. Never called on a public request. */
    public function previewHeader(array $layout, ?string $cssUrl): void
    {
        $this->headerOverride = $layout;
        $this->previewCss = $cssUrl;
    }

    /**
     * CD-1a: the PUBLISHED number of cards per page of the product listing (the default when the URL has no `per_page`), read from the one cached payload (no query) and validated again against the
     * closed list; 24 (today's) when the shop never set it or the stored value is not valid. A draft is never read.
     */
    public function catalogPerPage(): int
    {
        if ($this->catalogOverride !== null) {
            return (int) $this->catalogOverride['per_page'];
        }

        $values = PageDesign::catalogValues(is_string($this->data()['catalog'] ?? null) ? $this->data()['catalog'] : null);

        return (int) $values['per_page'];
    }

    /**
     * CD-1b: the PUBLISHED layout of the category page (`full` | `sidebar`) and the side of the panel (`left` | `right`), from the same cached payload as the page size (no query), validated again against
     * the closed lists; today's `full` / `left` for a shop that never set them. The admin's signed preview carries the working copy for ONE request. A draft is never read otherwise.
     *
     * @return array{layout: string, side: string, sideWidth: string}
     */
    public function catalogLayout(): array
    {
        $values = $this->catalogOverride ?? PageDesign::catalogValues(is_string($this->data()['catalog'] ?? null) ? $this->data()['catalog'] : null);

        return ['layout' => (string) $values['layout'], 'side' => (string) $values['side'], 'sideWidth' => (string) $values['sideWidth']];
    }

    /**
     * SIZES-1: the PUBLISHED column counts of the category grid (desktop 3–5, phone 1–2) from the same cached payload as the layout (no query); today's 4 / 2 for a shop that never set them. The signed preview
     * carries the working copy for ONE request.
     *
     * @return array{desktop: int, phone: int}
     */
    public function catalogColumns(): array
    {
        $values = $this->catalogOverride ?? PageDesign::catalogValues(is_string($this->data()['catalog'] ?? null) ? $this->data()['catalog'] : null);

        return ['desktop' => (int) $values['cols'], 'phone' => (int) $values['cols_phone']];
    }

    /**
     * DRIBNI-4: how many lines the name of a product card may take (1 | 2), from the same cached payload (no query), validated again against the closed list; 1 for a shop that never set it or a bad value
     * (that value alone). The signed preview carries the working copy for ONE request.
     */
    public function catalogCardNameLines(): int
    {
        $values = $this->catalogOverride ?? PageDesign::catalogValues(is_string($this->data()['catalog'] ?? null) ? $this->data()['catalog'] : null);

        return (int) $values['cardName'];
    }

    /**
     * CARD-2: whether the product cards carry their sizes strip («Размери върху картата», the «Каталог» zone; default ON), from the same cached payload (no query). A bad stored value is ON (that value
     * alone). The signed preview carries the working copy for ONE request.
     */
    public function catalogCardSizes(): bool
    {
        $values = $this->catalogOverride ?? PageDesign::catalogValues(is_string($this->data()['catalog'] ?? null) ? $this->data()['catalog'] : null);

        return ($values['cardSizes'] ?? true) !== false;
    }

    /** GAP-1: the PUBLISHED horizontal gap (px) of the card grid, from the cached payload (no query); 16 for a shop that never set it. */
    public function catalogGapX(): int
    {
        return PageDesign::gaps(is_string($this->data()['page'] ?? null) ? $this->data()['page'] : null)['gapX'];
    }

    /**
     * CT-4: how each built-in filter of the category page is shown (`off` | `list` | `links` | `buttons`), from the same PUBLISHED payload as the layout (no query); the signed preview carries the working copy.
     *
     * @return array{brand: string, season: string, tag: string, collection: string}
     */
    public function catalogFilterKinds(): array
    {
        if ($this->sidebarOverride !== null) {
            return $this->sidebarOverride['kinds'];
        }

        $values = $this->catalogOverride ?? PageDesign::catalogValues(is_string($this->data()['catalog'] ?? null) ? $this->data()['catalog'] : null);

        return ['brand' => (string) $values['filterBrand'], 'season' => (string) $values['filterSeason'], 'tag' => (string) $values['filterTag'], 'collection' => (string) $values['filterCollection']];
    }

    /**
     * P1: the PUBLISHED raw rows of the «Сайдбар» list (`{key, show}`, not yet cleaned against the shop's known filters: FilterCatalog does that), or null when the merchant never saved it (the defaults apply).
     * The signed preview carries the working copy for ONE request. From the same cached payload: no query.
     *
     * @return list<mixed>|null
     */
    public function sidebarFilters(): ?array
    {
        return $this->sidebarOverride !== null ? $this->sidebarOverride['filters'] : \App\Storefront\Sidebar\SidebarFilters::rowsFromJson($this->data()['sidebar'] ?? null);
    }

    /** P1: the signed preview of «Сайдбар»: the validated working copy for THIS request only. @param array{filters: list<array{key: string, show: bool}>, kinds: array<string, string>} $values */
    /**
     * P7-1: the ENABLED badge rows by kind (BadgeSet::fromJson of the compiled copy in the ONE cached payload: NO query; a copy that does not validate is []), memoised. [] = no badge: the card prints today's HTML and
     * `cards()` skips the resolver altogether.
     *
     * @return array<string, array<string, mixed>>
     */
    public function badgeSet(): array
    {
        return $this->badgesOverride ?? ($this->badgeRows ??= \App\Storefront\Badges\BadgeSet::fromJson($this->data()['badges'] ?? null));
    }

    /** P7-1: the working copy of «Значки» (a validated `{badges: [...]}`) as the preview shows it, for THIS request only. */
    public function previewBadges(array $working): void
    {
        $rows = [];

        foreach ($working['badges'] ?? [] as $row) {
            if (($row['enabled'] ?? false) !== true) {
                continue;
            }

            // P7-2: the custom rows are a list under `custom`, the built-ins are by kind (the shape of BadgeSet::fromJson)
            ($row['kind'] ?? null) === \App\Storefront\Badges\BadgeSet::CUSTOM ? $rows[\App\Storefront\Badges\BadgeSet::CUSTOM][] = $row : $rows[(string) $row['kind']] = $row;
        }

        $this->badgesOverride = $rows;
    }

    public function previewSidebar(array $values): void
    {
        $this->sidebarOverride = $values;
    }

    public function themeKey(): ?string
    {
        return $this->data()['theme'];
    }

    /**
     * DM-1: `dark` or null (light). Dark only while the stored mode is `dark`; one value for every visitor (no cookie, no request data), from the cached payload (no query).
     */
    public function mode(): ?string
    {
        return \App\Settings\AppearanceSettings::storedMode($this->data()['mode'] ?? null) === 'dark' ? 'dark' : null;
    }

    /** @return array{hash: string, fonts: list<string>, body: ?string}|null */
    public function compiled(): ?array
    {
        return $this->data()['compiled'];
    }

    /**
     * The banner to print NOW, or null: off, empty, or outside its dates (compared in the store time zone, no query).
     *
     * @return array{text: string, url: ?string, label: ?string}|null
     */
    public function banner(?DateTimeImmutable $now = null): ?array
    {
        $banner = $this->bannerOverride ?? $this->data()['banner'];

        if (($banner['enabled'] ?? false) !== true) {
            return null;
        }

        $zone = $this->timezone->zone();
        $now = ($now ?? new DateTimeImmutable('now'))->setTimezone($zone);

        foreach (['starts_at' => 1, 'ends_at' => -1] as $field => $direction) {
            if ($banner[$field] === null) {
                continue;
            }

            // VAL-1: the stored text is the store's wall clock; StoreDateTime is the one reader of it
            $edge = StoreDateTime::tryParse($banner[$field]);

            if ($edge === null) {
                continue;
            }

            if (($direction === 1 && $now < $edge) || ($direction === -1 && $now >= $edge)) {
                return null;
            }
        }

        return ['text' => $banner['text'], 'url' => $banner['url'], 'label' => $banner['label']];
    }

    /** CC-1: is a «Настройки за бисквитки» item shown in the header, the drawer or the footer (what a guest sees)? The same scan the layout uses; no query of its own. */
    public function cookieMenuLinkShown(): bool
    {
        return (bool) $this->forLayout()['cookieMenuLink'];
    }

    /** LOGO-1: THE shop name: the merchant's `site.name`, else APP_NAME exactly as before (ShopName is the caller everyone uses). */
    public function shopName(): string
    {
        // validated again on every read, like the logo: a tampered cache entry falls back to APP_NAME
        $name = \App\Settings\SiteLogo::cleanName(($this->data !== null ? $this->data['site'] ?? null : $this->peekedSite())['name'] ?? null);

        return $name ?? (string) config('app.name');
    }

    /**
     * The `site` part WITHOUT building the payload: a caller that only wants the name (a mail, a default text built while a layout is validated) must never write the cache entry (a refused publish
     * replaces none). A valid cache entry is read as it is; a missing or old one costs the ONE setting, never a rebuild. Memoised for the request.
     *
     * @return array{name: ?string, logo: ?array<string, mixed>}
     */
    private function peekedSite(): array
    {
        if ($this->peeked !== null) {
            return $this->peeked;
        }

        $cached = Cache::get(self::CACHE_KEY);

        return $this->peeked = is_array($cached) && is_array($cached['site'] ?? null)
            ? $cached['site']
            : ['name' => $this->settings->get(\App\Settings\SiteLogo::NAME), 'logo' => null];
    }

    /**
     * LOGO-1: what the «Лого» tab generated ({icon, main, dark}: each null or validated), or null when nothing is set or the stored value is damaged.
     *
     * @return array{icon: ?array<string, mixed>, main: ?array<string, mixed>, dark: ?array<string, mixed>}|null
     */
    public function siteLogo(): ?array
    {
        // validated again on EVERY read: a tampered cache entry is ignored, never printed
        return \App\Settings\SiteLogo::parseCompiled(json_encode($this->data()['site']['logo'] ?? null));
    }

    /**
     * CC-1: the cookie banner for the page's language, or null while it is off. The texts of the page's language (per key: stored, else the shipped default: never empty).
     *
     * @return array<string, mixed>|null
     */
    public function cookies(): ?array
    {
        $payload = $this->data()['cookies'] ?? null;

        if (! is_array($payload)) {
            return null;
        }

        $locale = app()->getLocale();
        $texts = $payload['texts'][$locale] ?? null;
        // CC-2: per key, stored else shipped default, ALSO for a cached payload built before a new text key existed (this entry lives in the cache across deploys): a missing key is never an error
        $payload['texts'] = is_array($texts) ? $texts + \App\Settings\CookieSettings::defaults($locale) : \App\Settings\CookieSettings::resolveTexts([], $locale);

        return $payload;
    }

    /**
     * What the layout needs: the token stylesheet's URL, the font to preload (the body font's latin file only) and the banner.
     *
     * @return array{tokensUrl: ?string, preloadFont: ?string, banner: array{text: string, url: ?string, label: ?string}|null, header: array<string, mixed>, footerMenu: list<array<string, mixed>>, footer: ?array<string, mixed>, previewCss: ?string}
     */
    public function forLayout(): array
    {
        $compiled = $this->compiled();
        $header = HeaderView::prepare($this->header(), $this->menuAt('header'), $this->menuAt('drawer') ?: $this->menuAt('header'));
        $footerMenu = $this->menuAt('footer');
        $footer = $this->footer();

        return [
            'tokensUrl' => $compiled === null ? null : '/storage/'.\App\Storefront\Appearance\AppearanceCompiler::DIRECTORY.'/tokens-'.$compiled['hash'].'.css',
            'preloadFont' => $compiled === null || $compiled['body'] === null ? null : '/fonts/storefront/'.$compiled['body'].'/'.($compiled['preload'] ?? $compiled['body'].'-latin-wght-normal.woff2'),
            'banner' => $this->banner(),
            'header' => $header,
            'footerMenu' => $footerMenu,
            'footer' => $footer,
            // CC-1: does what the layout is about to print (the header with its drawer, the footer: its blocks, or the old footer's menu) hold a «Настройки за бисквитки» item? No: the fallback strip is printed.
            'cookieMenuLink' => \App\Storefront\Cookies\CookieMenuLink::present([$header, $footer ?? $footerMenu]),
            'previewCss' => $this->previewCss,
            // CC-1: the banner of the shop's language (null = off): identical for every visitor, the cookie is never read here
            'cookies' => $this->cookies(),
            // LOGO-1: the site icon's three files (null = the static SVG tag, byte for byte as before)
            'siteIcon' => $this->siteLogo()['icon'] ?? null,
            // DM-1: `dark` prints data-theme="dark" on <html>; null (light) prints nothing
            'mode' => $this->mode(),
            // DS-2b: the simplified header of the cart, the checkout and the order-received page; `forced` = the Design screen's preview, which is not one of those routes
            'checkoutHeader' => $this->checkoutHeader(),
            'checkoutHeaderForced' => $this->checkoutHeaderOverride !== false,
        ];
    }
}
