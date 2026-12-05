<?php

namespace App\Storefront\Home;

use App\Settings\AppearanceSettings;
use App\Storefront\Appearance\AppearanceCompiler;

/**
 * DES-CONT: «Контейнер» — a component that holds other components (ONE level) and gives them a background, padding and lines. Used by «Начална» (a section with `children`) and «Под галерията» (a slot with
 * `children`). Every property is a CLOSED list; a custom colour is `#rrggbb`. Nothing reaches the page as `style=`: closed values become classes of storefront.css, a custom colour becomes a class named by the
 * colour (`sf-ct-bg-1a2b3c`) whose ONE rule is written into the token stylesheet (the way a menu badge's custom colour is). Pure: no query, no setting.
 */
final class ContainerBlock
{
    public const TYPE = 'container';

    /** Theme colours that can be picked: the appearance tokens, `on_primary` and the banner's own left out. Value => token (the class is `sf-ct-*-p-{token with "-"}`). */
    public const PALETTE = ['background', 'text', 'muted', 'primary', 'accent', 'border', 'header_bg', 'footer_bg'];

    public const CUSTOM = 'custom';

    public const NONE = 'none';

    /** DES-CONT.2: the space inside, above and below, each side on its own (0, 8, 16, 32, 48, 72, 96 px on a desktop). */
    public const PAD = ['0', 'xs', 's', 'm', 'l', 'xl', '2xl'];

    /** The values of the old one field for both sides (`pad_y`), still read from a stored container. */
    public const OLD_PAD_Y = ['0', 's', 'm', 'l'];

    /** `default` = the page's own side padding; the numbers are % of the container's width. */
    public const PAD_X = ['default', '0', '2', '4', '6', '8'];

    public const LINE_SIZES = ['1', '2', '3', '4'];

    public const ALIGNS = ['start', 'center', 'end'];

    /** DES-CONT.1: the text colour; `auto` decides only when there is a background. */
    public const TEXT_COLORS = ['auto', 'dark', 'light'];

    /** Palette backgrounds with a text token of their own in the theme (storefront.css maps them: no computing, never stale). */
    public const PAIRED = ['background', 'primary', 'header_bg', 'footer_bg'];

    /** The «light» text and, unless the theme's text colour was changed, the «dark» one. */
    private const LIGHT_INK = '#ffffff';

    private const DARK_INK = 'var(--sf-ct-dark-ink,#171717)';

    /** The most custom-colour rules the stylesheet takes. */
    public const MAX_RULES = 96;

    /** One rule of the token stylesheet, the whole of it: nothing else can be written. */
    private const RULE = '/^(?:\.sf-ct-(bg|ltc|lbc)-([0-9a-f]{6})\{--sf-ct-\1:#\2\}|html\[data-theme=\'dark\'\] \.sf-ct-bgd-([0-9a-f]{6})\{--sf-ct-bg:#\3\}|\.sf-ct\{--sf-ct-dark-ink:#[0-9a-f]{6}\}|\.sf-ct-tx-p-(?:text|muted|accent|border)\{--sf-ct-ink:(?:#ffffff|var\(--sf-ct-dark-ink,#171717\))\})\z/';

    /** @return array<string, array<string, mixed>> the container's own settings, in the order of the panel */
    public static function schema(): array
    {
        $enum = static fn (array $options, string $default, string $prefix): array => ['kind' => 'enum', 'options' => $options, 'default' => $default, 'options_prefix' => 'design.container.options.'.$prefix.'.'];
        $color = ['kind' => 'color', 'default' => null];
        $line = static fn (string $side): array => [
            "line_{$side}" => ['kind' => 'bool', 'default' => false],
            "line_{$side}_size" => $enum(self::LINE_SIZES, '1', 'size'),
            "line_{$side}_color" => $enum([...self::PALETTE, self::CUSTOM], 'border', 'color'),
            "line_{$side}_custom" => $color,
        ];

        return [
            'bg' => $enum([self::NONE, ...self::PALETTE, self::CUSTOM], self::NONE, 'color'),
            'bg_custom' => $color,
            'bg_dark' => $color,
            'text_color' => $enum(self::TEXT_COLORS, 'auto', 'text'),
            'pad_top' => $enum(self::PAD, '0', 'pad'),
            'pad_bottom' => $enum(self::PAD, '0', 'pad'),
            'pad_x' => $enum(self::PAD_X, 'default', 'pad_x'),
        ] + $line('top') + $line('bottom') + [
            'align' => $enum(self::ALIGNS, 'start', 'align'),
            'desktop' => ['kind' => 'bool', 'default' => true],
            'phone' => ['kind' => 'bool', 'default' => true],
        ];
    }

    /**
     * DES-CONT.2: a stored `pad_y` is read as BOTH sides (a side given on its own wins); the result holds the new fields only, so saving writes them. A value outside the old list is refused.
     *
     * @param  array<string, mixed>  $settings
     * @param  callable(string, string): void  $fail  (field, code)
     * @return array<string, mixed>
     */
    public static function upgrade(array $settings, callable $fail): array
    {
        if (! array_key_exists('pad_y', $settings)) {
            return $settings;
        }

        $old = $settings['pad_y'];
        unset($settings['pad_y']);

        if (! in_array($old, self::OLD_PAD_Y, true)) {
            $fail('pad_y', 'bad_choice');

            return $settings;
        }

        return $settings + ['pad_top' => $old, 'pad_bottom' => $old];
    }

    /** The rules between fields: a custom colour needs its colour; every colour is exactly `#rrggbb`. @param array<string, mixed> $clean @param callable(string, string): void $fail (field, code) */
    public static function check(array $clean, array $raw, callable $fail): void
    {
        foreach (['bg_custom' => 'bg', 'bg_dark' => null, 'line_top_custom' => 'line_top_color', 'line_bottom_custom' => 'line_bottom_color'] as $field => $chooser) {
            $given = $raw[$field] ?? null;
            $needed = $chooser !== null && ($clean[$chooser] ?? null) === self::CUSTOM && ($chooser === 'bg' || ($clean[str_replace('_color', '', $chooser)] ?? false) === true);

            if ($given !== null && $given !== '' && ! AppearanceSettings::isHex($given)) {
                $fail($field, 'bad_color');
            } elseif ($needed && ($given === null || $given === '')) {
                $fail($field, 'required');
            }
        }
    }

    /** The container's classes (closed lists, checked again here: a value outside its list is its default). @param array<string, mixed> $settings */
    public static function classes(array $settings): string
    {
        $pick = static fn (string $key, array $list, string $default): string => in_array($settings[$key] ?? null, $list, true) ? (string) $settings[$key] : $default;
        $classes = ['sf-ct'];

        $bg = self::colorClass('bg', $pick('bg', [self::NONE, ...self::PALETTE, self::CUSTOM], self::NONE), $settings['bg_custom'] ?? null);
        $old = $pick('pad_y', self::OLD_PAD_Y, '0');
        $padTop = $pick('pad_top', self::PAD, $old);
        $padBottom = $pick('pad_bottom', self::PAD, $old);

        if ($bg !== null) {
            $classes[] = 'sf-ct-has-bg';
            $classes[] = $bg;
            AppearanceSettings::isHex($settings['bg_dark'] ?? null) && $classes[] = 'sf-ct-bgd-'.self::slug($settings['bg_dark']);
            // content never touches the edge of a coloured box
            $padTop === '0' && $padTop = 's';
            $padBottom === '0' && $padBottom = 's';
        }

        array_push($classes, ...self::textClasses($pick('text_color', self::TEXT_COLORS, 'auto'), $bg === null ? self::NONE : $pick('bg', [...self::PALETTE, self::CUSTOM], self::NONE), $settings));

        $classes[] = 'sf-ct-pt-'.$padTop;
        $classes[] = 'sf-ct-pb-'.$padBottom;
        $classes[] = 'sf-ct-px-'.$pick('pad_x', self::PAD_X, 'default');

        foreach (['top' => 't', 'bottom' => 'b'] as $side => $short) {
            if (($settings["line_{$side}"] ?? false) !== true) {
                continue;
            }

            $color = self::colorClass('l'.$short.'c', $pick("line_{$side}_color", [...self::PALETTE, self::CUSTOM], 'border'), $settings["line_{$side}_custom"] ?? null);

            if ($color !== null) {
                $classes[] = 'sf-ct-l'.$short.' sf-ct-l'.$short.'w-'.$pick("line_{$side}_size", self::LINE_SIZES, '1');
                $classes[] = $color;
            }
        }

        $classes[] = 'sf-ct-al-'.$pick('align', self::ALIGNS, 'start');
        ($settings['desktop'] ?? true) === false && $classes[] = 'sf-ct-hide-d';
        ($settings['phone'] ?? true) === false && $classes[] = 'sf-ct-hide-m';

        return implode(' ', $classes);
    }

    /**
     * The token stylesheet's rules for the custom colours of these containers' settings, each once.
     *
     * @param  list<array<string, mixed>>  $containers  settings
     * @param  array<string, string>  $theme  token => the light theme's `#rrggbb`; only a colour that differs from its default needs a rule (storefront.css holds the defaults)
     * @return list<string>
     */
    public static function rules(array $containers, array $theme = []): array
    {
        $rules = [];
        $textRules = [];
        $defaults = AppearanceSettings::defaults();
        $changed = static fn (string $token): ?string => isset($theme[$token]) && AppearanceSettings::isHex($theme[$token]) && strtolower($theme[$token]) !== strtolower($defaults[AppearanceSettings::COLORS[$token][0]]) ? strtolower($theme[$token]) : null;

        foreach ($containers as $settings) {
            foreach (explode(' ', self::classes($settings)) as $class) {
                if (preg_match('/^sf-ct-tx-p-(text|muted|accent|border)$/', $class, $m) === 1 && ($hex = $changed($m[1])) !== null) {
                    $textRules[".{$class}{--sf-ct-ink:".(AppearanceCompiler::prefersDarkText($hex) ? self::DARK_INK : self::LIGHT_INK).'}'] = true;
                }

                // the theme's own text colour is what «dark» means once the merchant changed it
                if (str_starts_with($class, 'sf-ct-ink') && ($hex = $changed('text')) !== null) {
                    $textRules[".sf-ct{--sf-ct-dark-ink:{$hex}}"] = true;
                }

                if (preg_match('/^sf-ct-(bg|ltc|lbc)-([0-9a-f]{6})$/', $class, $m) === 1) {
                    $rules[".{$class}{--sf-ct-{$m[1]}:#{$m[2]}}"] = true;
                } elseif (preg_match('/^sf-ct-bgd-([0-9a-f]{6})$/', $class, $m) === 1) {
                    $rules["html[data-theme='dark'] .{$class}{--sf-ct-bg:#{$m[1]}}"] = true;
                }
            }
        }

        $rules = array_keys($rules);
        // the dark rules last: they win over the light ones whatever the order of the containers
        usort($rules, static fn (string $a, string $b): int => str_starts_with($a, 'html') <=> str_starts_with($b, 'html'));

        // the text rules are few (at most five) and do not count against the custom colours
        return [...array_keys($textRules), ...array_slice($rules, 0, self::MAX_RULES)];
    }

    public static function isValidRule(string $rule): bool
    {
        return preg_match(self::RULE, $rule) === 1;
    }

    /** The settings of every container of a list of sections or slots. @return list<array<string, mixed>> */
    public static function settingsIn(mixed $list): array
    {
        $out = [];

        foreach (is_array($list) ? $list : [] as $item) {
            is_array($item) && ($item['type'] ?? null) === self::TYPE && is_array($item['settings'] ?? null) && $out[] = $item['settings'];
        }

        return $out;
    }

    /**
     * The sections AND the containers' children, in order, keyed by their place: `0`, `1`, `2.0`, `2.1`… (the key the compiled pictures of a section are kept under).
     *
     * @param  list<array<string, mixed>>  $sections
     * @return array<int|string, array<string, mixed>>
     */
    public static function flat(array $sections): array
    {
        $out = [];

        foreach (array_values($sections) as $i => $section) {
            $out[(string) $i] = $section;

            if (is_array($section) && ($section['type'] ?? null) === self::TYPE) {
                foreach (array_values(is_array($section['children'] ?? null) ? $section['children'] : []) as $j => $child) {
                    $out[$i.'.'.$j] = $child;
                }
            }
        }

        return $out;
    }

    /**
     * `sf-ct-tx-*` is the text colour; `sf-ct-txd-*` is the automatic one decided AGAIN for a separate dark-theme background.
     *
     * @param  array<string, mixed>  $settings
     * @return list<string>
     */
    private static function textClasses(string $choice, string $bg, array $settings): array
    {
        $on = static fn (string $hex): string => AppearanceCompiler::prefersDarkText($hex) ? 'dark' : 'light';

        if ($choice !== 'auto') {
            return ['sf-ct-ink', 'sf-ct-tx-'.$choice];
        }

        // no background = nothing to decide; a custom background without a usable hex printed none
        if ($bg === self::NONE) {
            return [];
        }

        $classes = ['sf-ct-ink', 'sf-ct-tx-'.($bg === self::CUSTOM ? $on($settings['bg_custom']) : 'p-'.str_replace('_', '-', $bg))];
        AppearanceSettings::isHex($settings['bg_dark'] ?? null) && $classes[] = 'sf-ct-txd-'.$on($settings['bg_dark']);

        return $classes;
    }

    /**
     * DES-CONT.1: a container with a background or a line at the page's first or last place takes the main area's padding (and the footer's margin) away, per device: a container hidden on a device is not
     * the first or last one there. `$items` are what is PRINTED, in order; a container among them has `type` = container and its `settings`.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array{0: string, 1: array<string, int>} the classes of <main> (each with its leading space) and, by device `d`|`m`, the index of an item that must lose its top margin there
     */
    public static function edges(array $items, bool $top = true): array
    {
        $main = '';
        $first = [];

        foreach (['d' => 'desktop', 'm' => 'phone'] as $short => $device) {
            $shown = array_filter($items, static fn (array $item): bool => ($item['type'] ?? null) !== self::TYPE || ($item['settings'][$device] ?? true) !== false);

            if ($shown === []) {
                continue;
            }

            $has = static function (array $item, string $line): bool {
                if (($item['type'] ?? null) !== self::TYPE) {
                    return false;
                }

                $classes = explode(' ', self::classes($item['settings'] ?? []));

                return in_array('sf-ct-has-bg', $classes, true) || in_array($line, $classes, true);
            };

            if ($top && $has(reset($shown), 'sf-ct-lt')) {
                $main .= ' sf-flush-t-'.$short;
                array_key_first($shown) > 0 && $first[$short] = array_key_first($shown);
            }

            $has(end($shown), 'sf-ct-lb') && $main .= ' sf-flush-b-'.$short;
        }

        return [$main, $first];
    }

    /** @param array<string, mixed> $item */
    private static function isContainer(array $item): bool
    {
        return ($item['type'] ?? null) === self::TYPE;
    }

    /**
     * DES-CONT.2: containers touch what is next to them. Marks (`sf-hp-flush-d` | `-m`, per device) every printed item that must NOT have the page's gap above it: a container, what follows a container, and
     * inside a container a spacer and what follows it. A component's own «spacing above» (`sf-hp-mt-N`) stays. A container hidden on a device does not count there. A list without any of these is unchanged.
     *
     * @param  list<array<string, mixed>>  $items  what is PRINTED, in order
     * @return list<array<string, mixed>>
     */
    public static function gaps(array $items, bool $inContainer = false): array
    {
        $items = array_values($items);

        foreach ($items as $i => $item) {
            self::isContainer($item) && $items[$i]['children'] = self::gaps($item['children'] ?? [], true);
        }

        $spacer = static fn (array $item): bool => $inContainer && ($item['type'] ?? null) === SpacerBlock::TYPE;

        foreach (['d' => 'desktop', 'm' => 'phone'] as $short => $device) {
            $previous = null;

            foreach ($items as $i => $item) {
                if (self::isContainer($item) && ($item['settings'][$device] ?? true) === false) {
                    continue;
                }

                // the first element has no gap anyway; `$previous === null` = everything before it is hidden on this device
                if ($i > 0 && ! str_contains((string) $item['class'], ' sf-hp-mt-')
                    && ($previous === null || self::isContainer($item) || self::isContainer($previous) || $spacer($item) || $spacer($previous))) {
                    $items[$i]['class'] .= ' sf-hp-flush-'.$short;
                }

                $previous = $item;
            }
        }

        return $items;
    }

    /**
     * DES-CONT.2: is a chosen «Тъмен» / «Светъл» text hard to read (below 4.5:1) on a custom or theme background? A hint of the panel only; the light theme's colours.
     *
     * @param  array<string, string>  $theme  token => `#rrggbb`, as they are now
     */
    public static function lowContrast(mixed $text, mixed $bg, mixed $custom, array $theme): bool
    {
        $ink = match ($text) {
            'light' => self::LIGHT_INK,
            // the theme's text colour is what «dark» means (its default is the stylesheet's own dark ink)
            'dark' => $theme['text'] ?? null,
            default => null,
        };
        $ground = $bg === self::CUSTOM ? $custom : (in_array($bg, self::PALETTE, true) ? ($theme[$bg] ?? null) : null);

        return AppearanceSettings::isHex($ink) && AppearanceSettings::isHex($ground) && AppearanceCompiler::contrastRatio($ink, $ground) < 4.5;
    }

    private static function colorClass(string $kind, string $choice, mixed $custom): ?string
    {
        if ($choice === self::NONE) {
            return null;
        }

        if ($choice === self::CUSTOM) {
            return AppearanceSettings::isHex($custom) ? "sf-ct-{$kind}-".self::slug($custom) : null;
        }

        return "sf-ct-{$kind}-p-".str_replace('_', '-', $choice);
    }

    private static function slug(string $hex): string
    {
        return strtolower(substr($hex, 1));
    }
}
