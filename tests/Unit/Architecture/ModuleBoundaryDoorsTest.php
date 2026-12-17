<?php

namespace Tests\Unit\Architecture;

use App\Support\Scan\PackageSourceScanner;
use PHPUnit\Framework\TestCase;
use PhpToken;

/**
 * SEC-5d: the module boundary's doors, read off PHP's tokenizer.
 *
 *  1. ShipmentService::create() never sends a module's draft as it came: the draft is verified (ShipmentDraftVerifier) BEFORE the attempt row is opened and BEFORE the courier call,
 *     and the request that is sent is the verified one (the draft's own `toRequest()` is not called there).
 *  2. THE rule for a tracking number lives in EasyCo\Shipping\Carrier\TrackingNumber only: no other file of app/, routes/, database/ or a package's src/ writes the pattern or a length
 *     (40, 64, 100, 128) on a line that talks about a tracking number.
 *  3. Module code paths do not reach SiteSettingsRepository: the Modules package, the module fixtures and the module doors of app/Modules name it nowhere except the three core doors
 *     that are pinned (the switch, the licence store, the hints). The module API document does not list it, and no listed class has a public method that takes or returns it.
 *  4. A module's panel is printed only after the panel profile of the core's sanitiser.
 *
 * LIMITS (what a token scan cannot tell): it reads names, not behaviour. A module is PHP running in the shop's process: it can still call `app(SiteSettingsRepository::class)` through the
 * container, use the DB facade, or build a class name from pieces; the scan sees none of that. The fence is the API (ModuleSettings and SiteSettingsReader are the only settings objects the
 * document gives a module), the contract and this test for the code of this repository: it does not sandbox code of a package installed from outside. A tracking-number length written as a
 * computed value, or on a line that does not say «tracking», is not found. The order of calls in (1) is the order of the tokens in the method, not a proof of the order of execution.
 */
class ModuleBoundaryDoorsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = dirname(__DIR__, 3);
    }

    private function read(string $relative): string
    {
        return (string) file_get_contents($this->root.'/'.$relative);
    }

    /** @return list<PhpToken> the tokens of one method body (from its name to the closing brace) */
    private function methodTokens(string $source, string $method): array
    {
        $tokens = PackageSourceScanner::significant($source);

        foreach ($tokens as $i => $token) {
            if ($token->is(T_FUNCTION) && ($tokens[$i + 1]->text ?? '') === $method) {
                $depth = 0;
                $started = false;
                $body = [];

                for ($j = $i; $j < count($tokens); $j++) {
                    $body[] = $tokens[$j];

                    if ($tokens[$j]->text === '{') {
                        $depth++;
                        $started = true;
                    } elseif ($tokens[$j]->text === '}') {
                        $depth--;

                        if ($started && $depth === 0) {
                            return $body;
                        }
                    }
                }
            }
        }

        $this->fail('The method '.$method.' was not found.');
    }

    /** @param list<PhpToken> $tokens @return list<int> the positions where the member `->name(` is called */
    private function calls(array $tokens, string $name): array
    {
        $found = [];

        foreach ($tokens as $i => $token) {
            if (in_array($token->text, ['->', '?->', '::'], true) && ($tokens[$i + 1]->text ?? '') === $name && ($tokens[$i + 2]->text ?? '') === '(') {
                $found[] = $i;
            }
        }

        return $found;
    }

    // ---- 1: the verifier ---------------------------------------------------------------------------------------------------------------------

    public function test_a_module_draft_is_verified_before_a_row_is_written_and_before_the_courier_is_called(): void
    {
        $source = $this->read('app/Shipments/ShipmentService.php');
        $body = $this->methodTokens($source, 'attemptCreate');

        $verify = $this->calls($body, 'verify');
        $open = $this->calls($body, 'openAttempt');
        $send = $this->calls($body, 'create');
        $assemble = $this->calls($body, 'assemble');

        $this->assertNotSame([], $verify, 'attemptCreate() does not call the verifier');
        $this->assertCount(1, $assemble, 'the draft is built in one place');
        $this->assertNotSame([], $open);
        $this->assertNotSame([], $send, 'the courier call was not found: the scanner is broken');
        $this->assertLessThan($open[0], $verify[0], 'the verifier runs before the attempt row is opened');
        $this->assertLessThan($send[array_key_last($send)], $verify[array_key_last($verify)], 'and before the courier is called');
        $this->assertLessThan($verify[0], $assemble[0], 'on the draft the assembler just built');
        $this->assertSame([], $this->calls($body, 'toRequest'), 'the request that is sent is the verified one, not the draft\'s own');
        $this->assertStringContainsString('ShipmentDraftVerifier', $source);
    }

    public function test_attempt_create_is_the_only_door_to_a_gateway_create_in_the_service(): void
    {
        $calls = [];

        foreach (PackageSourceScanner::sources($this->root, ['app']) as $path => $source) {
            $tokens = PackageSourceScanner::significant($source);

            if (str_contains($source, 'ShipmentAssemblers') || str_contains($source, 'ShipmentRequestAssembler')) {
                $count = count($this->calls($tokens, 'assemble'));

                if ($count > 0) {
                    $calls[$path] = $count;
                }
            }
        }

        ksort($calls);
        $this->assertSame(
            ['app/Shipments/ShipmentAssemblers.php' => 2, 'app/Shipments/ShipmentService.php' => 1],
            $calls,
            'a module assembler\'s draft is built in ShipmentAssemblers and used only by ShipmentService. A new caller must go through the verifier too: classify it here',
        );
    }

    // ---- 2: the tracking number rule ----------------------------------------------------------------------------------------------------------

    public function test_no_other_file_writes_a_tracking_number_length_or_pattern(): void
    {
        $hits = [];
        $directories = ['app', 'routes', 'database', 'packages/EasyCo/*/src'];

        foreach (PackageSourceScanner::sources($this->root, $directories) as $path => $source) {
            if ($path === 'packages/EasyCo/Shipping/src/Carrier/TrackingNumber.php') {
                continue;
            }

            $lines = explode("\n", $source);

            foreach (PhpToken::tokenize($source) as $token) {
                $line = $lines[$token->line - 1] ?? '';

                if ($token->is(T_LNUMBER) && in_array((int) $token->text, [40, 64, 100, 128], true) && preg_match('/tracking/i', $line) === 1) {
                    $hits[] = $path.':'.$token->line.': a length on a tracking-number line';
                }

                if ($token->is(T_CONSTANT_ENCAPSED_STRING) && preg_match('/\[A-Za-z0-9-\]\{\d*,\s*\d+\}/', $token->text) === 1 && preg_match('/tracking|waybill|voucher/i', $line.$path) === 1) {
                    $hits[] = $path.':'.$token->line.': a tracking-number pattern';
                }
            }
        }

        $this->assertSame([], $hits, 'the rule for a tracking number is EasyCo\Shipping\Carrier\TrackingNumber (validation-architecture.md §3): call it, do not write the limit again');
    }

    public function test_the_rule_names_the_pattern_and_the_limit_once(): void
    {
        $source = $this->read('packages/EasyCo/Shipping/src/Carrier/TrackingNumber.php');

        $this->assertStringContainsString('MAX_LENGTH = 64', $source, 'the scanner would find nothing in a rule that is gone');
        $this->assertSame(1, preg_match_all('/PATTERN\s*=/', $source));
    }

    public function test_every_place_that_takes_a_tracking_number_calls_the_rule(): void
    {
        foreach ([
            'packages/EasyCo/Shipping/src/Carrier/CreatedShipment.php',
            'packages/EasyCo/Shipping/src/Carrier/ShipmentLabel.php',
            'packages/EasyCo/Shipments/src/Shipment.php',
            'packages/EasyCo/Shipments/src/CreatedParcel.php',
            'app/Services/OrderTrackingRecorder.php',
            'app/Filament/Resources/OrderResource.php',
            'app/Shipments/ShipmentService.php',
        ] as $file) {
            $this->assertStringContainsString('TrackingNumber::', $this->read($file), $file.' takes a tracking number and does not call the rule');
        }
    }

    // ---- 3: the settings fence ------------------------------------------------------------------------------------------------------------------

    public function test_module_code_paths_do_not_name_the_settings_repository(): void
    {
        $allowed = [
            'app/Modules/ModuleHints.php',       // the core's own `modules.hints.*`
            'app/Modules/SiteLicenceStore.php',  // the licence key, written by the core
            'app/Modules/SiteModuleSettings.php', // THE door: ModuleSettings over the repository, fenced by ModuleSettingKey
        ];
        $found = [];

        foreach (PackageSourceScanner::sources($this->root, ['packages/EasyCo/Modules', 'app/Modules', 'tests/Fixtures/Modules']) as $path => $source) {
            foreach (PackageSourceScanner::references($source) as $reference) {
                if (str_ends_with($reference['name'], 'SiteSettingsRepository')) {
                    $found[$path] = true;
                }
            }
        }

        $this->assertSame([], array_values(array_diff(array_keys($found), $allowed)), 'module code reaches the settings repository: use ModuleSettings (own keys) or SiteSettingsReader (read only)');
        $this->assertArrayHasKey('app/Modules/SiteModuleSettings.php', $found, 'the scan found nothing in the door itself: the scanner is broken');
    }

    public function test_the_module_settings_door_uses_the_fence_on_every_method(): void
    {
        foreach (['app/Modules/SiteModuleSettings.php', 'tests/Support/InMemoryModuleSettings.php'] as $file) {
            $source = $this->read($file);

            foreach (['get', 'set', 'forget'] as $method) {
                $body = $this->methodTokens($source, $method);
                $this->assertSame(1, count($this->calls($body, 'of')), $file.'::'.$method.'() does not go through ModuleSettingKey::of()');
            }
        }
    }

    public function test_the_module_api_does_not_list_the_settings_repository_and_lists_the_fenced_doors(): void
    {
        $document = $this->read('packages/EasyCo/documents/module-api.md');
        $list = $this->apiListLines($document);

        $this->assertSame([], array_values(array_filter($list, static fn (string $l): bool => str_contains($l, 'SiteSettingsRepository'))), 'a module is not given the repository');
        $this->assertNotSame([], array_values(array_filter($list, static fn (string $l): bool => str_contains($l, 'SiteSettingsReader'))));
        $this->assertNotSame([], array_values(array_filter($list, static fn (string $l): bool => str_contains($l, 'ModuleSettings::set'))));
    }

    public function test_no_class_the_module_api_lists_exposes_the_repository_in_a_public_signature(): void
    {
        $exposed = [];

        foreach ($this->apiClasses($this->read('packages/EasyCo/documents/module-api.md')) as $class) {
            if (! class_exists($class) && ! interface_exists($class)) {
                continue;
            }

            foreach ((new \ReflectionClass($class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                $types = array_map(static fn (\ReflectionParameter $p): string => (string) $p->getType(), $method->getParameters());
                $types[] = (string) $method->getReturnType();

                if ($method->getName() !== '__construct' && preg_grep('/SiteSettingsRepository/', $types) !== []) {
                    $exposed[] = $class.'::'.$method->getName();
                }
            }
        }

        $this->assertSame([], $exposed);
    }

    // ---- 4: the panel's output ---------------------------------------------------------------------------------------------------------------

    public function test_the_module_panel_is_sanitised_before_it_is_printed(): void
    {
        $body = $this->methodTokens($this->read('app/Shipments/VoucherBlock.php'), 'renderPanel');
        $text = implode(' ', array_map(static fn (PhpToken $t): string => $t->text, $body));

        $this->assertStringContainsString('ModulePanelSanitizer :: clean (', $text);
        $this->assertLessThan(strpos($text, 'render ('), strpos($text, 'ModulePanelSanitizer :: clean ('), 'the sanitiser wraps the rendering', );
    }

    public function test_the_panel_is_given_the_allow_list_not_the_block(): void
    {
        $body = $this->methodTokens($this->read('app/Shipments/VoucherBlock.php'), 'forOrderWithPanel');
        $text = implode(' ', array_map(static fn (PhpToken $t): string => $t->text, $body));

        $this->assertStringContainsString("renderPanel ( \$view , [ 'block' => \$this -> panelData (", $text, 'the module view is given the allow-listed block, never the whole block');
    }

    /** @return list<string> the entries of the document's ```module-api block (the list the module API test reads) */
    private function apiListLines(string $document): array
    {
        $this->assertSame(1, preg_match('/```module-api\R(.*?)```/s', $document, $m), 'the module-api block was not found');

        return array_values(array_filter(array_map('trim', preg_split('/\R/', $m[1]) ?: []), static fn (string $l): bool => $l !== '' && ! str_starts_with($l, '#')));
    }

    /** @return list<class-string> */
    private function apiClasses(string $document): array
    {
        $classes = [];

        foreach ($this->apiListLines($document) as $line) {
            $classes[explode('::', $line)[0]] = true;
        }

        return array_keys($classes);
    }
}
