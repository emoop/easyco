<?php

namespace App\Hooks;

use App\Media\Usage\MediaUsageProvider;
use App\Rules\PlainText;
use Closure;
use EasyCo\Extensibility\HookRegistry;

/**
 * What the core accepts of what a FILTER listener returns (VAL-2e; validation-architecture.md §3.3c).
 *
 * Each guard is set on the registry once (`HookRegistry::guardFilter()`), so EVERY caller of the hook gets it, today's and a future one.
 * A guard answers `null` (accept) or a closed reason code. A refused return is discarded: the value from before that listener goes on
 * to the next, and the registry logs the hook name, the listener and the reason, never the value.
 *
 * Only the filters whose return was TRUSTED are here. The ones whose consumer already validates (`shipping.quotes`, the header and footer
 * catalogues, `privacy.customer.lists`, `shipping.method.form_fields`) are not repeated: one owner per rule. The FORMAT of a product slug
 * stays with `Product` (it throws, loudly, at the write); the guard adds the type and the column width, which Product does not check.
 */
final class HookReturnGuards
{
    /** the width of the `string()` columns the three catalog filters write into (`catalog_products.slug`, `.base_sku`, `catalog_variations.sku`, `.barcode`) */
    public const MAX_TEXT = 255;

    /** a view name: dot or `::` separated segments of letters, digits, `_` and `-` */
    private const VIEW_NAME = '/^[A-Za-z0-9_-]+(?:(?:\.|::)[A-Za-z0-9_-]+)*$/D';

    /** the filters that have a guard: the test pins the list against the hooks the core applies */
    public const HOOKS = [
        'catalog.product.base_sku',
        'catalog.product.slug',
        'catalog.variation.sku',
        'catalog.variation.barcode',
        'privacy.export.sections',
        'media.usages',
        'storefront.checkout.express',
    ];

    public static function register(HookRegistry $hooks): void
    {
        $hooks->guardFilter('catalog.product.base_sku', self::text(required: true));
        $hooks->guardFilter('catalog.variation.sku', self::text(required: true));
        $hooks->guardFilter('catalog.variation.barcode', self::barcode());
        $hooks->guardFilter('catalog.product.slug', self::slug());
        $hooks->guardFilter('privacy.export.sections', self::exportSections(...), self::keepNewSections(...));
        $hooks->guardFilter('media.usages', self::mediaProviders(...));
        $hooks->guardFilter('storefront.checkout.express', self::viewNames(...));
    }

    /** a single-line text for a `string()` column: a string, plain text, within the column. Empty only where it means «none» (a barcode) or was already so. */
    private static function text(bool $required): Closure
    {
        return static function (mixed $returned, mixed $before) use ($required): ?string {
            if ($returned === $before) {
                return null;
            }

            if (! is_string($returned)) {
                return 'not_a_string';
            }

            if ($required && $returned === '') {
                return 'empty';
            }

            if (mb_strlen($returned) > self::MAX_TEXT) {
                return 'too_long';
            }

            return PlainText::passes($returned) ? null : 'not_plain_text';
        };
    }

    /** VAL-4b: a barcode, or «none» as null or the empty string */
    private static function barcode(): Closure
    {
        $text = self::text(required: false);

        return static fn (mixed $returned, mixed $before): ?string => $returned === null ? null : $text($returned, $before);
    }

    private static function slug(): Closure
    {
        return static function (mixed $returned): ?string {
            if (! is_string($returned)) {
                return 'not_a_string';
            }

            return mb_strlen($returned) > self::MAX_TEXT ? 'too_long' : null;
        };
    }

    /**
     * a list of sections: no section that was in the export is removed or turned into a wrong shape (the builder drops a section of a wrong
     * shape, so that would remove core data). A NEW section of a wrong shape is not refused here: the builder drops it and keeps the rest, as before.
     */
    private static function exportSections(mixed $returned, mixed $before): ?string
    {
        if (! is_array($returned)) {
            return 'not_an_array';
        }

        foreach (is_array($before) ? array_keys($before) : [] as $name) {
            if (! array_key_exists($name, $returned)) {
                return 'section_removed';
            }

            if (! self::isSection($returned[$name])) {
                return 'bad_section';
            }
        }

        return null;
    }

    /** VAL-4b: what stands after a refused return: every section from before the listener, untouched, plus the listener's NEW sections that have a section's shape */
    private static function keepNewSections(mixed $returned, mixed $before): mixed
    {
        if (! is_array($returned) || ! is_array($before)) {
            return $before;
        }

        foreach ($returned as $name => $section) {
            if (! array_key_exists($name, $before) && self::isSection($section)) {
                $before[$name] = $section;
            }
        }

        return $before;
    }

    private static function isSection(mixed $section): bool
    {
        return is_array($section) && isset($section['title'], $section['data']) && is_string($section['title']) && is_array($section['data']);
    }

    /**
     * a list: every provider that was there stays (a media file is only swept when NO provider uses it). An entry that is not a provider is
     * not refused here: the registry skips it and logs it once, as before.
     */
    private static function mediaProviders(mixed $returned, mixed $before): ?string
    {
        if (! is_array($returned)) {
            return 'not_an_array';
        }

        foreach (is_array($before) ? $before : [] as $provider) {
            if (! in_array($provider, $returned, true)) {
                return 'provider_removed';
            }
        }

        return null;
    }

    /** a list (the page keeps the entries that are a view name of a view that exists, and skips the others, as before) */
    private static function viewNames(mixed $returned): ?string
    {
        return is_array($returned) ? null : 'not_an_array';
    }

    /** a Blade view name: `a.b` or `pkg::a.b`; letters, digits, `_` and `-`, at most 190 characters */
    public static function isViewName(mixed $name): bool
    {
        return is_string($name) && strlen($name) <= 190 && preg_match(self::VIEW_NAME, $name) === 1;
    }
}
