<?php

namespace Tests\Unit\Architecture;

use Tests\TestCase;

/**
 * VAL-4b: a note or a reason that staff type has ONE set of limits, App\Rules\StaffText: the form box takes its length from it and the service that stores the text
 * refuses too (validation-architecture.md §3.1).
 */
final class StaffTextDoorTest extends TestCase
{
    use ValueDoorSources;

    /** A box named like this holds a text staff write. */
    private const TEXT_BOX = '/(^|_)(note|reason|reference)$/';

    /** Boxes whose limit is not written as StaffText:: at the box, pinned with the reason. */
    private const OTHER_OWNERS = [
        'app/Filament/Pages/CustomerPage.php' => ['reason' => 1],                                 // cleanReason(): StaffText::LONG_REASON_MAX
        'app/Filament/Resources/OrderResource/DeliveryChangeDialog.php' => ['override_reason' => 1], // OrderDeliveryChanger::REASON_MAX_LENGTH = StaffText::REASON_MAX
        'app/Filament/Resources/OrderResource/PaymentReceiptDialog.php' => ['bank_reference' => 2, 'reason' => 2], // the recorder's constants: the receipt's 64 and StaffText::REASON_MAX
    ];

    /** The classes that store (or clean) a staff text, and how often each asks StaffText. A change here is a change of who refuses. */
    private const ASKS = [
        'app/Privacy/PrivacyEraser.php' => 1,
        'app/Privacy/SuppressionList.php' => 2,
        'app/Services/DeliveryChange/OrderDeliveryChanger.php' => 2,
        'app/Services/MoneyOnlyRefunder.php' => 1,
        'app/Services/OrderBlockService.php' => 2,
        'app/Services/OrderEditor.php' => 1,
        'app/Services/OrderNoteRecorder.php' => 1,
        'app/Services/OrderStatusChanger.php' => 3,
        'app/Services/PaymentReceiptRecorder.php' => 1,
        'app/Services/RefundStatusChanger.php' => 4,
    ];

    public function test_every_note_and_reason_box_takes_its_limit_from_staff_text(): void
    {
        $found = [];

        foreach ($this->doorSources() as $path => $source) {
            if (! str_starts_with($path, 'app/Filament/')) {
                continue;
            }

            foreach (self::boxesWithoutStaffText($source) as $name) {
                $found[$path][$name] = ($found[$path][$name] ?? 0) + 1;
            }
        }

        ksort($found);
        array_walk($found, static fn (array &$names) => ksort($names));

        $this->assertSame(self::OTHER_OWNERS, $found);
    }

    public function test_the_services_ask_staff_text(): void
    {
        $found = $this->doorHits(static function (string $source): array {
            preg_match_all('/\bStaffText::(note|reason|line|NOTE_MAX|REASON_MAX|LONG_REASON_MAX)\b/', self::withoutComments($source), $matches);

            return array_map(static fn (string $what): array => ['line' => 0, 'what' => $what], $matches[0]);
        });
        $found = array_filter($found, static fn (string $path): bool => ! str_starts_with($path, 'app/Filament/') && $path !== 'app/Rules/StaffText.php', ARRAY_FILTER_USE_KEY);

        $this->assertSame(self::ASKS, $found);
    }

    public function test_the_scanner_finds_a_box_with_its_own_limit_and_only_that(): void
    {
        $code = <<<'PHP'
            <?php
            return [
                Textarea::make('note')->label(__('a.b'))->maxLength(500),
                TextInput::make('refund_reason')->required(fn ($get): bool => $get('x', 1) === [1, 2]),
                Textarea::make('reason')->maxLength(StaffText::REASON_MAX)->rule(new PlainMultilineText),
                TextInput::make('city')->maxLength(100),
                Textarea::make('deduction_reason')->maxLength(255), // StaffText::REASON_MAX in a comment does not count
            ];
            PHP;

        $this->assertSame(['note', 'refund_reason', 'deduction_reason'], self::boxesWithoutStaffText($code));
    }

    /** @return list<string> the names of the text boxes whose chain (up to the next item of the schema) never mentions StaffText */
    private static function boxesWithoutStaffText(string $source): array
    {
        $source = self::withoutComments($source);
        preg_match_all('/\b(?:Textarea|TextInput)::make\(\s*\'([a-z0-9_]+)\'\s*\)/', $source, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $found = [];

        foreach ($matches as $match) {
            [$name, $from] = [$match[1][0], $match[0][1] + strlen($match[0][0])];

            if (preg_match(self::TEXT_BOX, $name) !== 1) {
                continue;
            }

            // the chain ends at the first `,` `;` or closing bracket that is not inside a bracket of its own
            $depth = 0;

            for ($i = $from, $length = strlen($source); $i < $length; $i++) {
                $char = $source[$i];
                $depth += str_contains('([{', $char) ? 1 : (str_contains(')]}', $char) ? -1 : 0);

                if ($depth < 0 || ($depth === 0 && ($char === ',' || $char === ';'))) {
                    break;
                }
            }

            str_contains(substr($source, $from, $i - $from), 'StaffText::') || $found[] = $name;
        }

        return $found;
    }

    private static function withoutComments(string $source): string
    {
        $out = '';

        foreach (\PhpToken::tokenize($source) as $token) {
            $out .= $token->is([T_COMMENT, T_DOC_COMMENT]) ? '' : $token->text;
        }

        return $out;
    }
}
