<?php

namespace Tests\Feature\Modules;

use Illuminate\Support\Arr;
use Tests\TestCase;

/** bg and en move together (house rule): the same keys, no empty strings, the same :placeholders. */
class ModulesLangParityTest extends TestCase
{
    public function test_the_lang_files_have_identical_keys_and_placeholders(): void
    {
        $en = Arr::dot(require base_path('lang/en/modules.php'));
        $bg = Arr::dot(require base_path('lang/bg/modules.php'));

        $this->assertSame(array_keys($en), array_keys($bg));

        foreach ($en as $key => $english) {
            $this->assertNotSame('', trim((string) $english), $key);
            $this->assertNotSame('', trim((string) $bg[$key]), $key);

            preg_match_all('/:[a-z_]+/', (string) $english, $enPlaceholders);
            preg_match_all('/:[a-z_]+/', (string) $bg[$key], $bgPlaceholders);
            $this->assertEqualsCanonicalizing($enPlaceholders[0], $bgPlaceholders[0], $key);
        }
    }

    public function test_the_page_names_no_module(): void
    {
        foreach (['lang/bg/modules.php', 'lang/en/modules.php', 'app/Filament/Pages/Settings/ModulesSettings.php', 'resources/views/filament/pages/settings/modules.blade.php'] as $file) {
            $text = strtolower((string) file_get_contents(base_path($file)));
            $this->assertStringNotContainsString('courier', $text, $file);
            $this->assertStringNotContainsString('куриер', $text, $file);
            $this->assertStringNotContainsString('waybill', $text, $file);
        }
    }
}
