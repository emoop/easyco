<?php

namespace Tests\Unit\Architecture;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * PAY-2 (validation-architecture.md §3.2): no decision is taken on a payment method's NAME. What a method does is asked from
 * App\Orders\PaymentMethodRules, which reads the descriptor. `'cash_on_delivery'` and `'bank_transfer'` stand as literals only
 * where the methods are declared, in migrations (history, not scanned) and in the footer's icon list.
 */
class PaymentMethodLiteralTest extends TestCase
{
    /** file => how many literals it may hold, and why. */
    private const PINNED = [
        'app/Storefront/Footer/FooterCatalog.php' => 2, // the footer's icon list: which pictures a merchant may show
        'packages/EasyCo/Payment/src/Providers/PaymentServiceProvider.php' => 2, // THE declaration of the two built-in methods
        'resources/views/storefront/footer/payment-icon.blade.php' => 2, // the pictures of that same icon list
    ];

    public function test_a_method_code_is_a_literal_only_where_it_is_pinned(): void
    {
        $found = [];
        $scanned = 0;
        $roots = [base_path('app'), base_path('config'), base_path('routes'), base_path('database/seeders'), base_path('resources/views'), base_path('resources/js'), ...glob(base_path('packages/EasyCo/*/src'))];

        foreach ($roots as $root) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
                if (! in_array($file->getExtension(), ['php', 'js'], true)) {
                    continue;
                }

                $path = str_replace('\\', '/', substr($file->getPathname(), strlen(base_path()) + 1));
                $source = (string) file_get_contents($file->getPathname());
                $scanned++;
                $hits = str_ends_with($path, '.blade.php') || str_ends_with($path, '.js')
                    ? PaymentMethodLiteralScanner::inText($source)
                    : PaymentMethodLiteralScanner::inPhp($source);

                if ($hits !== []) {
                    $found[$path] = count($hits);
                }
            }
        }

        ksort($found);

        $this->assertGreaterThan(500, $scanned, 'the scan found almost no file: the scanner is broken');
        $this->assertSame(self::PINNED, $found, 'a payment method named by its code: ask App\Orders\PaymentMethodRules what the method does');
    }

    public function test_the_scanner_finds_a_whole_literal_and_nothing_else(): void
    {
        $php = <<<'PHP'
<?php
// $m === 'bank_transfer'
/** 'cash_on_delivery' in a docblock */
if ($m === 'bank_transfer') {}
$a = ["cash_on_delivery" => 1];
$b = 'payment.bank_transfer.iban';
$c = 'bank_transfer_unpaid';
$d = 'cash_on_delivery_due';
$e = __('mail.bank_transfer.heading');
PHP;

        $this->assertSame([4, 5], array_column(PaymentMethodLiteralScanner::inPhp($php), 'line'));

        $text = <<<'TEXT'
{{-- 'bank_transfer' --}}
@case('bank_transfer')
// method === 'cash_on_delivery'
/* 'cash_on_delivery'
*/
if (method === `cash_on_delivery`) {}
<p data-x="storefront.partials.bank_transfer">bank_transfer</p>
TEXT;

        $this->assertSame([2, 6], array_column(PaymentMethodLiteralScanner::inText($text), 'line'));
    }
}
