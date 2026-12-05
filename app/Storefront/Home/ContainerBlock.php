<?php

namespace App\Storefront\Home;

use App\Settings\AppearanceSettings;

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

    public const PAD_Y = ['0', 's', 'm', 'l'];

    /** `default` = the page's own side padding; the numbers are % of the container's width. */
    public const PAD_X = ['default', '0', '2', '4', '6', '8'];

    public const LINE_SIZES = ['1', '2', '3', '4'];

    public const ALIGNS = ['start', 'center', 'end'];

    /** The most custom-colour rules the stylesheet takes. */
    public const MAX_RULES = 96;

    /** One rule of the token stylesheet, the whole of it: nothing else can be written. */
    private const RULE = '/^(?:\.sf-ct-(bg|ltc|lbc)-([0-9a-f]{6})\{--sf-ct-\1:#\2\}|html\[data-theme=\'dark\'\] \.sf-ct-bgd-([0-9a-f]{6})\{--sf-ct-bg:#\3\})$/';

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
            'pad_y' => $enum(self::PAD_Y, '0', 'pad_y'),
            'pad_x' => $enum(self::PAD_X, 'default', 'pad_x'),
        ] + $line('top') + $line('bottom') + [
            'align' => $enum(self::ALIGNS, 'start', 'align'),
            'desktop' => ['kind' => 'bool', 'default' => true],
            'phone' => ['kind' => 'bool', 'default' => true],
        ];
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
        $padY = $pick('pad_y', self::PAD_Y, '0');

        if ($bg !== null) {
            $classes[] = 'sf-ct-has-bg';
            $classes[] = $bg;
            AppearanceSettings::isHex($settings['bg_dark'] ?? null) && $classes[] = 'sf-ct-bgd-'.self::slug($settings['bg_dark']);
            // content never touches the edge of a coloured box
            $padY === '0' && $padY = 's';
        }

        $classes[] = 'sf-ct-py-'.$padY;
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
     * @return list<string>
     */
    public static function rules(array $containers): array
    {
        $rules = [];

        foreach ($containers as $settings) {
            foreach (explode(' ', self::classes($settings)) as $class) {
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

        return array_slice($rules, 0, self::MAX_RULES);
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
