<?php

namespace Tests\Feature\Modules;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * MOD-5 / A1: scripts/install-modules.php, run as a real process against a throwaway project in the temp folder (path repositories only, no network).
 * The tracked composer.json / composer.lock of the project are compared byte for byte before and after.
 */
class ModuleInstallerTest extends TestCase
{
    private string $dir = '';

    /** @var string|false COMPOSER_DISABLE_NETWORK as it was before the test */
    private string|false $networkSwitch = false;

    protected function setUp(): void
    {
        // read before anything can fail or skip: tearDown() puts exactly this back
        $this->networkSwitch = getenv('COMPOSER_DISABLE_NETWORK');

        parent::setUp();

        if ($this->composerBinary() === null) {
            $this->markTestSkipped('composer is not on the PATH');
        }

        // the fixture is path repositories only: without this every composer run still asks packagist.org (about 0.7 s each)
        putenv('COMPOSER_DISABLE_NETWORK=1');

        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'easyco-installer-'.bin2hex(random_bytes(4));
        mkdir($this->dir.'/libs/dep-a', 0777, true);
        mkdir($this->dir.'/libs/dep-c', 0777, true);
        $this->write('libs/dep-a/composer.json', ['name' => 'fixture/dep-a', 'version' => '1.2.0', 'type' => 'library']);
        $this->write('libs/dep-c/composer.json', ['name' => 'fixture/dep-c', 'version' => '1.0.0', 'type' => 'library']);
        // the "core": one locked dependency from a path repository, like packages/EasyCo/*
        $this->write('composer.json', [
            'name' => 'fixture/core', 'require' => ['fixture/dep-a' => '^1.0'], 'minimum-stability' => 'stable',
            'repositories' => [['type' => 'path', 'url' => 'libs/*', 'options' => ['symlink' => false]]],
        ]);
        $this->composer(['install', '--no-interaction', '--no-scripts'], ['COMPOSER' => 'composer.json']);
        $this->assertFileExists($this->dir.'/composer.lock');
    }

    protected function tearDown(): void
    {
        if ($this->dir !== '' && is_dir($this->dir)) {
            $this->remove($this->dir);
        }
        putenv($this->networkSwitch === false ? 'COMPOSER_DISABLE_NETWORK' : 'COMPOSER_DISABLE_NETWORK='.$this->networkSwitch);
        parent::tearDown();
    }

    /** @param array<string, mixed> $json */
    private function module(string $name, array $json = [], string $folder = 'mod'): string
    {
        @mkdir($this->dir.'/'.$folder, 0777, true);
        $this->write($folder.'/composer.json', $json + ['name' => $name, 'version' => '0.1.0', 'type' => 'easyco-module', 'extra' => ['easyco-module' => ['code' => 'fixture', 'manifest' => 'Fixture\\Manifest']]]);

        return $folder;
    }

    /** @return array{0: int, 1: string} */
    private function install(string $modules, array $extra = []): array
    {
        $cmd = escapeshellarg(PHP_BINARY).' '.escapeshellarg(base_path('scripts/install-modules.php')).' --root='.escapeshellarg($this->dir).($extra === [] ? '' : ' -- '.implode(' ', $extra));
        $env = ['EASYCO_MODULES' => $modules, 'COMPOSER_HOME' => $this->dir.'/.home'] + getenv();
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->dir, $env);
        $out = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);

        return [proc_close($p), $out];
    }

    private function list(string $folder, string $package = 'fixture/mod', string $constraint = '^0.1'): string
    {
        return json_encode([['package' => $package, 'constraint' => $constraint, 'repository' => ['type' => 'path', 'url' => $folder]]]);
    }

    private function lockVersions(string $file): array
    {
        $lock = json_decode((string) file_get_contents($this->dir.'/'.$file), true);

        return collect(array_merge($lock['packages'], $lock['packages-dev'] ?? []))->mapWithKeys(fn ($p) => [$p['name'] => $p['version']])->all();
    }

    public function test_an_empty_or_absent_list_does_nothing(): void
    {
        $before = [md5_file($this->dir.'/composer.json'), md5_file($this->dir.'/composer.lock')];

        foreach (['', '   '] as $value) {
            [$code, $out] = $this->install($value);
            $this->assertSame(0, $code);
            $this->assertStringContainsString('no module to install', $out);
        }

        $this->assertFileDoesNotExist($this->dir.'/composer.modules.json');
        $this->assertFileDoesNotExist($this->dir.'/vendor/fixture/mod');
        $this->assertSame($before, [md5_file($this->dir.'/composer.json'), md5_file($this->dir.'/composer.lock')]);
    }

    public function test_it_installs_only_the_listed_package_and_leaves_the_tracked_files_and_other_versions_alone(): void
    {
        $this->module('fixture/mod');
        $json = file_get_contents($this->dir.'/composer.json');
        $lock = file_get_contents($this->dir.'/composer.lock');
        $locked = $this->lockVersions('composer.lock');

        [$code, $out] = $this->install($this->list('mod'));

        $this->assertSame(0, $code, $out);
        $this->assertSame($json, file_get_contents($this->dir.'/composer.json'), 'composer.json untouched');
        $this->assertSame($lock, file_get_contents($this->dir.'/composer.lock'), 'composer.lock untouched');
        $this->assertDirectoryExists($this->dir.'/vendor/fixture/mod');
        $this->assertSame('1.2.0', $this->lockVersions('composer.modules.lock')['fixture/dep-a'], 'the other locked version stayed');
        $this->assertSame($locked + ['fixture/mod' => '0.1.0'], $this->lockVersions('composer.modules.lock'), 'exactly one package more');
        $this->assertStringContainsString('fixture/mod', (string) file_get_contents($this->dir.'/composer.modules.json'));

        $installed = json_decode((string) file_get_contents($this->dir.'/vendor/composer/installed.json'), true)['packages'];
        $this->assertContains('easyco-module', array_column($installed, 'type'), 'InstalledVersions sees the type');
    }

    public function test_a_plain_composer_install_returns_vendor_to_the_core_only_state(): void
    {
        $this->module('fixture/mod');
        $this->install($this->list('mod'));
        $this->assertDirectoryExists($this->dir.'/vendor/fixture/mod');

        $this->composer(['install', '--no-interaction', '--no-scripts'], ['COMPOSER' => 'composer.json']);

        $this->assertDirectoryDoesNotExist($this->dir.'/vendor/fixture/mod');
        $this->assertDirectoryExists($this->dir.'/vendor/fixture/dep-a');
    }

    #[DataProvider('refused')]
    public function test_a_package_that_would_do_more_than_install_itself_is_refused(array $json, string $needle, int $exit): void
    {
        $this->module('fixture/mod', $json);
        $json0 = file_get_contents($this->dir.'/composer.json');
        $lock0 = file_get_contents($this->dir.'/composer.lock');

        [$code, $out] = $this->install($this->list('mod'));

        $this->assertSame($exit, $code, $out);
        $this->assertStringContainsString($needle, $out);
        $this->assertDirectoryDoesNotExist($this->dir.'/vendor/fixture/mod');
        $this->assertFileDoesNotExist($this->dir.'/composer.modules.json', 'the working copies are removed');
        $this->assertSame([$json0, $lock0], [file_get_contents($this->dir.'/composer.json'), file_get_contents($this->dir.'/composer.lock')]);
    }

    /** @return array<string, array{array<string, mixed>, string, int}> */
    public static function refused(): array
    {
        return [
            'composer scripts' => [['scripts' => ['post-install-cmd' => 'echo hi']], 'declares composer scripts', 5],
            'a composer plugin (type)' => [['type' => 'composer-plugin', 'extra' => ['class' => 'X\\Plugin']], 'not "easyco-module"', 5],
            'a plugin through composer-plugin-api' => [['require' => ['composer-plugin-api' => '^2.0']], 'composer plugin', 5],
            'an executable' => [['bin' => ['bin/tool']], 'ships executables', 5],
            'another new package pulled in' => [['require' => ['fixture/dep-c' => '^1.0']], 'also add "fixture/dep-c"', 5],
            'a changed locked version' => [['require' => ['fixture/dep-a' => '^2.0']], 'resolve', 4],
            'not a module type' => [['type' => 'library'], 'not "easyco-module"', 5],
        ];
    }

    #[DataProvider('platformFlags')]
    public function test_the_platform_flags_reach_the_resolution_as_well_as_the_install(string $flag): void
    {
        $this->module('fixture/mod', ['require' => ['ext-doesnotexist' => '*']]);

        [$code, $out] = $this->install($this->list('mod'));
        $this->assertSame(4, $code, 'a missing extension (composer cannot resolve) refuses without the flag: '.$out);
        $this->assertDirectoryDoesNotExist($this->dir.'/vendor/fixture/mod');

        [$code, $out] = $this->install($this->list('mod'), [$flag]);
        $this->assertSame(0, $code, $flag.': '.$out);
        $this->assertDirectoryExists($this->dir.'/vendor/fixture/mod');
    }

    /** @return array<string, array{string}> */
    public static function platformFlags(): array
    {
        return ['all platform requirements' => ['--ignore-platform-reqs'], 'one extension' => ['--ignore-platform-req=ext-doesnotexist']];
    }

    #[DataProvider('badInput')]
    public function test_bad_input_is_refused_with_exit_2_and_nothing_is_written(string $input): void
    {
        [$code, $out] = $this->install($input);

        $this->assertSame(2, $code, $out);
        $this->assertFileDoesNotExist($this->dir.'/composer.modules.json');
    }

    /** @return array<string, array{string}> */
    public static function badInput(): array
    {
        return [
            'not json' => ['{nope'],
            'an object, not a list' => ['{"package":"a/b"}'],
            'a bad package name' => ['[{"package":"NOPE","constraint":"^1","repository":{"type":"path","url":"x"}}]'],
            'an unknown repository type' => ['[{"package":"a/b","constraint":"^1","repository":{"type":"composer","url":"https://x.test"}}]'],
            'a url that carries a token' => ['[{"package":"a/b","constraint":"^1","repository":{"type":"vcs","url":"https://ghp_abcdefghijklmnop:x@github.com/a/b.git"}}]'],
        ];
    }

    #[DataProvider('badAuth')]
    public function test_a_composer_auth_that_is_not_a_json_object_exits_3_before_composer_runs_and_is_never_printed(string $auth): void
    {
        $this->module('fixture/mod');

        [$code, $out] = $this->installWith(['COMPOSER_AUTH' => $auth], $this->list('mod'));

        $this->assertSame(3, $code, $out);
        $this->assertStringContainsString('COMPOSER_AUTH', $out);
        $this->assertStringNotContainsString(trim($auth, '"{}:, '), $out, 'the value is not printed');
        $this->assertFileDoesNotExist($this->dir.'/composer.modules.json', 'composer was not called');
    }

    /** @return array<string, array{string}> */
    public static function badAuth(): array
    {
        return [
            'a bare token' => ['ghp_SecretLookingValue123456'],
            'a mangled json (quotes stripped)' => ['{github-oauth:{github.com:ghp_SecretLookingValue123456}}'],
            'a json string, not an object' => ['"ghp_SecretLookingValue123456"'],
        ];
    }

    public function test_a_valid_or_empty_composer_auth_does_not_stop_the_install(): void
    {
        $this->module('fixture/mod');

        foreach (['', '   ', '{"github-oauth":{"github.com":"x"}}'] as $auth) {
            [$code, $out] = $this->installWith(['COMPOSER_AUTH' => $auth], $this->list('mod'));
            $this->assertSame(0, $code, $out);
            $this->composer(['install', '--no-interaction', '--no-scripts'], ['COMPOSER' => 'composer.json']);
        }
    }

    public function test_input_that_cannot_be_resolved_exits_4(): void
    {
        $this->module('fixture/mod');

        [$code, $out] = $this->install($this->list('mod', 'fixture/mod', '^9.0'));

        $this->assertSame(4, $code, $out);
        $this->assertFileDoesNotExist($this->dir.'/composer.modules.json', 'the working copies are removed');
    }

    public function test_nothing_that_looks_like_a_token_is_printed(): void
    {
        $this->module('fixture/mod', ['scripts' => ['post-install-cmd' => 'echo hi']]);
        $token = 'ghp_'.str_repeat('Zq8', 8);

        $env = ['COMPOSER_AUTH' => json_encode(['github-oauth' => ['github.com' => $token]])];
        [$code, $out] = $this->install($this->list('mod'), []);
        [$code2, $out2] = $this->installWith($env, $this->list('mod'));

        foreach ([$out, $out2] as $text) {
            $this->assertStringNotContainsString($token, $text);
            $this->assertDoesNotMatchRegularExpression('~gh[pousr]_[A-Za-z0-9]{8,}|github_pat_|Bearer\s+\S{10,}~', $text);
        }
        $this->assertSame(5, $code2);
        $this->assertStringNotContainsString($token, (string) @file_get_contents($this->dir.'/composer.modules.json'));
    }

    /** The redactor itself: a token in composer's own output is masked. */
    public function test_the_redactor_masks_a_token_a_header_and_a_url_password(): void
    {
        $src = file_get_contents(base_path('scripts/install-modules.php'));
        $src = substr($src, 0, strpos($src, "exit(main(\$argv));")).substr($src, strpos($src, "exit(main(\$argv));") + strlen("exit(main(\$argv));"));
        $file = $this->dir.'/redact.php';
        file_put_contents($file, str_replace('<?php', '<?php', $src).<<<'PHP'

        $text = "Authorization: Bearer abcdef1234567890\nfetch https://user:s3cretpass@example.test/x.git with ghp_AAAAAAAAAAAAAAAAAAAA and MYSECRETVALUE\n";
        echo redact($text, ['MYSECRETVALUE']);
        PHP);
        $out = shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($file));

        $this->assertStringNotContainsString('abcdef1234567890', $out);
        $this->assertStringNotContainsString('s3cretpass', $out);
        $this->assertStringNotContainsString('ghp_AAAA', $out);
        $this->assertStringNotContainsString('MYSECRETVALUE', $out);
    }

    // --- helpers -----------------------------------------------------------------------------------------------------------------------

    /** @return array{0: int, 1: string} */
    private function installWith(array $env, string $modules): array
    {
        $cmd = escapeshellarg(PHP_BINARY).' '.escapeshellarg(base_path('scripts/install-modules.php')).' --root='.escapeshellarg($this->dir);
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->dir, ['EASYCO_MODULES' => $modules, 'COMPOSER_HOME' => $this->dir.'/.home'] + $env + getenv());
        $out = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);

        return [proc_close($p), $out];
    }

    private function composerBinary(): ?string
    {
        $out = shell_exec('composer --version 2>&1');

        return is_string($out) && str_contains($out, 'Composer') ? 'composer' : null;
    }

    /** @param list<string> $args */
    private function composer(array $args, array $env = []): void
    {
        $cmd = 'composer '.implode(' ', array_map('escapeshellarg', $args)).' 2>&1';
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->dir, $env + ['COMPOSER_HOME' => $this->dir.'/.home'] + getenv());
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        proc_close($p);
    }

    /** @param array<string, mixed> $json */
    private function write(string $file, array $json): void
    {
        file_put_contents($this->dir.'/'.$file, json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    private function remove(string $path): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            $item->isDir() && ! $item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($path);
    }
}
