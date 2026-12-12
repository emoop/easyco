<?php

namespace App\Support;

use App\Settings\StoreTimezone;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;

/**
 * VAL-1 (VAL-0 #3): THE ONE READER of a date-time that a merchant typed or a client sent. Before it, each writer read the text its own way:
 * the campaign writer read the picker's text in the store zone AFTER Filament's picker had already turned it into UTC (a double
 * conversion: 10:00 in Sofia stored as 04:00 UTC in summer), the promo-code API read text without an offset as UTC, and the top-bar banner's
 * picker showed a stored 10:00 as 13:00.
 *
 * The rule, everywhere:
 *  - text WITHOUT an offset ("2027-07-01 10:00", "2027-07-01T10:00:00") is the STORE'S wall clock (StoreTimezone, the `site.timezone`
 *    setting), summer and winter time included;
 *  - ISO 8601 text WITH an offset ("…T10:00:00+02:00", "…Z") keeps its offset;
 *  - anything else — relative words ("tomorrow"), impossible dates (2027-02-30) — is refused.
 * parse() answers the UTC instant the database stores.
 *
 * THE FORMS: a date-time picker's state is the store's wall clock as text, and the picker must NOT convert it — Filament's DateTimePicker
 * converts between the panel's display zone (ApplyStoreTimezone sets it to the store zone) and the app zone on fill and on submit, which is
 * exactly the second conversion. So every such picker is pinned with ->timezone(StoreDateTime::pickerTimezone()), filled with
 * toStoreText(), and its text is read back here.
 *
 * tests/Unit/Architecture/StoreDateTimeParsingTest.php keeps request and form dates in app/Http and app/Services/*Writer.php on this class.
 */
final class StoreDateTime
{
    /** The last instant a MySQL TIMESTAMP column holds. */
    public const TIMESTAMP_MAX_UTC = '2038-01-19 03:14:07';

    private const PATTERN = '/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::(\d{2})(?:\.\d{1,6})?)?)?(Z|[+-]\d{2}:?\d{2})?$/';

    /**
     * @return DateTimeImmutable the instant, in UTC
     *
     * @throws InvalidArgumentException text that is not a date (and time) in one of the forms above
     */
    public static function parse(string $text): DateTimeImmutable
    {
        $text = trim($text);

        if (preg_match(self::PATTERN, $text, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])
            || (int) ($m[4] ?? 0) > 23 || (int) ($m[5] ?? 0) > 59 || (int) (($m[6] ?? '') === '' ? 0 : $m[6]) > 59) {
            throw new InvalidArgumentException('Not a date: "'.mb_substr($text, 0, 40).'".');
        }

        $hasOffset = ($m[7] ?? '') !== '';

        // With an offset in the text PHP takes the text's own offset and ignores the zone given here.
        $instant = new DateTimeImmutable($text, $hasOffset ? new DateTimeZone('UTC') : app(StoreTimezone::class)->zone());

        return $instant->setTimezone(new DateTimeZone('UTC'));
    }

    /** parse(), or null for blank text or text that is not a date. */
    public static function tryParse(mixed $text): ?DateTimeImmutable
    {
        if (! is_string($text) || trim($text) === '') {
            return null;
        }

        try {
            return self::parse($text);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /** Does the instant fit a MySQL TIMESTAMP column (1970-01-01 00:00:01 to 2038-01-19 03:14:07 UTC)? */
    public static function fitsTimestamp(DateTimeImmutable $instant): bool
    {
        $timestamp = $instant->getTimestamp();

        return $timestamp >= 1 && $timestamp <= (new DateTimeImmutable(self::TIMESTAMP_MAX_UTC, new DateTimeZone('UTC')))->getTimestamp();
    }

    /** An instant as the store's wall-clock text ('Y-m-d H:i:s'), for a form; null stays null. */
    public static function toStoreText(?DateTimeInterface $instant): ?string
    {
        return $instant === null
            ? null
            : DateTimeImmutable::createFromInterface($instant)->setTimezone(app(StoreTimezone::class)->zone())->format('Y-m-d H:i:s');
    }

    /**
     * VAL-1.1: an instant as a person reads it in a RECORD that outlives the setting — the store's wall clock with the zone named,
     * «01.01.2031 12:00 (Europe/Sofia)» — so the text stays unambiguous if the store's zone changes later. The one form for dates in
     * the activity log (PromotionWriter's audit). The database keeps UTC; null stays null.
     */
    public static function toLabelledStoreText(?DateTimeInterface $instant): ?string
    {
        if ($instant === null) {
            return null;
        }

        $zone = app(StoreTimezone::class)->zone();

        return DateTimeImmutable::createFromInterface($instant)->setTimezone($zone)->format('d.m.Y H:i').' ('.$zone->getName().')';
    }

    /**
     * The zone to pin every store date-time picker to: the app's own (UTC), the zone Filament converts FROM, so the picker converts
     * nothing — its state is already the store's wall clock (see the class docblock).
     */
    public static function pickerTimezone(): string
    {
        return (string) config('app.timezone');
    }
}
