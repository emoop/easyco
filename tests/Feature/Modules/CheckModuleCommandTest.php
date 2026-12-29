<?php

namespace Tests\Feature\Modules;

use App\Modules\Check\Finding;
use App\Modules\Check\ModuleChecker;
use App\Modules\Check\PanelViewChecker;
use App\Modules\ModulePanelSanitizer;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * VAL-2e: `php artisan easyco:check-module <path>` (module-api.md §13, validation-architecture.md §6). Two fixture modules under tests/Fixtures/CheckModule: `Clean` passes (exit 0),
 * `Broken` has at least one finding for every rule (exit 1, each one found). The check is STATIC: the broken fixture holds a file that would leave a marker and throw if anything ran it.
 */
class CheckModuleCommandTest extends TestCase
{
    private function fixture(string $name): string
    {
        return dirname(__DIR__, 2).'/Fixtures/CheckModule/'.$name;
    }

    /** @return array{exit: int, json: array<string, mixed>} */
    private function checkJson(string $path): array
    {
        $exit = Artisan::call('easyco:check-module', ['path' => $path, '--json' => true]);
        $json = json_decode(Artisan::output(), true);

        $this->assertIsArray($json, 'the output is one JSON document');

        return ['exit' => $exit, 'json' => $json];
    }

    /** @return list<array{rule: string, severity: string, file: string, line: int, message: string}> */
    private function findings(string $name): array
    {
        return $this->checkJson($this->fixture($name))['json']['findings'];
    }

    // --- the clean module -------------------------------------------------------------------------------------------------------------

    public function test_a_clean_module_passes_with_exit_zero(): void
    {
        $exit = Artisan::call('easyco:check-module', ['path' => $this->fixture('Clean')]);
        $output = Artisan::output();

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('OK: no finding that fails the check', $output);
        $this->assertStringContainsString('Module API of this core: '.config('easyco.module_api'), $output);
        $this->assertStringNotContainsString('FAIL', $output);
    }

    public function test_the_clean_module_reads_as_json_with_no_finding(): void
    {
        ['exit' => $exit, 'json' => $json] = $this->checkJson($this->fixture('Clean'));

        $this->assertSame(0, $exit);
        $this->assertTrue($json['ok']);
        $this->assertSame(0, $json['errors']);
        $this->assertSame([], $json['findings']);
        $this->assertSame(config('easyco.module_api'), $json['module_api']);
        $this->assertSame(4, $json['checked']['php_files']);
        $this->assertSame(2, $json['checked']['views'], 'the panel and the partial it includes');
        $this->assertSame(1, $json['checked']['panel_views']);
    }

    // --- the broken module: one finding per rule ---------------------------------------------------------------------------------------------

    public function test_the_broken_module_fails_and_every_rule_is_found(): void
    {
        ['exit' => $exit, 'json' => $json] = $this->checkJson($this->fixture('Broken'));

        $this->assertSame(1, $exit);
        $this->assertFalse($json['ok']);

        $rules = array_values(array_unique(array_column($json['findings'], 'rule')));
        sort($rules);
        $expected = array_keys(ModuleChecker::RULES);
        sort($expected);

        $this->assertSame($expected, $rules, 'one finding for each rule the checker has');
    }

    public function test_each_finding_says_where_and_which_rule(): void
    {
        $byRule = [];
        foreach ($this->findings('Broken') as $finding) {
            $byRule[$finding['rule']][] = $finding['file'].':'.$finding['line'];
            $this->assertSame('error', $finding['severity']);
            $this->assertNotSame('', $finding['message']);
        }

        $this->assertSame(['src/ApiUse.php:5'], $byRule['api.class']);
        $this->assertSame(['src/ApiUse.php:18', 'src/ApiUse.php:23'], $byRule['api.member']);
        $this->assertSame(['src/Tables.php:12', 'src/Tables.php:22'], $byRule['table.write']);
        $this->assertSame(['src/Tables.php:17'], $byRule['table.read']);
        $this->assertSame(['database/migrations/2026_12_17_000001_alter_orders.php:11', 'src/Tables.php:22'], $byRule['table.schema']);
        $this->assertSame(['resources/views/panel.blade.php:1', 'resources/views/panel.blade.php:2'], $byRule['panel.style']);
        $this->assertSame(['resources/views/panel.blade.php:3', 'resources/views/panel.blade.php:4', 'resources/views/panel.blade.php:6'], $byRule['panel.element']);
        $this->assertSame(['resources/views/panel.blade.php:2', 'resources/views/panel.blade.php:3', 'resources/views/panel.blade.php:3'], $byRule['panel.alpine']);
        $this->assertSame(['resources/views/panel.blade.php:4'], $byRule['panel.handler']);
        $this->assertSame(['resources/views/panel.blade.php:2'], $byRule['panel.class']);
        $this->assertSame(['resources/views/panel.blade.php:4', 'resources/views/panel.blade.php:5'], $byRule['panel.wire']);
        $this->assertSame(['src/Provider.php:15'], $byRule['panel.view-missing']);
        $this->assertSame(['src/Manifest.php:32'], $byRule['manifest.api-range']);
        $this->assertSame(['composer.json:0'], $byRule['composer.type']);
    }

    public function test_the_text_output_lists_each_failure_with_file_and_line_and_ends_with_the_count(): void
    {
        $exit = Artisan::call('easyco:check-module', ['path' => $this->fixture('Broken')]);
        $output = Artisan::output();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('FAIL api.member', $output);
        $this->assertStringContainsString('src/ApiUse.php:18', $output);
        $this->assertStringContainsString('EasyCo\Shipping\Carrier\CourierCredentials::value() is not in the module-api.md list', $output);
        $this->assertMatchesRegularExpression('/FAILED: \d+ finding\(s\) to fix/', $output);
    }

    public function test_an_untyped_receiver_is_found_and_the_finding_says_it_was_inferred(): void
    {
        $inferred = array_values(array_filter($this->findings('Broken'), static fn (array $f): bool => $f['rule'] === 'api.member' && $f['line'] === 23));

        $this->assertCount(1, $inferred);
        $this->assertStringContainsString('Money::decimalValue()', $inferred[0]['message']);
        $this->assertStringContainsString('type the variable', $inferred[0]['message']);
    }

    // --- static only ------------------------------------------------------------------------------------------------------------------------

    public function test_the_check_never_runs_the_module(): void
    {
        $marker = sys_get_temp_dir().DIRECTORY_SEPARATOR.'easyco-check-module-fixture-ran';
        @unlink($marker);

        $this->assertSame(1, Artisan::call('easyco:check-module', ['path' => $this->fixture('Broken')]));

        $this->assertFileDoesNotExist($marker, 'a file of the module was executed');
        $this->assertFalse(class_exists('Tests\Fixtures\CheckModule\Broken\src\Provider', false), 'its classes were not loaded');
        $this->assertFalse(class_exists('Tests\Fixtures\CheckModule\Clean\src\Manifest', false));
        $this->assertStringContainsString('static', Artisan::output());
    }

    // --- a path that is not a folder ---------------------------------------------------------------------------------------------------------

    public function test_a_path_that_is_not_a_folder_is_exit_two_in_both_formats(): void
    {
        $this->assertSame(2, Artisan::call('easyco:check-module', ['path' => $this->fixture('Nope')]));
        $this->assertStringContainsString('is not a folder', Artisan::output());

        $exit = Artisan::call('easyco:check-module', ['path' => $this->fixture('Nope'), '--json' => true]);
        $this->assertSame(2, $exit);
        $this->assertFalse(json_decode(Artisan::output(), true)['ok']);
    }

    // --- rules 4 and 5, from files ------------------------------------------------------------------------------------------------------------

    /** @param array<string, string> $files relative path => content */
    private function module(array $files): string
    {
        $root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'easyco-check-'.bin2hex(random_bytes(4));

        foreach ($files as $path => $content) {
            @mkdir(dirname($root.'/'.$path), 0777, true);
            file_put_contents($root.'/'.$path, $content);
        }

        $this->beforeApplicationDestroyed(static function () use ($root): void {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);

            foreach ($it as $file) {
                $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
            }
            @rmdir($root);
        });

        return $root;
    }

    private function composerJson(string $type = 'easyco-module'): string
    {
        return json_encode(['name' => 'x/y', 'type' => $type, 'autoload' => ['psr-4' => ['Mod\\' => 'src/']], 'extra' => ['easyco-module' => ['code' => 'm', 'manifest' => 'Mod\\Manifest']]]);
    }

    private function manifest(string $returns): string
    {
        return "<?php\nnamespace Mod;\nfinal class Manifest\n{\n    public const RANGE = '~1.5';\n\n    public function requiresModuleApi(): string\n    {\n        return {$returns};\n    }\n}\n";
    }

    /** @return list<string> the rule ids of the errors of a module */
    private function rulesOf(string $root): array
    {
        return array_column(array_filter($this->checkJson($root)['json']['findings'], static fn (array $f): bool => $f['severity'] === 'error'), 'rule');
    }

    public function test_the_range_is_read_from_the_file_a_literal_or_a_constant_of_the_class(): void
    {
        $this->assertSame([], $this->rulesOf($this->module(['composer.json' => $this->composerJson(), 'src/Manifest.php' => $this->manifest("'^1.0'")])));
        $this->assertSame([], $this->rulesOf($this->module(['composer.json' => $this->composerJson(), 'src/Manifest.php' => $this->manifest('self::RANGE')])));
        $this->assertSame([], $this->rulesOf($this->module(['composer.json' => $this->composerJson(), 'src/Manifest.php' => $this->manifest("'1.11'")])), 'an exact version that is this core\'s');
    }

    public function test_a_range_that_does_not_parse_or_does_not_fit_is_a_finding(): void
    {
        $this->assertSame(['manifest.api-range'], $this->rulesOf($this->module(['composer.json' => $this->composerJson(), 'src/Manifest.php' => $this->manifest("'>=1.0'")])), 'not a range of the core\'s small grammar');
        $this->assertSame(['manifest.api-range'], $this->rulesOf($this->module(['composer.json' => $this->composerJson(), 'src/Manifest.php' => $this->manifest("'^2.0'")])));
        $this->assertSame(['manifest.api-range'], $this->rulesOf($this->module(['composer.json' => $this->composerJson(), 'src/Manifest.php' => $this->manifest("'^1.12'")])), 'above this core\'s 1.11');
    }

    public function test_a_range_that_is_not_written_out_cannot_be_read_and_is_a_finding(): void
    {
        $this->assertSame(['manifest.api-range'], $this->rulesOf($this->module(['composer.json' => $this->composerJson(), 'src/Manifest.php' => $this->manifest('$this->range()')])));
        $this->assertSame(['manifest.api-range'], $this->rulesOf($this->module(['composer.json' => $this->composerJson(), 'src/Manifest.php' => "<?php\nnamespace Mod;\nfinal class Manifest\n{\n}\n"])), 'no requiresModuleApi() at all');
    }

    public function test_a_missing_manifest_or_composer_json_is_a_finding_and_the_type_is_checked(): void
    {
        $this->assertSame(['manifest.api-range'], $this->rulesOf($this->module(['composer.json' => $this->composerJson()])), 'the class is named but its file is not there');
        $this->assertSame(['composer.type'], $this->rulesOf($this->module(['readme.md' => 'x'])));
        $this->assertSame(['composer.type'], $this->rulesOf($this->module(['composer.json' => 'not json'])));
        $this->assertSame(['composer.type'], $this->rulesOf($this->module(['composer.json' => $this->composerJson('library'), 'src/Manifest.php' => $this->manifest("'^1.0'")])));
        $this->assertSame(['composer.type', 'manifest.api-range'], $this->rulesOf($this->module(['composer.json' => json_encode(['type' => 'library']), 'src/Manifest.php' => $this->manifest("'^1.0'")])), 'a library with no extra.easyco-module: no manifest class is named either');
    }

    // --- rule 2 on its own --------------------------------------------------------------------------------------------------------------------

    public function test_a_module_may_make_and_write_its_own_tables_and_read_the_core_through_the_list(): void
    {
        $root = $this->module([
            'composer.json' => $this->composerJson(),
            'src/Manifest.php' => $this->manifest("'^1.0'"),
            'src/Repo.php' => "<?php\nnamespace Mod;\nuse Illuminate\\Support\\Facades\\DB;\nfinal class Repo\n{\n    private const TABLE = 'mod_waybills';\n    public function put(): void\n    {\n        DB::table(self::TABLE)->updateOrInsert(['a' => 1], ['b' => 2]);\n        DB::table('mod_other')->where('x', 1)->delete();\n    }\n}\n",
            'database/migrations/2026_01_01_000001_create_mod.php' => "<?php\nuse Illuminate\\Support\\Facades\\Schema;\nreturn new class {\n    public function up(): void { Schema::create('mod_waybills', function (\$t) { \$t->id(); }); Schema::table('mod_waybills', function (\$t) { \$t->string('c')->nullable(); }); }\n    public function down(): void { Schema::dropIfExists('mod_waybills'); }\n};\n",
        ]);

        $this->assertSame([], $this->rulesOf($root));
    }

    public function test_a_core_table_is_found_by_a_constant_a_chain_and_a_schema_call(): void
    {
        $root = $this->module([
            'composer.json' => $this->composerJson(),
            'src/Manifest.php' => $this->manifest("'^1.0'"),
            'src/Repo.php' => "<?php\nnamespace Mod;\nuse Illuminate\\Support\\Facades\\DB;\nuse Illuminate\\Support\\Facades\\Schema;\nfinal class Repo\n{\n    private const TABLE = 'orders';\n    public function put(): void\n    {\n        DB::table(self::TABLE)->insert(['a' => 1]);\n        \$q = DB::table('payments');\n        \$q->delete();\n        Schema::dropIfExists('shipments');\n        Schema::connection('other')->table('orders', fn (\$t) => \$t->string('z'));\n    }\n}\n",
        ]);

        $rules = $this->rulesOf($root);

        $this->assertContains('table.write', $rules);
        $this->assertSame(2, count(array_filter($rules, static fn (string $r): bool => $r === 'table.schema')), 'dropIfExists on shipments, table() on orders through a named connection');
    }

    // --- rule 3 on its own: the panel profile, read as text ----------------------------------------------------------------------------------

    /** @return list<string> "rule:line" of what the panel checker finds in one Blade text */
    private function panel(string $blade): array
    {
        return array_map(static fn (Finding $f): string => $f->rule.':'.$f->line.($f->isError() ? '' : ':note'), (new PanelViewChecker)->checkBlade($blade, 'v.blade.php'));
    }

    public function test_a_panel_that_stays_in_the_kit_has_no_finding(): void
    {
        $blade = <<<'BLADE'
            {{-- a comment may say <button> and style="x" --}}
            @php($weight = 5)
            <div class="ec-panel-grid">
                <label class="ec-label" for="ec-w">W</label>
                <input class="ec-field ec-field--short" type="number" id="ec-w" wire:model.live.debounce.300ms="voucherInput.weight" @selected($weight > 1) @disabled(false)>
                <input type="radio" wire:model="voucherInput.service.kind" @if ($weight) checked @else required @endif>
                <span class="ec-tip" tabindex="0" aria-describedby="ec-x"><span class="ec-tip__text" role="tooltip" id="ec-x">{{ $weight > 1 ? 'a > b' : '<b>' }}</span></span>
                @foreach ([1, 2] as $n) <option value="{{ $n }}">{{ $n }}</option> @endforeach
                <a class="ec-button" href="/x">Go</a>
            </div>
            @php
                $hidden = '<button>';
            @endphp
            BLADE;

        $this->assertSame([], $this->panel($blade));
    }

    public function test_every_thing_the_panel_profile_removes_is_found_with_its_line(): void
    {
        $this->assertSame(['panel.style:1'], $this->panel('<style>a{}</style>'));
        $this->assertSame(['panel.style:1'], $this->panel('<div style="color:red"></div>'));
        $this->assertSame(['panel.element:2'], $this->panel("<div>\n<button>x</button></div>"));
        $this->assertSame(['panel.element:1', 'panel.element:1'], $this->panel('<form action="/"><script>1</script></form>'));
        $this->assertSame(['panel.element:1', 'panel.element:1', 'panel.element:1'], $this->panel('<iframe></iframe><img src="x"><svg></svg>'));
        $this->assertSame(['panel.alpine:1', 'panel.alpine:1', 'panel.alpine:1', 'panel.alpine:1'], $this->panel('<div x-data="{}" x-on:click="a" @click.prevent="b" :class="c"></div>'));
        $this->assertSame(['panel.handler:1'], $this->panel('<div onmouseover="a()"></div>'));
        $this->assertSame(['panel.class:1', 'panel.class:1'], $this->panel('<div class="ec-row mine flex"></div>'));
    }

    public function test_wire_model_is_kept_only_on_voucher_input(): void
    {
        $this->assertSame([], $this->panel('<input wire:model="voucherInput.a_b" wire:model.blur="voucherInput.a.b.c" wire:model.lazy.number="voucherInput.n">'));
        $this->assertSame(['panel.wire:1'], $this->panel('<input wire:model="data.x">'));
        $this->assertSame(['panel.wire:1'], $this->panel('<input wire:model="voucherInput">'));
        $this->assertSame(['panel.wire:1'], $this->panel('<input wire:model="voucherInput.a.b.c.d">'), 'three levels at most, as the sanitiser');
        $this->assertSame(['panel.wire:1'], $this->panel('<input wire:model="voucherInput.a-b">'));
        $this->assertSame(['panel.wire:1', 'panel.wire:1'], $this->panel('<div wire:click="go" wire:poll="5s"></div>'));
        $this->assertSame(['panel.wire:1'], $this->panel('<input wire:model.evil="voucherInput.a">'));
    }

    public function test_what_blade_builds_at_run_time_is_a_note_not_a_failure(): void
    {
        $this->assertSame(['panel.class:1:note'], $this->panel('<div class="ec-row {{ $extra }}"></div>'));
        $this->assertSame(['panel.class:1:note', 'panel.class:1'], $this->panel('<div class="ec-row {{ $extra }} mine"></div>'));
        $this->assertSame(['panel.wire:1:note'], $this->panel('<input wire:model="{{ $bind }}">'));
    }

    public function test_the_checker_asks_the_sanitiser_for_its_lists_not_a_copy(): void
    {
        // the classes of the kit
        foreach (ModulePanelSanitizer::CLASSES as $class) {
            $this->assertSame([], $this->panel('<div class="'.$class.'"></div>'), $class);
        }

        // every element the sanitiser drops is found (style has its own rule)
        $drop = (new \ReflectionClassConstant(ModulePanelSanitizer::class, 'DROP'))->getValue();
        foreach ($drop as $element) {
            $rule = $element === 'style' ? 'panel.style' : 'panel.element';
            $this->assertSame([$rule.':1'], $this->panel('<'.$element.'></'.$element.'>'), $element);
        }
    }

    // --- the document ---------------------------------------------------------------------------------------------------------------------------

    public function test_the_documents_name_every_rule_and_the_command(): void
    {
        $root = dirname(__DIR__, 3);
        $api = (string) file_get_contents($root.'/packages/EasyCo/documents/module-api.md');
        $validation = (string) file_get_contents($root.'/packages/EasyCo/documents/validation-architecture.md');

        $this->assertStringContainsString('easyco:check-module', $api);
        $this->assertStringContainsString('easyco:check-module', $validation);

        foreach (array_keys(ModuleChecker::RULES) as $rule) {
            $this->assertStringContainsString('`'.$rule.'`', $api, $rule.' is not described in module-api.md §13');
        }
    }

    // --- VAL-3.1: a name the list promises under an alias --------------------------------------------------------------------------------------

    /**
     * `App\Services\PhoneParse` is listed (module-api.md) and is a `class_alias` of `EasyCo\Values\PhoneNumber`. A module is held to the list: what it writes under the listed name, and what a
     * listed call hands it, is judged by the list; the target class is not listed (that needs a version bump), so naming it is still a finding.
     *
     * @return list<array{rule: string, line: int, message: string}> the api.* findings of a one-file module
     */
    private function apiFindingsOf(string $body, string $imports = ''): array
    {
        $dir = sys_get_temp_dir().'/easyco-check-alias-'.bin2hex(random_bytes(4));
        mkdir($dir.'/src', 0777, true);
        file_put_contents($dir.'/src/Sample.php', "<?php\nnamespace Vendor\\Mod;\n".$imports."\nfinal class Sample\n{\n".$body."\n}\n");

        try {
            $findings = $this->checkJson($dir)['json']['findings'];
        } finally {
            @unlink($dir.'/src/Sample.php');
            @rmdir($dir.'/src');
            @rmdir($dir);
        }

        return array_values(array_map(
            static fn (array $f): array => ['rule' => $f['rule'], 'line' => $f['line'], 'message' => $f['message']],
            array_filter($findings, static fn (array $f): bool => str_starts_with($f['rule'], 'api.')),
        ));
    }

    public function test_a_module_reading_the_listed_alias_passes(): void
    {
        $found = $this->apiFindingsOf(<<<'PHP'
            public static function viaTheListedCall(string $raw, ?string $country): array
            {
                $parsed = \App\Services\PhoneNumbers::parse($raw, $country);

                return [$parsed?->e164, $parsed?->region, $parsed?->type, $parsed?->isFixedLine];
            }

            public static function viaTheListedName(\App\Services\PhoneParse $phone): array
            {
                return [$phone->e164, $phone->region, $phone->type, $phone->isFixedLine];
            }

            public static function typed(string $raw): ?\App\Services\PhoneParse
            {
                return \App\Services\PhoneNumbers::parse($raw, 'BG');
            }
            PHP);

        $this->assertSame([], $found);
    }

    public function test_a_module_naming_the_target_class_of_the_alias_still_fails(): void
    {
        $found = $this->apiFindingsOf(<<<'PHP'
            public static function direct(\EasyCo\Values\PhoneNumber $phone): string
            {
                return $phone->e164;
            }
            PHP);

        $rules = array_column($found, 'rule');
        $this->assertContains('api.class', $rules, 'the class is named under a name the list does not know');
        $this->assertContains('api.member', $rules);
        $this->assertStringContainsString('EasyCo\\Values\\PhoneNumber', implode("\n", array_column($found, 'message')), 'the finding keeps the name the module wrote');
    }

    public function test_the_alias_does_not_promise_more_than_the_list_and_an_unlisted_class_still_fails(): void
    {
        $found = $this->apiFindingsOf(<<<'PHP'
            public static function methodsAreNotPromised(\App\Services\PhoneParse $phone): array
            {
                return [$phone->e164(), $phone->key()];
            }

            public static function noSuchMember(\App\Services\PhoneParse $phone)
            {
                return $phone->fixedLine;
            }

            public static function unlisted(): string
            {
                return \EasyCo\Pricing\DefaultCurrency::code();
            }
            PHP);

        $messages = implode("\n", array_column($found, 'message'));

        $this->assertStringContainsString('PhoneParse::e164()', $messages, 'a method of the alias is not on the list');
        $this->assertStringContainsString('PhoneParse::key()', $messages);
        $this->assertStringContainsString('PhoneParse::fixedLine', $messages, 'a member the class does not have is promised by nobody');
        $this->assertStringContainsString('EasyCo\\Pricing\\DefaultCurrency', $messages);
        $this->assertSame(['api.class', 'api.member', 'api.member', 'api.member', 'api.member'], $this->sortedRules($found));
    }

    /** @param list<array{rule: string}> $found @return list<string> */
    private function sortedRules(array $found): array
    {
        $rules = array_column($found, 'rule');
        sort($rules);

        return $rules;
    }
}
