<?php

namespace Tests\Feature\Modules;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** packages/EasyCo/documents/module-api.md lists what a module may rely on: this fails when a listed class, method or case disappears. */
class ModuleApiListTest extends TestCase
{
    /** @return list<string> */
    private static function entries(): array
    {
        $doc = (string) file_get_contents(dirname(__DIR__, 3).'/packages/EasyCo/documents/module-api.md');
        preg_match('/```module-api\R(.*?)```/s', $doc, $m);

        $lines = array_map('trim', preg_split('/\R/', $m[1] ?? '') ?: []);

        return array_values(array_filter($lines, static fn (string $l): bool => $l !== '' && $l[0] !== '#'));
    }

    /** @return array<string, array{string}> */
    public static function listed(): array
    {
        $out = [];
        foreach (self::entries() as $entry) {
            $out[$entry] = [$entry];
        }

        return $out;
    }

    public function test_the_list_is_there_and_not_trivial(): void
    {
        $this->assertGreaterThan(100, count(self::entries()));
    }

    #[DataProvider('listed')]
    public function test_a_listed_entry_exists(string $entry): void
    {
        [$class, $member] = array_pad(explode('::', $entry, 2), 2, null);

        $exists = class_exists($class) || interface_exists($class) || enum_exists($class);
        $this->assertTrue($exists, $class.' is listed in module-api.md but does not exist: removing it is a MAJOR step of module_api');

        if ($member === null) {
            return;
        }

        $ok = method_exists($class, $member) || defined($class.'::'.$member);
        $this->assertTrue($ok, $entry.' is listed in module-api.md but does not exist');

        if (method_exists($class, $member)) {
            $this->assertTrue((new \ReflectionMethod($class, $member))->isPublic(), $entry.' must be public');
        }
    }

    public function test_the_version_in_the_config_is_the_one_the_document_names(): void
    {
        $doc = (string) file_get_contents(dirname(__DIR__, 3).'/packages/EasyCo/documents/module-api.md');

        $this->assertMatchesRegularExpression('/`module_api`[^\n]*\(`'.preg_quote((string) config('easyco.module_api'), '/').'`\)/', $doc);
    }

    public function test_the_module_api_is_semver_shaped(): void
    {
        $this->assertMatchesRegularExpression('/^\d+\.\d+$/', (string) config('easyco.module_api'));
        $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', (string) config('easyco.version'));
    }
}
