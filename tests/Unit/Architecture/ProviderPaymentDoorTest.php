<?php

namespace Tests\Unit\Architecture;

use PhpToken;
use Tests\TestCase;

/**
 * PAY-3 (validation-architecture.md §6): «paid through a provider» has one door. In app/, routes/, config/ and every package's src/, only
 * App\Services\ProviderPaymentRecorder calls Payment::capture() or PaymentSession::markPaid(). The two names are used by nothing else, so a
 * call is found by its name; a new method called `capture` elsewhere fails here until somebody looks at it.
 */
class ProviderPaymentDoorTest extends TestCase
{
    use ValueDoorSources;

    public function test_only_the_recorder_records_money_from_a_provider(): void
    {
        $this->assertSame(['app/Services/ProviderPaymentRecorder.php' => 2], $this->doorHits(self::calls(...)));
    }

    public function test_the_scanner_finds_the_calls_and_nothing_else(): void
    {
        $this->assertCount(4, self::calls('<?php $payment->capture($a); $this->payment?->capture($a); $x -> markPaid(); $f = $payment->capture(...);'));
        $this->assertSame([], self::calls("<?php // \$payment->capture()\nfunction capture() {} \$x->capturedAt(); \$x->capture; 'markPaid()'; \$r->markPaidOut(); capture();"));
        $this->assertSame([['line' => 2, 'what' => 'markPaid()']], self::calls("<?php\n\$session->markPaid();"));
    }

    /** @return list<array{line: int, what: string}> */
    private static function calls(string $source): array
    {
        $tokens = array_values(array_filter(PhpToken::tokenize($source), static fn (PhpToken $t): bool => ! $t->isIgnorable()));
        $hits = [];

        foreach ($tokens as $i => $token) {
            if ($token->is(T_STRING) && in_array($token->text, ['capture', 'markPaid'], true)
                && ($tokens[$i - 1] ?? null)?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON]) && ($tokens[$i + 1] ?? null)?->text === '(') {
                $hits[] = ['line' => $token->line, 'what' => $token->text.'()'];
            }
        }

        return $hits;
    }
}
