<?php

namespace Tests\Unit\Architecture;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * PAY-2 (validation-architecture.md §6): App\Orders\PaymentMethodRules is the only reader, in app/, of how a payment method's
 * money arrives. Nothing else names the enum or reads the descriptor's `settlement`.
 */
class PaymentMethodRulesDoorTest extends TestCase
{
    private const DOOR = 'app/Orders/PaymentMethodRules.php';

    public function test_only_the_rules_class_reads_how_the_money_arrives(): void
    {
        $readers = [];
        $scanned = 0;

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('app'), FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $scanned++;

            if (self::reads((string) file_get_contents($file->getPathname()))) {
                $readers[] = str_replace('\\', '/', substr($file->getPathname(), strlen(base_path()) + 1));
            }
        }

        $this->assertGreaterThan(300, $scanned, 'the scan found almost no file: the scanner is broken');
        $this->assertSame([self::DOOR], $readers);
    }

    public function test_the_scanner_finds_both_ways_of_reading_it_and_skips_comments(): void
    {
        $this->assertTrue(self::reads('<?php if ($d->settlement === PaymentSettlement::PROVIDER) {}'));
        $this->assertTrue(self::reads('<?php $registry->find($code)?->settlement?->value;'));
        $this->assertFalse(self::reads("<?php // PaymentSettlement::PROVIDER\n\$order->settlement(); \$town = \$record->settlement;"));
    }

    /** True when the source, comments aside, names the enum or reads `find(...)->settlement`. */
    private static function reads(string $source): bool
    {
        $code = '';

        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE], true)) {
                continue;
            }

            $code .= is_array($token) ? $token[1] : $token;
        }

        return preg_match('/\bPaymentSettlement\b|find\([^;]*?\)\??->settlement\b/', $code) === 1;
    }
}
