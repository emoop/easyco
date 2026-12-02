<?php

namespace App\Filament\Support;

use DateTimeImmutable;
use DateTimeInterface;
use Filament\Support\Facades\FilamentTimezone;

/**
 * ORD-UI-2b: the ONE date format of the admin order page: «01.12.2026 17:25», a day alone «01.12.2026».
 * An instant (stored in UTC) is shown in the store's timezone; a calendar day (a string with no time of day in it, a received day, a terms version) is
 * only re-written, never moved between zones. Display only: nothing stored is changed.
 */
final class OrderPageDate
{
    public const DATE_TIME = 'd.m.Y H:i';

    public const DATE = 'd.m.Y';

    public static function dateTime(?DateTimeInterface $instant): ?string
    {
        return self::format($instant, self::DATE_TIME);
    }

    public static function date(?DateTimeInterface $instant): ?string
    {
        return self::format($instant, self::DATE);
    }

    /**
     * A stored string that reads as a date («2026-11-24», «2026-11-24 15:01») in the page's format; any other text (a revision «p3r2», a merchant's own
     * word, an impossible date) exactly as stored.
     */
    public static function fromText(string $text): string
    {
        foreach (['!Y-m-d' => self::DATE, '!Y-m-d H:i' => self::DATE_TIME, '!Y-m-d H:i:s' => self::DATE_TIME] as $pattern => $shown) {
            $parsed = DateTimeImmutable::createFromFormat($pattern, $text);

            if ($parsed !== false && $parsed->format(ltrim($pattern, '!')) === $text) {
                return $parsed->format($shown);
            }
        }

        return $text;
    }

    private static function format(?DateTimeInterface $instant, string $format): ?string
    {
        return $instant === null ? null : DateTimeImmutable::createFromInterface($instant)->setTimezone(new \DateTimeZone((string) FilamentTimezone::get()))->format($format);
    }
}
