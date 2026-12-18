<?php

namespace Tests\Feature\Modules;

use EasyCo\Modules\ModuleRegistry;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * MOD-GUIDE: `examples/module-skeleton/`, the starter module of module-guide.md. It is an EXAMPLE, so these tests pin two things: it is a good module (it passes
 * `easyco:check-module` with no finding and its own test passes), and the core does not know it (not in composer, not in the autoloader, not in the registry, not in the Docker image).
 */
class ModuleSkeletonTest extends TestCase
{
    private function skeleton(): string
    {
        return base_path('examples/module-skeleton');
    }

    public function test_the_skeleton_passes_the_check_with_no_finding(): void
    {
        $exit = Artisan::call('easyco:check-module', ['path' => $this->skeleton(), '--json' => true]);
        $json = json_decode(Artisan::output(), true);

        $this->assertSame(0, $exit, json_encode($json['findings'] ?? null));
        $this->assertTrue($json['ok']);
        $this->assertSame([], $json['findings'], 'not a finding, not a note');
        $this->assertSame(['php_files' => 2, 'views' => 1, 'panel_views' => 1], $json['checked']);
    }

    public function test_the_skeletons_own_test_passes(): void
    {
        $process = new Process([PHP_BINARY, base_path('vendor/bin/phpunit'), '-c', $this->skeleton().'/phpunit.xml', '--no-progress'], base_path(), ['PAO_DISABLE' => '1', 'EASYCO_CORE' => base_path()], null, 180);
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        $this->assertStringContainsString('OK (4 tests', $process->getOutput());
    }

    public function test_the_skeleton_is_not_part_of_the_core(): void
    {
        $composer = (string) file_get_contents(base_path('composer.json'));
        $lock = (string) file_get_contents(base_path('composer.lock'));

        $this->assertStringNotContainsString('examples', $composer, 'not in the core\'s autoload, autoload-dev or repositories');
        $this->assertStringNotContainsString('module-skeleton', $composer);
        $this->assertStringNotContainsString('example/skeleton-module', $composer);
        $this->assertStringNotContainsString('example/skeleton-module', $lock, 'not a package of the core\'s lock');
        $this->assertStringNotContainsString('examples', (string) file_get_contents(base_path('phpunit.xml')), 'not in the core\'s test suites');

        $this->assertFalse(class_exists('Example\\Skeleton\\Manifest'), 'the core\'s autoloader does not know the skeleton');
        $this->assertNull(app(ModuleRegistry::class)->find('skeleton'), 'the registry does not list it');
        $this->assertSame([], array_filter(app(ModuleRegistry::class)->modules(), static fn ($module): bool => $module->package === 'example/skeleton-module'));
    }

    public function test_the_skeleton_is_kept_out_of_the_docker_image(): void
    {
        // The Dockerfile copies the whole build context (`COPY . .`); the context is what .dockerignore leaves.
        $lines = array_map('trim', file(base_path('.dockerignore'), FILE_IGNORE_NEW_LINES) ?: []);

        $this->assertContains('examples', $lines);
        $this->assertStringContainsString('COPY --chown=www-data:www-data . .', (string) file_get_contents(base_path('Dockerfile')), 'the reason the line is needed');
    }
}
