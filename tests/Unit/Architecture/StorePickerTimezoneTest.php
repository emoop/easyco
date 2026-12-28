<?php

namespace Tests\Unit\Architecture;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * VAL-4e (validation-architecture.md §3.1, «Date and time typed by a person»): every Filament picker that edits a STORE date-time is pinned with `->timezone(StoreDateTime::pickerTimezone())`, so it converts nothing: its state is the
 * store's wall clock as text, filled with `StoreDateTime::toStoreText()` and read back by `StoreDateTime::parse()` / `tryParse()` (VAL-1, App\Support\StoreDateTime's class docblock). A picker left on Filament's own conversion shows and
 * stores a different hour as soon as the panel's display zone and the store's zone are not the same thing (the refund's «paid_out_at» was the last one).
 *
 * A pure DATE field (`DatePicker`, no time) is classified below with its reason; a time-only picker has none yet and must be classified when it comes. The scanner is tested on its own.
 */
class StorePickerTimezoneTest extends TestCase
{
    /** file => where its pinned pickers' text is READ BACK (a file that holds StoreDateTime::parse() / tryParse()). */
    private const READ_BACK = [
        'app/Filament/Design/Zones/TopbarZone.php' => 'app/Filament/Design/Zones/TopbarZone.php', // the banner's start and end, in its own validation
        'app/Filament/Resources/OrderResource.php' => 'app/Filament/Resources/OrderResource.php', // the refund's paid-out time, in its own action
        'app/Filament/Resources/PriceListResource.php' => 'app/Services/PriceListWriter.php', // valid_from / valid_until
        'app/Filament/Resources/PromotionResource.php' => 'app/Services/PromotionWriter.php', // valid_from / valid_until
    ];

    /** file => the date-only pickers it may hold (their number), and why none of them shifts a time zone. */
    private const PURE_DATE = [
        // the journal's from / until day filter: a plain day, no time part
        'app/Filament/Pages/ActivityLogJournal.php' => 2,
        // a calendar day typed by the merchant, compared as text with the store's today / the placement day: no time, no conversion
        'app/Filament/Resources/OrderResource/PaymentReceiptDialog.php' => 1,
        // the day a return was announced for: «a calendar day, no time, no timezone» (§7.2.6)
        'app/Filament/Resources/OrderResource/RefundDialog.php' => 1,
    ];

    public function test_every_store_date_time_picker_is_pinned_filled_and_read_back_through_store_date_time(): void
    {
        $dateTime = [];
        $dates = [];

        foreach ($this->sources() as $path => $source) {
            foreach (self::pickers($source) as $picker) {
                if ($picker['kind'] === 'DateTimePicker') {
                    $dateTime[$path][] = $picker;
                } else {
                    $dates[$path][] = $picker;
                }
            }
        }

        $this->assertNotEmpty($dateTime, 'no date-time picker was found: the scanner is broken');

        foreach ($dateTime as $path => $pickers) {
            foreach ($pickers as $picker) {
                $this->assertTrue($picker['pinned'], "$path:{$picker['line']}: DateTimePicker::make('{$picker['name']}') is not pinned with ->timezone(StoreDateTime::pickerTimezone())");
            }

            $this->assertStringContainsString('StoreDateTime::toStoreText(', file_get_contents(base_path($path)), "$path: its date-time pickers are filled with StoreDateTime::toStoreText()");
        }

        $this->assertSame(array_keys(self::READ_BACK), array_keys($dateTime), 'a date-time picker is new or gone: classify its read-back in READ_BACK');

        foreach (self::READ_BACK as $picker => $reader) {
            $source = (string) file_get_contents(base_path($reader));
            $this->assertTrue(str_contains($source, 'StoreDateTime::parse(') || str_contains($source, 'StoreDateTime::tryParse('), "$picker: its text is read back by StoreDateTime::parse() in $reader");
        }

        $found = array_map('count', $dates);
        ksort($found);
        $this->assertSame(self::PURE_DATE, $found, 'a date-only (or time-only) picker is new or gone: classify it in PURE_DATE with its reason (no time zone shift), or pin it like a date-time picker');
    }

    // ---- the scanner ----

    public function test_the_scanner_tells_a_pinned_picker_from_an_unpinned_one(): void
    {
        $source = <<<'PHP'
        <?php
        $form = [
            DateTimePicker::make('starts_at')->timezone(StoreDateTime::pickerTimezone())->label('a')->seconds(false),
            DateTimePicker::make('ends_at')
                ->label('b')
                ->timezone(
                    StoreDateTime::pickerTimezone()
                ),
            DateTimePicker::make('paid_out_at')->label('c')->seconds(false),
            \Filament\Forms\Components\DateTimePicker::make('qualified')->timezone('Europe/Sofia'),
            DateTimePicker::make('pinned_last')->label('d')->timezone(StoreDateTime::pickerTimezone()),
        ];
        PHP;

        $this->assertSame([
            ['kind' => 'DateTimePicker', 'name' => 'starts_at', 'line' => 3, 'pinned' => true],
            ['kind' => 'DateTimePicker', 'name' => 'ends_at', 'line' => 4, 'pinned' => true],
            ['kind' => 'DateTimePicker', 'name' => 'paid_out_at', 'line' => 9, 'pinned' => false],
            ['kind' => 'DateTimePicker', 'name' => 'qualified', 'line' => 10, 'pinned' => false],
            ['kind' => 'DateTimePicker', 'name' => 'pinned_last', 'line' => 11, 'pinned' => true],
        ], self::pickers($source), 'a pin later in the array is never credited to an earlier picker; a fixed zone is not the pin');
    }

    public function test_the_scanner_sees_date_only_and_time_only_pickers_and_skips_comments_and_imports(): void
    {
        $source = <<<'PHP'
        <?php
        use Filament\Forms\Components\DateTimePicker;
        use Filament\Forms\Components\DatePicker;
        // DateTimePicker::make('in_a_comment')
        /** DatePicker::make('in_a_docblock') */
        $a = DatePicker::make('from')->native(false);
        $b = TimePicker::make('at');
        $c = $x->datePicker('not_a_picker');
        PHP;

        $this->assertSame([
            ['kind' => 'DatePicker', 'name' => 'from', 'line' => 6, 'pinned' => false],
            ['kind' => 'TimePicker', 'name' => 'at', 'line' => 7, 'pinned' => false],
        ], self::pickers($source));
    }

    /** @return list<array{kind: string, name: string, line: int, pinned: bool}> */
    private static function pickers(string $source): array
    {
        $tokens = array_values(array_filter(
            token_get_all($source),
            static fn ($t): bool => ! is_array($t) || ! in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
        ));
        $text = static fn ($t): string => is_array($t) ? $t[1] : $t;
        $line = static fn ($t, int $fallback): int => is_array($t) ? $t[2] : $fallback;
        $found = [];

        foreach ($tokens as $i => $token) {
            if (! is_array($token) || preg_match('/(?:^|\\\\)(DateTimePicker|DatePicker|TimePicker)$/', $token[1], $kind) !== 1
                || $text($tokens[$i + 1] ?? '') !== '::' || $text($tokens[$i + 2] ?? '') !== 'make') {
                continue;
            }

            // the chain: from the make( to the `,` / `;` / closing bracket that ends it at the same depth
            $chain = '';
            $depth = 0;

            for ($j = $i + 3; $j < count($tokens); $j++) {
                $t = $text($tokens[$j]);

                if (in_array($t, ['(', '[', '{'], true)) {
                    $depth++;
                } elseif (in_array($t, [')', ']', '}'], true)) {
                    $depth--;
                }

                if ($depth < 0 || ($depth === 0 && in_array($t, [',', ';'], true))) {
                    break;
                }

                $chain .= $t;
            }

            preg_match("/^\\(\\s*['\"]([^'\"]+)['\"]/", $chain, $name);

            $found[] = [
                'kind' => $kind[1],
                'name' => $name[1] ?? '?',
                'line' => $line($token, 0),
                'pinned' => str_contains($chain, '->timezone(StoreDateTime::pickerTimezone())'),
            ];
        }

        return $found;
    }

    /** @return array<string, string> relative path => source of every PHP file in app/ */
    private function sources(): array
    {
        $sources = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('app'), FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php') {
                $sources[str_replace('\\', '/', substr($file->getPathname(), strlen(base_path()) + 1))] = (string) file_get_contents($file->getPathname());
            }
        }

        $this->assertGreaterThan(500, count($sources), 'the scan found almost no file: the scanner is broken');
        ksort($sources);

        return $sources;
    }
}
