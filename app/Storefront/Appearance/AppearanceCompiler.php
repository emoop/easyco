<?php

namespace App\Storefront\Appearance;

use App\Content\HtmlBlocks\HtmlBlockStyle;
use App\Storefront\Home\ContainerBlock;
use App\Settings\AppearanceSettings;
use App\Settings\Contracts\SiteSettingsRepository;
use App\Storefront\Footer\FooterLayout;
use App\Storefront\Footer\FooterValidator;
use App\Storefront\Header\HeaderLayout;
use App\Storefront\Header\HeaderValidator;
use App\Storefront\PageDesign\PageDesign;
use App\Storefront\Content\ContentSet;
use App\Storefront\Cookies\Contrast;
use App\Storefront\ProductSummary\PurchaseStyle;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

/**
 * Compiles the saved appearance values into ONE small stylesheet (storefront-customization-design.md 3.2, C-D8): `:root { --sf-...: ...; }` for every
 * token that DIFFERS from its default, plus the `@font-face` rules of the chosen families ONLY. Written to the `public` disk as
 * `appearance/tokens-{sha1-12}.css` (the name changes with the content, so the link can be immutable); the previous file is kept for pages cached a
 * moment earlier and every older one is removed.
 *
 * PURE apart from the write: css() takes values in and gives the text out. EVERY value is re-validated here (a colour is `#RRGGBB`, a font / radius /
 * button style is an entry of its closed list), so nothing that is not a validated value can reach the output, whoever calls it. Hex colours are written
 * in lower case. An untouched shop (no override) compiles to NOTHING: no file, no link, the fallbacks inside storefront.css apply (today's look).
 */
final class AppearanceCompiler
{
    public const DIRECTORY = 'appearance';

    private const SYSTEM_SANS = "ui-sans-serif, system-ui, -apple-system, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif";

    private const SERIF = "Georgia, 'Times New Roman', serif";

    /** How far the hover colour of the primary moves towards white: #171717 becomes today's #404040. */
    private const HOVER_MIX = 0.1767;

    public function __construct(private readonly ?string $fontManifestPath = null)
    {
    }

    /**
     * The stylesheet text for these OVERRIDES (setting key => value; a missing key = its default), or null when nothing differs from the defaults.
     *
     * @param  array<string, string>  $overrides
     * @param  array<string, string>  $pageVars  GL-2: the variables of the two plain Design sections (PageDesign::vars), only what differs from the defaults
     * @param  array<string, string>  $cloudVars  DRIBNI-5: the listing cloud's colours (ContentSet::storedVars), a CLOSED list re-checked here
     * @param  array<string, string>  $buyVars  PB-1: the product page's add-to-cart button (`--sf-buy-*`, PurchaseStyle::vars), only what differs from the defaults, a CLOSED list re-checked here
     * @param  list<string>  $blockRules  HB-1: the rules of the styled HTML blocks (`.sf-hb-{id}{...}`, HtmlBlockStyle::css), each checked again here against the closed template
     * @throws InvalidArgumentException a value that is not valid for its key
     */
    public function css(array $overrides, array $metrics = [], array $badgeColors = [], array $footerVars = [], array $headerColors = [], array $checkoutVars = [], array $pageVars = [], array $blockRules = [], array $buyVars = [], array $cloudVars = [], array $cookieVars = [], array $containerRules = []): ?string
    {
        $effective = $this->effective($overrides);
        $defaults = AppearanceSettings::defaults();
        $vars = [];

        // DM-1: in dark mode (the stored mode) the 13 base colour tokens of the merchant are NOT emitted: the dark palette of storefront.css replaces them. Their light values stay stored
        // and are compiled again when the mode goes back to light. Everything else (fonts, radius, button style, every zone list) is compiled exactly as in light mode.
        $dark = AppearanceSettings::storedMode($effective[AppearanceSettings::MODE]) === 'dark';

        foreach (AppearanceSettings::COLORS as [$key, $variable]) {
            if (! $dark && $effective[$key] !== $defaults[$key]) {
                $vars[] = "{$variable}: ".strtolower($effective[$key]).';';

                if ($key === 'appearance.color.primary') {
                    $vars[] = '--sf-primary-hover: '.$this->towardsWhite(strtolower($effective[$key]), self::HOVER_MIX).';';
                }
            }
        }

        if ($effective[AppearanceSettings::FONT_BODY] !== 'system') {
            $vars[] = '--sf-font-body: '.$this->stack($effective[AppearanceSettings::FONT_BODY]).';';
        }

        if ($effective[AppearanceSettings::FONT_HEADING] !== 'same') {
            $vars[] = '--sf-font-heading: '.$this->stack($effective[AppearanceSettings::FONT_HEADING]).';';
        }

        // LK-1: a heading family that has no bold of its own (the manifest's `heading_weight`) hands the headings its heaviest real weight, so the browser never fakes a bold
        $headingFont = $effective[AppearanceSettings::FONT_HEADING] === 'same' ? $effective[AppearanceSettings::FONT_BODY] : $effective[AppearanceSettings::FONT_HEADING];
        $headingWeight = $headingFont === 'system' ? null : ($this->manifest()[$headingFont]['heading_weight'] ?? null);

        if ($headingWeight !== null) {
            if (! is_int($headingWeight) || $headingWeight < 100 || $headingWeight > 900) {
                throw new InvalidArgumentException('The heading weight is not valid.');
            }

            $vars[] = '--sf-heading-weight: '.$headingWeight.';';
        }

        $radius = $effective[AppearanceSettings::RADIUS];

        if ($radius !== 'md') {
            $base = AppearanceSettings::RADII[$radius];

            if ($radius === 'pill') {
                $vars[] = '--sf-r-btn: 9999px;';
            } else {
                $vars[] = '--sf-r-sm: '.$this->px($base * 0.75).';';
                $vars[] = '--sf-r-md: '.$this->px($base).';';
                $vars[] = '--sf-r-lg: '.$this->px($base * 1.5).';';
            }
        }

        if ($effective[AppearanceSettings::BUTTON] === 'outline') {
            // An outline button: no fill, the primary colour as its text and as a 2px ring (an inset shadow: no layout shift).
            $vars[] = '--sf-btn-bg: transparent;';
            $vars[] = '--sf-btn-text: var(--sf-primary, #171717);';
            $vars[] = '--sf-btn-bw: 2px;';
        }

        // D2: the header's row and logo heights (px). A value equal to its default is NOT written (the fallbacks in storefront.css are the defaults).
        $metricDefaults = HeaderLayout::metricDefaults();

        foreach ($metrics as $variable => $value) {
            if (! array_key_exists($variable, $metricDefaults) || ! is_int($value) || $value < 0 || $value > 400) {
                throw new InvalidArgumentException('A header metric is not valid.');
            }

            if ($value !== $metricDefaults[$variable]) {
                $vars[] = "{$variable}: {$value}px;";
            }
        }

        // FT-1: the footer's colours and border (the published footer's variables): a colour `#rrggbb` or a width `Npx`, checked again here.
        foreach ($footerVars as $variable => $value) {
            $isColor = in_array($variable, ['--sf-ftu-bg', '--sf-ftu-text', '--sf-ftu-bc', '--sf-ftl-bg', '--sf-ftl-text'], true) && AppearanceSettings::isHex($value);
            $isWidth = $variable === '--sf-ftu-bw' && is_string($value) && preg_match('/^[0-4]px$/', $value) === 1;

            if (! $isColor && ! $isWidth) {
                throw new InvalidArgumentException('A footer variable is not valid.');
            }

            $vars[] = "{$variable}: ".strtolower($value).';';
        }

        // DS-2a: the header rows' colours (only the rows that set one): `--sf-hdr-{d|m}-{top|main|bottom}-{bg|fg}: #rrggbb`; DS-2c: the cart element's `--sf-cart-{d|m}-{fg|badge-bg|badge-fg}`; checked again here.
        foreach ($headerColors as $variable => $value) {
            if (preg_match('/^--sf-(?:hdr-[dm]-(?:top|main|bottom)-(?:bg|fg)|cart-[dm]-(?:fg|badge-bg|badge-fg))$/', (string) $variable) !== 1 || ! AppearanceSettings::isHex($value)) {
                throw new InvalidArgumentException('A header colour is not valid.');
            }

            $vars[] = "{$variable}: ".strtolower($value).';';
        }

        // DS-2b: the simplified checkout header's colours (`#rrggbb`) and logo heights (`NNpx`), only the ones that are set, checked again here.
        foreach ($checkoutVars as $variable => $value) {
            $isColor = in_array($variable, ['--sf-chdr-bg', '--sf-chdr-fg'], true) && AppearanceSettings::isHex($value);
            $isHeight = in_array($variable, ['--sf-chdr-logo-d-h', '--sf-chdr-logo-m-h'], true) && is_string($value) && preg_match('/^[1-9][0-9]px$/', $value) === 1;

            if (! $isColor && ! $isHeight) {
                throw new InvalidArgumentException('A checkout header variable is not valid.');
            }

            $vars[] = "{$variable}: ".strtolower($value).';';
        }

        // GL-2: the page padding, the cards' border and corners, the gallery's gaps and corners, the sticky switch: a CLOSED list of variables with values of the exact form they are written in, checked again here.
        foreach ($pageVars as $variable => $value) {
            if (! PageDesign::isValidVar((string) $variable, $value)) {
                throw new InvalidArgumentException('A page design variable is not valid.');
            }

            $vars[] = "{$variable}: {$value};";
        }

        // PB-1: the add-to-cart button's variables, a CLOSED list with values of the exact form they are written in
        foreach ($buyVars as $variable => $value) {
            if (! PurchaseStyle::isValidVar((string) $variable, $value)) {
                throw new InvalidArgumentException('A purchase button variable is not valid.');
            }

            $vars[] = "{$variable}: {$value};";
        }

        // DRIBNI-5: the listing cloud's colours, a CLOSED list with values of the exact form they are written in
        foreach ($cloudVars as $variable => $value) {
            if (! ContentSet::isValidCloudVar((string) $variable, $value)) {
                throw new InvalidArgumentException('A cloud colour variable is not valid.');
            }

            $vars[] = "{$variable}: {$value};";
        }

        // CC-1: the cookie banner's button colour and its COMPUTED text colour, a CLOSED list of two hex values (written only while the banner is on and the colour is not the default)
        foreach ($cookieVars as $variable => $value) {
            if (! \App\Settings\CookieSettings::isValidVar((string) $variable, $value)) {
                throw new InvalidArgumentException('A cookie banner variable is not valid.');
            }

            $vars[] = "{$variable}: {$value};";
        }

        // HB-1: a rule of a styled HTML block, a CLOSED template re-checked as a whole (an invalid one is refused, like the other closed lists); nothing is written when no block is styled
        foreach ($blockRules as $rule) {
            if (! is_string($rule) || ! HtmlBlockStyle::isValidRule($rule)) {
                throw new InvalidArgumentException('An HTML block rule is not valid.');
            }
        }

        $blocks = $blockRules === [] ? '' : implode("\n", $blockRules)."\n";

        // DES-CONT: the custom colours of the containers, one class per colour, each rule a CLOSED template checked again
        foreach ($containerRules as $rule) {
            if (! is_string($rule) || ! ContainerBlock::isValidRule($rule)) {
                throw new InvalidArgumentException('A container colour rule is not valid.');
            }
        }

        $blocks .= $containerRules === [] ? '' : implode("\n", $containerRules)."\n";

        $faces = $this->fontFaces($this->fontKeys($effective));
        $badges = $this->badgeClasses($badgeColors);

        $darkBlock = $dark ? $this->darkButtonBlock($effective[AppearanceSettings::DARK_BUTTON]) : '';

        if ($vars === [] && $darkBlock === '' && $faces === '' && $badges === '' && $blocks === '') {
            return null;
        }

        $css = $vars === [] ? '' : ":root {\n    ".implode("\n    ", $vars)."\n}\n";

        return $css.$darkBlock.$badges.$blocks.$faces;
    }

    /**
     * DM-1: the dark mode's button colour, written ONLY when it differs from the shipped default (the default and its computed text and hover are already in storefront.css, so a dark shop works with
     * no token file). The text colour is COMPUTED (Contrast::bestText), never typed, and the hover is the light primary's own computation. A colour that fails the contrast rules (button vs the dark page
     * 3:1, text vs button 4.5:1) is dropped like any invalid value: the shipped default stays. The selector `html[data-theme='dark']` outweighs the light `:root`.
     */
    private function darkButtonBlock(string $color): string
    {
        $color = strtolower($color);

        if ($color === AppearanceSettings::DEFAULT_DARK_BUTTON) {
            return '';
        }

        $check = Contrast::darkButton($color);

        if (! $check['ok']) {
            return '';
        }

        return "html[data-theme='dark'] {\n    --sf-primary: {$color};\n    --sf-on-primary: {$check['textColour']};\n    --sf-primary-hover: ".$this->towardsWhite($color, self::HOVER_MIX).";\n}\n";
    }

    /**
     * The family keys that need files (never `system`), body first.
     *
     * @param  array<string, string>  $overrides
     * @return list<string>
     */
    public function fontKeys(array $overrides): array
    {
        $effective = $this->effective($overrides);
        $keys = [];

        foreach ([$effective[AppearanceSettings::FONT_BODY], $effective[AppearanceSettings::FONT_HEADING]] as $key) {
            if ($key !== 'system' && $key !== 'same' && ! in_array($key, $keys, true)) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * Writes the stylesheet and returns what `appearance.compiled` stores, or null when there is nothing to compile.
     *
     * @param  array<string, string>  $overrides
     * @return array{hash: string, fonts: list<string>, body: ?string}|null
     */
    public function compile(array $overrides, ?string $previousHash = null, ?array $metrics = null): ?array
    {
        $css = $this->css($overrides, $metrics ?? $this->publishedMetrics(), $this->storedBadgeColors(), $this->publishedFooterVars(), $this->publishedHeaderColors(), $this->publishedCheckoutVars(), PageDesign::storedVars(app(SiteSettingsRepository::class)), HtmlBlockStyle::storedRules(), PurchaseStyle::storedVars(app(SiteSettingsRepository::class)), ContentSet::storedVars(app(SiteSettingsRepository::class)), \App\Settings\CookieSettings::vars(app(SiteSettingsRepository::class)->getMany([\App\Settings\CookieSettings::ENABLED, \App\Settings\CookieSettings::COLOR])), $this->publishedContainerRules($overrides));

        if ($css === null) {
            $this->prune(null, $previousHash);

            return null;
        }

        $hash = substr(sha1($css), 0, 12);
        $disk = Storage::disk('public');
        $path = self::DIRECTORY.'/tokens-'.$hash.'.css';

        if (! $disk->exists($path)) {
            $disk->put($path, $css);
        }

        $this->prune($hash, $previousHash);

        $effective = $this->effective($overrides);
        $body = $effective[AppearanceSettings::FONT_BODY];

        $compiled = ['hash' => $hash, 'fonts' => $this->fontKeys($overrides), 'body' => $body === 'system' ? null : $body];

        // FN-1: a static body family names the file to preload (its regular latin face); a variable one keeps the old name pattern and the stored value stays what it was
        $preload = $body === 'system' ? null : $this->preloadFile($body);
        $preload === null || $compiled['preload'] = $preload;

        return $compiled;
    }

    /** FN-1: the file to preload for a STATIC body family (weight 400, normal, latin), or null (a variable family: the name pattern the page always used). */
    private function preloadFile(string $key): ?string
    {
        foreach ($this->manifest()[$key]['faces'] ?? [] as $face) {
            if (isset($face['weight']) && $face['weight'] === 400 && ($face['style'] ?? null) === 'normal' && ($face['subset'] ?? null) === 'latin' && preg_match('/^[a-z0-9-]{1,80}\.woff2$/', (string) $face['file']) === 1) {
                return $face['file'];
            }
        }

        return null;
    }

    /**
     * DES-CONT: the colour rules of the PUBLISHED containers («Начална» and «Под галерията», in `design.compiled`), kept on every later save like the other published colours. A draft's colours are never here.
     *
     * @param  array<string, string>  $overrides
     * @return list<string>
     */
    private function publishedContainerRules(array $overrides): array
    {
        $zones = \App\Storefront\CheckoutHeader\CheckoutHeaderCompiler::document(app(SiteSettingsRepository::class)->get(AppearanceSettings::DESIGN_COMPILED_KEY))['zones'];

        return $this->containerRules([
            ...ContainerBlock::settingsIn($zones[\App\Storefront\Home\HomeCatalog::ZONE][\App\Storefront\Home\HomeCatalog::SCOPE]['layout']['sections'] ?? []),
            ...ContainerBlock::settingsIn($zones[\App\Storefront\Below\BelowCompiler::ZONE]['slots'] ?? []),
        ], $overrides);
    }

    /**
     * DES-CONT.1: the rules of these containers with the theme colours of these overrides (the automatic text colour of a palette background is computed from them, so a theme save recompiles it).
     *
     * @param  list<array<string, mixed>>  $containers  settings
     * @param  array<string, string>  $overrides
     * @return list<string>
     */
    public function containerRules(array $containers, array $overrides): array
    {
        return ContainerBlock::rules($containers, $this->themeColors($overrides));
    }

    /** The light theme's colours with these overrides: token => `#rrggbb`. @param array<string, string> $overrides @return array<string, string> */
    public function themeColors(array $overrides): array
    {
        $effective = $this->effective($overrides);
        $colors = [];

        foreach (AppearanceSettings::COLORS as $token => [$key]) {
            $colors[$token] = strtolower($effective[$key]);
        }

        return $colors;
    }

    /**
     * MENU-2: one class per custom badge colour (`.sf-badge-c-1a2b3c`), so that a menu item's colour is never a `style=` attribute. The text colour is the one (white or
     * black) with the better contrast on that background.
     *
     * @param  list<string>  $colors  `#rrggbb`, already validated by the menu validator (checked again here)
     */
    private function badgeClasses(array $colors): string
    {
        $css = '';

        foreach (array_slice(array_values(array_unique(array_map('strtolower', array_filter($colors, fn ($c): bool => AppearanceSettings::isHex($c))))), 0, 48) as $color) {
            $light = self::prefersDarkText($color);
            $css .= '.sf-badge-c-'.substr($color, 1).' { --sf-badge-bg: '.$color.'; --sf-badge-fg: '.($light ? '#111111' : '#ffffff').'; }'."\n";
        }

        return $css;
    }

    /** The automatic text colour on `#rrggbb` (menu badges; DES-CONT.1: containers too): true = a dark text has the better contrast, false = a light one. */
    public static function prefersDarkText(string $hex): bool
    {
        return self::luminance($hex) > 0.179;
    }

    /** WCAG contrast ratio (1 to 21) of two `#rrggbb` colours. */
    public static function contrastRatio(string $a, string $b): float
    {
        $one = self::luminance($a);
        $two = self::luminance($b);

        return (max($one, $two) + 0.05) / (min($one, $two) + 0.05);
    }

    /** WCAG relative luminance of `#rrggbb`. */
    private static function luminance(string $hex): float
    {
        $channel = static function (int $value): float {
            $v = $value / 255;

            return $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        };

        return 0.2126 * $channel((int) hexdec(substr($hex, 1, 2))) + 0.7152 * $channel((int) hexdec(substr($hex, 3, 2))) + 0.0722 * $channel((int) hexdec(substr($hex, 5, 2)));
    }

    /**
     * The custom badge colours of the STORED compiled menus (`menus.compiled`), so that an appearance save never drops their classes from the stylesheet.
     *
     * @return list<string>
     */
    private function storedBadgeColors(): array
    {
        $json = app(SiteSettingsRepository::class)->get(AppearanceSettings::MENUS_COMPILED_KEY);
        $data = is_string($json) ? json_decode($json, true) : null;

        return is_array($data) ? \App\Storefront\Menu\MenuCompiler::customColors($data['menus'] ?? []) : [];
    }

    /**
     * The sizes of the PUBLISHED header (header.compiled), so that an appearance save never drops them from the stylesheet. Re-validated: a layout that
     * does not validate contributes nothing.
     *
     * @return array<string, int>
     */
    private function publishedMetrics(): array
    {
        $json = app(SiteSettingsRepository::class)->get(AppearanceSettings::HEADER_COMPILED_KEY);
        $data = is_string($json) ? json_decode($json, true) : null;

        if (! is_array($data) || ! is_array($data['layout'] ?? null)) {
            return [];
        }

        $validation = HeaderValidator::validate($data['layout']);

        return $validation->passes() ? HeaderLayout::metrics($validation->layout) : [];
    }

    /**
     * The variables of the PUBLISHED simplified checkout header (`design.compiled`), kept on every later appearance, header or footer save. Re-validated; off = none.
     *
     * @return array<string, string>
     */
    private function publishedCheckoutVars(): array
    {
        $values = \App\Storefront\CheckoutHeader\CheckoutHeaderCompiler::published(app(SiteSettingsRepository::class)->get(AppearanceSettings::DESIGN_COMPILED_KEY));

        return $values !== null && $values['enabled'] === true ? \App\Storefront\CheckoutHeader\CheckoutHeaderCompiler::vars($values) : [];
    }

    /**
     * The row colours of the PUBLISHED header (header.compiled), kept on every later appearance or footer save like the heights. Re-validated.
     *
     * @return array<string, string>
     */
    private function publishedHeaderColors(): array
    {
        $json = app(SiteSettingsRepository::class)->get(AppearanceSettings::HEADER_COMPILED_KEY);
        $data = is_string($json) ? json_decode($json, true) : null;

        if (! is_array($data) || ! is_array($data['layout'] ?? null)) {
            return [];
        }

        $validation = HeaderValidator::validate($data['layout']);

        return $validation->passes() ? HeaderLayout::colorVars($validation->layout) : [];
    }

    /**
     * The colours and border of the PUBLISHED footer (footer.compiled), so that an appearance or header save never drops them from the stylesheet. Re-validated.
     *
     * @return array<string, string>
     */
    private function publishedFooterVars(): array
    {
        $json = app(SiteSettingsRepository::class)->get(AppearanceSettings::FOOTER_COMPILED_KEY);
        $data = is_string($json) ? json_decode($json, true) : null;

        if (! is_array($data) || ! is_array($data['layout'] ?? null)) {
            return [];
        }

        $validation = FooterValidator::validate($data['layout']);

        return $validation->passes() ? FooterLayout::vars($validation->layout) : [];
    }

    /** Keeps the new file and the previous one; removes every other tokens file. */
    private function prune(?string $current, ?string $previous): void
    {
        $disk = Storage::disk('public');
        $keep = array_filter([$current, $previous]);

        foreach ($disk->files(self::DIRECTORY) as $file) {
            if (preg_match('#/tokens-([0-9a-f]{12})\.css$#', $file, $m) === 1 && ! in_array($m[1], $keep, true)) {
                $disk->delete($file);
            }
        }
    }

    /**
     * Every token with its value (the default where not overridden), each one validated.
     *
     * @param  array<string, string>  $overrides
     * @return array<string, string>
     */
    private function effective(array $overrides): array
    {
        $effective = AppearanceSettings::defaults();

        foreach ($overrides as $key => $value) {
            if (! array_key_exists($key, $effective)) {
                throw new InvalidArgumentException('Unknown appearance setting.');
            }

            $effective[$key] = $value;
        }

        foreach ($effective as $key => $value) {
            if (! AppearanceSettings::isValid($key, $value)) {
                throw new InvalidArgumentException('The value of an appearance setting is not valid.');
            }
        }

        return $effective;
    }

    private function stack(string $font): string
    {
        if ($font === 'system') {
            return self::SYSTEM_SANS;
        }

        $family = $this->manifest()[$font]['family'] ?? null;

        if (! is_string($family) || preg_match('/^[A-Za-z0-9 ]{1,40}$/', $family) !== 1) {
            throw new InvalidArgumentException('The font family is not available.');
        }

        // FN-1: a serif family says so in the manifest (`serif`); Lora, from before the flag existed, is one too
        return "'{$family}', ".($font === 'lora' || ($this->manifest()[$font]['serif'] ?? false) === true ? self::SERIF : self::SYSTEM_SANS);
    }

    /** @param  list<string>  $keys */
    private function fontFaces(array $keys): string
    {
        $css = '';

        foreach ($keys as $key) {
            $entry = $this->manifest()[$key] ?? null;

            if (! is_array($entry)) {
                throw new InvalidArgumentException('The font is not available.');
            }

            foreach ($entry['faces'] as $face) {
                if (preg_match('/^[a-z0-9-]{1,80}\.woff2$/', (string) $face['file']) !== 1 || preg_match('/^[U+0-9A-Fa-f,\- ]{1,400}$/', (string) $face['range']) !== 1) {
                    throw new InvalidArgumentException('The font manifest is not valid.');
                }

                // FN-1: a face with a `weight` is a STATIC one (one weight, one style); without it the face is a variable one, printed exactly as before
                if (isset($face['weight'])) {
                    if (! is_int($face['weight']) || $face['weight'] < 100 || $face['weight'] > 900 || ! in_array($face['style'] ?? null, ['normal', 'italic'], true) || preg_match('/^[A-Za-z0-9 ]{1,40}$/', (string) $entry['family']) !== 1) {
                        throw new InvalidArgumentException('The font manifest is not valid.');
                    }

                    $css .= "@font-face {\n    font-family: '{$entry['family']}';\n    font-style: {$face['style']};\n    font-display: swap;\n    font-weight: {$face['weight']};\n"
                        ."    src: url(/fonts/storefront/{$key}/{$face['file']}) format('woff2');\n    unicode-range: {$face['range']};\n}\n";

                    continue;
                }

                $css .= "@font-face {\n    font-family: '{$entry['family']}';\n    font-style: normal;\n    font-display: swap;\n    font-weight: 100 900;\n"
                    ."    src: url(/fonts/storefront/{$key}/{$face['file']}) format('woff2-variations');\n    unicode-range: {$face['range']};\n}\n";
            }
        }

        return $css;
    }

    /** @return array<string, array{family: string, faces: list<array{subset: string, file: string, range: string}>}> */
    private function manifest(): array
    {
        $path = $this->fontManifestPath ?? public_path('fonts/storefront/fonts.json');
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        if (! is_array($data)) {
            throw new InvalidArgumentException('The font manifest is missing (run npm run build).');
        }

        return $data;
    }

    private function px(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.').'px';
    }

    private function towardsWhite(string $hex, float $amount): string
    {
        $out = '#';

        foreach ([substr($hex, 1, 2), substr($hex, 3, 2), substr($hex, 5, 2)] as $part) {
            $c = (int) hexdec($part);
            $out .= str_pad(dechex((int) round($c + (255 - $c) * $amount)), 2, '0', STR_PAD_LEFT);
        }

        return $out;
    }
}
