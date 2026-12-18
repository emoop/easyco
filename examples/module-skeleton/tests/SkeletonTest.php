<?php

namespace Example\Skeleton\Tests;

use EasyCo\Modules\ModuleManifest;
use Example\Skeleton\Manifest;
use PHPUnit\Framework\TestCase;

/**
 * The module's one test class. It needs no database and does not boot the core: it checks what a release must keep true (the manifest, the changelog, the two languages)
 * and then runs the core's own static check on the module, which is the same command an author runs by hand.
 */
final class SkeletonTest extends TestCase
{
    private function root(): string
    {
        return dirname(__DIR__);
    }

    /** @return array<string, mixed> */
    private function composer(): array
    {
        return json_decode((string) file_get_contents($this->root().'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_the_manifest_agrees_with_composer_json(): void
    {
        $manifest = new Manifest;

        $this->assertInstanceOf(ModuleManifest::class, $manifest);
        $this->assertSame($this->composer()['extra']['easyco-module']['code'], $manifest->code(), 'the code of the manifest and of composer.json are the same');
        $this->assertSame($this->composer()['extra']['easyco-module']['manifest'], Manifest::class);
        $this->assertSame('easyco-module', $this->composer()['type']);
        $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', $manifest->version());
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $manifest->releasedOn());
        $this->assertMatchesRegularExpression('/^[\^~]?\d+\.\d+$/', $manifest->requiresModuleApi(), 'a range of the module API: ^1.7, ~1.7 or 1.7');
        $this->assertDirectoryExists($manifest->langPath());
    }

    public function test_the_first_heading_of_the_changelog_is_the_version(): void
    {
        $changelog = (string) file_get_contents($this->root().'/CHANGELOG.md');

        $this->assertSame(1, preg_match('/^#+\s+(\d+\.\d+\.\d+)\b/m', $changelog, $first), 'the changelog starts with a heading that names a version');
        $this->assertSame((new Manifest)->version(), $first[1], 'the first heading of CHANGELOG.md is Manifest::VERSION');
    }

    public function test_bg_and_en_have_the_same_keys(): void
    {
        $keys = static function (string $language): array {
            $flat = [];
            $walk = static function (array $values, string $prefix) use (&$walk, &$flat): void {
                foreach ($values as $key => $value) {
                    is_array($value) ? $walk($value, $prefix.$key.'.') : $flat[] = $prefix.$key;
                }
            };
            $walk(require dirname(__DIR__).'/resources/lang/'.$language.'/messages.php', '');
            sort($flat);

            return $flat;
        };

        $this->assertNotSame([], $keys('en'));
        $this->assertSame($keys('en'), $keys('bg'));
    }

    public function test_the_core_check_passes(): void
    {
        $command = escapeshellarg(PHP_BINARY).' '.escapeshellarg(EASYCO_CORE_PATH.'/artisan').' easyco:check-module '.escapeshellarg($this->root()).' --json';
        $output = [];
        exec($command.' 2>&1', $output, $exit);
        $json = json_decode(implode("\n", $output), true);

        $this->assertIsArray($json, 'the command printed one JSON document: '.implode("\n", $output));
        $this->assertSame([], $json['findings'], 'easyco:check-module found something');
        $this->assertSame(0, $exit);
    }
}
