<?php

namespace App\Filament\Design;

use App\Settings\Contracts\SiteSettingsRepository;
use App\Storefront\Appearance\AppearanceCompiler;
use App\Storefront\Header\AppearanceRecompiler;
use App\Storefront\Home\ContainerBlock;
use Filament\Forms\Components\ColorPicker;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;

/**
 * DES-CONT: the settings fields of «Контейнер», the same in «Начална» and «Под галерията» (inside a Group whose state path holds the settings). A custom colour's picker shows only when «Свой цвят» is chosen,
 * a line's own fields only when the line is on. The rules are ContainerBlock's and the zone's validator's.
 */
final class ContainerFields
{
    /** @return list<Component> */
    public static function make(): array
    {
        $out = [];

        foreach (ContainerBlock::schema() as $name => $field) {
            $label = 'design.container.settings.'.$name;
            $control = $field['kind'] === 'color' ? ColorPicker::make($name)->label((string) __($label))->hex() : FieldForms::make($name, $field + ['label' => $label]);

            // what another field's visibility depends on is live
            in_array($name, ['bg', 'bg_custom', 'text_color', 'line_top', 'line_top_color', 'line_bottom', 'line_bottom_color'], true) && $control->live();

            $visible = match (true) {
                $name === 'bg_custom' => static fn (Get $get): bool => $get('bg') === ContainerBlock::CUSTOM,
                $name === 'bg_dark' => static fn (Get $get): bool => ($get('bg') ?? ContainerBlock::NONE) !== ContainerBlock::NONE,
                preg_match('/^line_(top|bottom)_(size|color)$/', $name, $m) === 1 => static fn (Get $get): bool => (bool) $get('line_'.$m[1]),
                preg_match('/^line_(top|bottom)_custom$/', $name, $m) === 1 => static fn (Get $get): bool => (bool) $get('line_'.$m[1]) && $get('line_'.$m[1].'_color') === ContainerBlock::CUSTOM,
                default => null,
            };
            $visible === null || $control->visible($visible);

            // DES-CONT.2: only a hint, saving is allowed
            $name === 'text_color' && $control->helperText(static fn (Get $get): ?string => ContainerBlock::lowContrast($get('text_color'), $get('bg'), $get('bg_custom'), self::themeColors()) ? (string) __('design.container.contrast_hint') : null);
            $out[] = $control;
        }

        return $out;
    }

    /** The shop's colours as they are now. @return array<string, string> */
    private static function themeColors(): array
    {
        return app(AppearanceCompiler::class)->themeColors(AppearanceRecompiler::overrides(app(SiteSettingsRepository::class)));
    }

    /** The panel's values put back as stored ones (never validates): only the fields the panel gave; a switch as a bool, an empty colour as none. @param array<string, mixed> $in @return array<string, mixed> */
    public static function settings(array $in): array
    {
        $out = [];

        foreach (array_intersect_key(ContainerBlock::schema(), $in) as $name => $field) {
            $out[$name] = match ($field['kind']) {
                'bool' => (bool) $in[$name],
                'color' => ($in[$name] ?? '') === '' ? null : $in[$name],
                default => $in[$name] ?? $field['default'],
            };
        }

        return $out;
    }
}
