<?php

namespace Tests\Feature\Modules;

use App\Modules\Check\CoreUseScanner;
use App\Modules\Check\ModuleApiList;
use App\Modules\Check\ModuleChecker;
use App\Modules\ModulePanelSanitizer;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * MOD-GUIDE: the document test of `packages/EasyCo/documents/module-guide.md` (the way ModulePanelKitTest pins the kit to its document). The guide is read, not trusted:
 *
 *   - every class and member of the core it names in CODE is in the list of module-api.md §3 (the php blocks through the same scanner `easyco:check-module` uses; the names in
 *     inline code by name), so the guide can never teach a module to use a private class;
 *   - every `ec-` class it uses is in ModulePanelSanitizer::CLASSES, and every html example survives the sanitiser and passes `easyco:check-module` as a panel;
 *   - every check rule id it mentions exists (ModuleChecker::RULES);
 *   - it names no paid module, no token and no real host; every link and every «file §N» it writes resolves.
 */
class ModuleGuideTest extends TestCase
{
    private const OWN_NAMES = ['Manifest', 'SkeletonServiceProvider'];

    private function documents(string $file = ''): string
    {
        return base_path('packages/EasyCo/documents/'.$file);
    }

    private function guide(): string
    {
        return (string) file_get_contents($this->documents('module-guide.md'));
    }

    /** @return list<string> the bodies of the fenced blocks of this language */
    private function fences(string $language): array
    {
        preg_match_all('/^```'.preg_quote($language, '/').'\R(.*?)^```/ms', $this->guide(), $m);

        return $m[1];
    }

    /** @return list<string> the bodies of every fenced block of any language */
    private function allFences(): array
    {
        preg_match_all('/^```[a-z]*\R(.*?)^```/ms', $this->guide(), $m);

        return $m[1];
    }

    /** @return list<string> the inline code spans, outside the fenced blocks */
    private function inlineCode(): array
    {
        $prose = (string) preg_replace('/^```[a-z]*\R.*?^```/ms', '', $this->guide());
        preg_match_all('/`([^`\n]+)`/', $prose, $m);

        return $m[1];
    }

    // ---- the guide is there and findable ---------------------------------------------------------------------------------------------------

    public function test_the_map_and_the_project_notes_point_to_the_guide(): void
    {
        $this->assertStringContainsString('module-guide.md', (string) file_get_contents($this->documents('architecture-map.md')));
        $this->assertStringContainsString('module-guide.md', (string) file_get_contents(base_path('CLAUDE.md')));
    }

    public function test_the_guide_has_the_eight_parts(): void
    {
        foreach (range(1, 8) as $n) {
            $this->assertMatchesRegularExpression('/^## '.$n.'\. /m', $this->guide(), 'part '.$n);
        }
    }

    // ---- every core name in code is in the list ----------------------------------------------------------------------------------------------

    public function test_every_core_class_and_member_in_a_php_block_is_in_the_list(): void
    {
        $api = ModuleApiList::read($this->documents('module-api.md'));
        $scanner = new CoreUseScanner($api);
        $blocks = $this->fences('php');
        $seen = 0;

        $this->assertGreaterThanOrEqual(5, count($blocks), 'the guide shows its code');

        foreach ($blocks as $i => $block) {
            $scan = $scanner->scan("<?php\n".$block);

            foreach ($scan['uses'] as $use) {
                $seen++;
                $this->assertTrue($use->listed, 'php block '.($i + 1).', line '.$use->line.': '.$use->label().' is not in the module-api.md list');
            }
        }

        $this->assertGreaterThan(15, $seen, 'the scanner really read the blocks');
    }

    public function test_every_core_name_written_in_code_is_in_the_list(): void
    {
        $api = ModuleApiList::read($this->documents('module-api.md'));
        $code = [...$this->allFences(), ...$this->inlineCode()];
        $checked = 0;

        // a full name: EasyCo\… or App\…, with an optional ::member
        foreach ($code as $text) {
            preg_match_all('/\b((?:EasyCo|App)(?:\\\\[A-Za-z]+)+)(?:::([A-Za-z_]+))?/', $text, $m, PREG_SET_ORDER);

            foreach ($m as $hit) {
                $checked++;
                $this->assertTrue($api->hasClass($hit[1]), $hit[1].' is not in the module-api.md list');

                if (($hit[2] ?? '') !== '') {
                    $this->assertTrue($api->hasMember($hit[1], $hit[2]), $hit[1].'::'.$hit[2].' is not in the module-api.md list');
                }
            }
        }

        // a short name with a member, in inline code: it must be the short name of a listed class that lists the member
        $short = [];
        foreach ($api->classes() as $class) {
            $short[substr(strrchr('\\'.$class, '\\'), 1)][] = $class;
        }

        foreach ($this->inlineCode() as $text) {
            preg_match_all('/\b([A-Z][A-Za-z]+)::([A-Za-z_]+)/', $text, $m, PREG_SET_ORDER);

            foreach ($m as $hit) {
                if (in_array($hit[1], self::OWN_NAMES, true)) {
                    continue;
                }

                $checked++;
                $this->assertArrayHasKey($hit[1], $short, $hit[1].' ('.$hit[0].') is not a class of the module-api.md list');
                $this->assertTrue(
                    array_filter($short[$hit[1]], static fn (string $class): bool => $api->hasMember($class, $hit[2])) !== [],
                    $hit[0].' is not in the module-api.md list'
                );
            }
        }

        $this->assertGreaterThan(40, $checked, 'the test really read the names');
    }

    // ---- the kit -------------------------------------------------------------------------------------------------------------------------------

    public function test_every_ec_class_the_guide_uses_is_in_the_kit(): void
    {
        $kit = ModulePanelSanitizer::CLASSES;
        $used = [];

        foreach ($this->allFences() as $block) {
            preg_match_all('/\bclass="([^"]*)"/', $block, $m);
            foreach ($m[1] as $attribute) {
                array_push($used, ...preg_split('/\s+/', trim($attribute), -1, PREG_SPLIT_NO_EMPTY));
            }
        }

        foreach ($this->inlineCode() as $text) {
            if (preg_match('/^ec-[A-Za-z0-9_-]+$/', $text) === 1) {
                $used[] = $text;
            }
        }

        $this->assertNotSame([], $used);

        foreach (array_unique($used) as $class) {
            $this->assertContains($class, $kit, $class.' is not a class of the panel kit (ModulePanelSanitizer::CLASSES)');
        }
    }

    public function test_the_html_examples_survive_the_sanitiser_and_pass_the_check_as_a_panel(): void
    {
        $examples = $this->fences('html');
        $this->assertCount(3, $examples, 'three small examples');

        foreach ($examples as $i => $html) {
            $kept = ModulePanelSanitizer::clean($html);

            preg_match_all('/\bclass="([^"]*)"/', $html, $written);
            foreach ($written[1] as $attribute) {
                foreach (preg_split('/\s+/', trim($attribute)) ?: [] as $class) {
                    $this->assertStringContainsString($class, $kept, 'example '.($i + 1).': the sanitiser dropped '.$class);
                }
            }

            if (str_contains($html, 'wire:model')) {
                $this->assertStringContainsString('wire:model', $kept, 'example '.($i + 1).': wire:model survives');
            }

            $copy = sys_get_temp_dir().'/easyco-guide-'.bin2hex(random_bytes(6));

            try {
                File::copyDirectory(base_path('examples/module-skeleton'), $copy);
                file_put_contents($copy.'/resources/views/panel.blade.php', $html);

                $exit = Artisan::call('easyco:check-module', ['path' => $copy, '--json' => true]);
                $json = json_decode(Artisan::output(), true);

                $this->assertSame([], $json['findings'] ?? ['unreadable'], 'example '.($i + 1).' as a panel: '.json_encode($json['findings'] ?? null));
                $this->assertSame(0, $exit);
            } finally {
                File::deleteDirectory($copy);
            }
        }
    }

    // ---- the check's rule ids ----------------------------------------------------------------------------------------------------------------

    public function test_every_rule_id_the_guide_mentions_exists(): void
    {
        $mentioned = array_values(array_unique(array_filter($this->inlineCode(), static fn (string $text): bool => preg_match('/^(api|table|panel|manifest|composer)\.[a-z-]+$/', $text) === 1 && preg_match('/\.(json|lock)$/', $text) !== 1)));

        $this->assertGreaterThan(10, count($mentioned), 'the guide names the rules');

        foreach ($mentioned as $rule) {
            $this->assertArrayHasKey($rule, ModuleChecker::RULES, $rule.' is not a rule of easyco:check-module');
        }
    }

    public function test_the_guide_names_the_check_exit_codes_and_its_json_option(): void
    {
        $guide = $this->guide();

        $this->assertStringContainsString('php artisan easyco:check-module', $guide);
        $this->assertStringContainsString('--json', $guide);
        $this->assertMatchesRegularExpression('/`0` no finding; `1` at least one finding; `2` the path is not a folder/', $guide);
    }

    // ---- generic, no secrets ---------------------------------------------------------------------------------------------------------------

    public function test_the_guide_and_the_skeleton_name_no_paid_module_no_token_and_no_real_host(): void
    {
        $files = [$this->documents('module-guide.md')];

        foreach (File::allFiles(base_path('examples/module-skeleton')) as $file) {
            $files[] = $file->getPathname();
        }

        $this->assertGreaterThan(8, count($files));

        foreach ($files as $path) {
            $text = (string) file_get_contents($path);

            $this->assertDoesNotMatchRegularExpression('/courier[- ]pro|easyco-pro|laragon|C:[\\\\\/]/i', $text, $path.' names a private module or a local path');
            $this->assertDoesNotMatchRegularExpression('/github_pat_|ghp_[A-Za-z0-9]|gho_[A-Za-z0-9]|BEGIN [A-Z ]*PRIVATE KEY|Bearer\s+[A-Za-z0-9]/', $text, $path.' holds something that looks like a secret');

            preg_match_all('#https?://([^/\s)"\'`<:\[]+)#', $text, $m);
            foreach ($m[1] as $host) {
                $this->assertContains($host, ['example.com', 'example.bg', 'localhost', 'host', 'www.w3.org', 'schema.phpunit.de'] /* the last two: the XML namespace and schema of phpunit.xml */, $path.' names a real host: '.$host);
            }
        }
    }

    // ---- links and section numbers ---------------------------------------------------------------------------------------------------------

    public function test_every_link_and_every_file_it_names_exists(): void
    {
        $guide = $this->guide();

        preg_match_all('/\]\(([^)#\s]+)(?:#[^)]*)?\)/', $guide, $links);
        foreach ($links[1] as $link) {
            if (preg_match('#^https?://#', $link) === 1) {
                continue;
            }

            $this->assertFileExists($this->documents($link), 'the link '.$link.' goes nowhere');
        }

        preg_match_all('/\b([a-z0-9-]+\.md)\b/', $guide, $names);
        foreach (array_unique($names[1]) as $name) {
            $this->assertFileExists($this->documents($name), $name.' is named but does not exist');
        }
    }

    public function test_every_section_it_cites_in_another_document_is_a_heading_there(): void
    {
        $guide = $this->guide();
        $cited = 0;

        // «module-api.md §8.5, §10», «[validation-architecture.md](validation-architecture.md) §3.3c», «deploy-docker.md §7a»
        preg_match_all('/([a-z0-9-]+\.md)\)?\s+((?:§[0-9]+[a-z]?(?:\.[0-9]+[a-z]?)?(?:,\s*)?(?:and\s+)?)+)/', $guide, $m, PREG_SET_ORDER);

        foreach ($m as $hit) {
            $document = (string) file_get_contents($this->documents($hit[1]));
            preg_match_all('/§([0-9]+[a-z]?(?:\.[0-9]+[a-z]?)?)/', $hit[2], $sections);

            foreach ($sections[1] as $section) {
                $cited++;
                $this->assertMatchesRegularExpression('/^#{2,4}\s+'.preg_quote($section, '/').'[\s.]/m', $document, $hit[1].' has no section '.$section);
            }
        }

        $this->assertGreaterThan(8, $cited);
    }
}
