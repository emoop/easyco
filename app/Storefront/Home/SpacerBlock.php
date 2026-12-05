<?php

namespace App\Storefront\Home;

/**
 * DES-CONT.2: «Разделител» — empty space of a chosen height and nothing else: no line, no colour, no text. Used by «Начална» (a section, also inside a container) and «Под галерията» (a slot, the same). Both
 * heights are CLOSED lists and reach the page as classes of storefront.css. Pure: no query, no setting.
 */
final class SpacerBlock
{
    public const TYPE = 'spacer';

    /** px on the closed list. */
    public const HEIGHTS = ['8', '16', '24', '32', '48', '64', '96', '128'];

    public const DEFAULT_HEIGHT = '32';

    /** «Като на компютър». */
    public const SAME = 'same';

    /** @return array<string, array<string, mixed>> the spacer's own settings */
    public static function schema(): array
    {
        return [
            'height' => ['kind' => 'enum', 'options' => self::HEIGHTS, 'default' => self::DEFAULT_HEIGHT, 'options_prefix' => 'design.spacer.options.'],
            'height_phone' => ['kind' => 'enum', 'options' => [self::SAME, ...self::HEIGHTS], 'default' => self::SAME, 'options_prefix' => 'design.spacer.options.'],
        ];
    }

    /** The spacer's classes (a value outside its list is its default). @param array<string, mixed> $settings */
    public static function classes(array $settings): string
    {
        $height = in_array($settings['height'] ?? null, self::HEIGHTS, true) ? $settings['height'] : self::DEFAULT_HEIGHT;
        $phone = in_array($settings['height_phone'] ?? null, self::HEIGHTS, true) ? ' sf-spacer-m-'.$settings['height_phone'] : '';

        return 'sf-spacer sf-spacer-h-'.$height.$phone;
    }
}
