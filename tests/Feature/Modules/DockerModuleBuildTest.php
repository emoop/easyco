<?php

namespace Tests\Feature\Modules;

use PHPUnit\Framework\TestCase;

/**
 * MOD-5.2: static checks of the module build in Docker (no Docker needed): the token is never an ARG/ENV COMPOSER_AUTH, the fallback arg lives in the vendor stage
 * only, and every service that builds gets the build secret and the module argument.
 *
 * symfony/yaml is not installed in this project (checked), so docker-compose.yml is read by its own layout (2-space services, YAML anchors) instead of a YAML parser.
 */
class DockerModuleBuildTest extends TestCase
{
    private function dockerfile(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3).'/Dockerfile');
    }

    private function compose(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3).'/docker-compose.yml');
    }

    /** The Dockerfile without comment lines. @return list<string> */
    private function instructions(): array
    {
        $text = preg_replace('/\\\\\R/', ' ', $this->dockerfile()); // join continued lines
        $lines = [];
        foreach (preg_split('/\R/', (string) $text) as $line) {
            $line = trim($line);
            if ($line !== '' && $line[0] !== '#') {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    public function test_the_dockerfile_never_declares_composer_auth_as_arg_or_env(): void
    {
        foreach ($this->instructions() as $line) {
            $this->assertDoesNotMatchRegularExpression('/^(ARG|ENV)\s+COMPOSER_AUTH\b/i', $line, $line);
            $this->assertDoesNotMatchRegularExpression('/^ENV\b.*\bCOMPOSER_AUTH\b/i', $line, $line);
        }
        $this->assertDoesNotMatchRegularExpression('/^\s*(ARG|ENV)\s+COMPOSER_AUTH/mi', $this->dockerfile());
    }

    public function test_the_fallback_arg_is_declared_in_the_vendor_stage_only_and_is_never_an_env(): void
    {
        $stage = null;
        $declaredIn = [];
        foreach ($this->instructions() as $line) {
            if (preg_match('/^FROM\s+\S+\s+AS\s+(\S+)/i', $line, $m)) {
                $stage = $m[1];
            }
            if (str_contains($line, 'EASYCO_MODULES_AUTH')) {
                $this->assertDoesNotMatchRegularExpression('/^ENV\b/i', $line, 'never an ENV');
                $this->assertDoesNotMatchRegularExpression('/\bset -x\b/', $line, 'never traced');
                $declaredIn[$stage][] = $line;
            }
        }

        $this->assertSame(['vendor'], array_keys($declaredIn), 'EASYCO_MODULES_AUTH appears only inside the vendor stage');
        $args = array_filter($declaredIn['vendor'], static fn (string $l): bool => str_starts_with($l, 'ARG'));
        $this->assertCount(1, $args, 'declared once');
    }

    public function test_the_final_stages_only_copy_from_the_vendor_stage(): void
    {
        foreach ($this->instructions() as $line) {
            if (preg_match('/^COPY\s+--from=vendor\b/i', $line)) {
                $this->assertStringNotContainsString('composer.modules', $line, 'the installer files do not ship');
            }
        }
        $this->assertStringContainsString('rm -f composer.modules.json composer.modules.lock', $this->dockerfile());
    }

    public function test_the_installer_run_does_nothing_without_modules_and_prefers_the_secret(): void
    {
        $run = implode("\n", array_filter($this->instructions(), static fn (string $l): bool => str_contains($l, 'install-modules.php') && str_starts_with($l, 'RUN')));

        $this->assertStringContainsString('--mount=type=secret,id=composer_auth,required=false', $run);
        $this->assertStringContainsString('if [ -n "${EASYCO_MODULES}" ]', $run);
        $this->assertLessThan(strpos($run, 'EASYCO_MODULES_AUTH'), strpos($run, '/run/secrets/composer_auth'), 'the secret file is tried first');
        $this->assertStringContainsString('[ -s /run/secrets/composer_auth ]', $run, 'a non-empty secret only');
        $this->assertStringContainsString('elif [ -n "${EASYCO_MODULES_AUTH}" ]', $run);
    }

    public function test_the_token_branch_builds_the_json_in_the_shell_checks_the_characters_and_never_echoes_the_value(): void
    {
        $run = implode("\n", array_filter($this->instructions(), static fn (string $l): bool => str_starts_with($l, 'RUN') && str_contains($l, 'install-modules.php')));

        // a bare token: only [A-Za-z0-9_] after trimming space, CR, LF; the shell builds COMPOSER_AUTH itself
        $this->assertStringContainsString('tr -d \' \r\n\'', $run);
        $this->assertStringContainsString("grep -q '[^A-Za-z0-9_]'", $run);
        $this->assertStringContainsString('COMPOSER_AUTH=\'{"github-oauth":{"github.com":"\'"$T"\'"}}\'', $run);
        // a JSON object (starts with `{`) is used as is
        $this->assertStringContainsString('COMPOSER_AUTH="$AUTH"', $run);
        // anything else: exit 3 with a message that contains no variable
        $this->assertMatchesRegularExpression('/echo "[^"$`]*" >&2; exit 3;/', $run);
        // the only printf/echo uses: a printf of the value into a pipe (tr / grep), and constant messages
        preg_match_all('/\bprintf\b[^|;]*/', $run, $printfs);
        foreach ($printfs[0] as $p) {
            $this->assertMatchesRegularExpression('/^printf \'%s\' "\$(AUTH|T)" $/', $p, 'printf only feeds a pipe: '.$p);
        }
        preg_match_all('/\becho\b[^;]*/', $run, $echos);
        foreach ($echos[0] as $e) {
            $this->assertDoesNotMatchRegularExpression('/[$`]/', $e, 'echo never prints a variable: '.$e);
        }
        $this->assertDoesNotMatchRegularExpression('/\bset -x\b|\benv\b|\bprintenv\b/', $run);
        $this->assertStringNotContainsString('COMPOSER_AUTH' . '=$(', $run);
    }

    /** @return array<string, string> service => its text */
    private function services(): array
    {
        $compose = $this->compose();
        $start = strpos($compose, "\nservices:\n");
        $this->assertNotFalse($start);
        $body = substr($compose, $start + strlen("\nservices:\n"));
        $end = preg_match('/^\S/m', $body, $m, PREG_OFFSET_CAPTURE) ? $m[0][1] : strlen($body);
        $parts = preg_split('/^  ([a-z][a-z0-9_-]*):\s*$/m', substr($body, 0, $end), -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        $services = [];
        for ($i = 0; $i + 1 < count($parts); $i += 2) {
            $services[$parts[$i]] = $parts[$i + 1];
        }

        return $services;
    }

    public function test_the_module_build_anchor_has_the_arg_and_the_secret(): void
    {
        $compose = $this->compose();

        $this->assertMatchesRegularExpression('/^x-module-build: &module-build\n  args:\n    EASYCO_MODULES: \$\{EASYCO_MODULES:-\}\n(    #[^\n]*\n)?    EASYCO_MODULES_AUTH: \$\{EASYCO_MODULES_AUTH:-\}\n  secrets:\n    - composer_auth\n/m', $compose);
        $this->assertMatchesRegularExpression('/^secrets:\n  composer_auth:\n    environment: COMPOSER_AUTH\n/m', $compose, 'top-level secret from the variable COMPOSER_AUTH');
        $code = preg_replace('/^[ \t]*#.*$/m', '', $compose) ?? '';
        $this->assertDoesNotMatchRegularExpression('/COMPOSER_AUTH/', preg_replace('/^secrets:\n  composer_auth:\n    environment: COMPOSER_AUTH\n/m', '', $code) ?? '', 'the token variable appears nowhere else, e.g. in a service environment');
        $this->assertSame(1, preg_match_all('/^.*EASYCO_MODULES_AUTH.*$/m', $code), 'the fallback arg is referenced exactly once (a bare --build-arg of the platform carries no value)');
        $this->assertMatchesRegularExpression('/^x-module-build:.*?^    EASYCO_MODULES_AUTH: \$\{EASYCO_MODULES_AUTH:-\}$/ms', $compose, 'and it is in x-module-build args');
        $this->assertFileDoesNotExist(dirname(__DIR__, 3).'/docker-compose.modules.yml', 'the main compose covers it');
    }

    /** MOD-5.3: a key config/easyco.php reads but x-laravel-env does not pass never reaches the containers (the licence keys once did not). */
    public function test_every_env_key_read_in_config_easyco_is_passed_to_the_containers(): void
    {
        $root = dirname(__DIR__, 3);
        preg_match_all('/env\(\s*[\'"]([A-Z0-9_]+)[\'"]/', (string) file_get_contents($root.'/config/easyco.php'), $m);
        $keys = array_unique($m[1]);
        $this->assertContains('EASYCO_LICENCE_PUBLIC_KEYS', $keys, 'the pattern finds the keys');

        preg_match('/^x-laravel-env: &laravel-env\n(.*?)(?=^\S)/ms', $this->compose(), $block);
        $passed = [];
        foreach (preg_split('/\R/', $block[1] ?? '') as $line) {
            if (preg_match('/^  ([A-Z0-9_]+):/', $line, $k)) {
                $passed[] = $k[1];
            }
        }

        // Build-time only keys: none is read by config/easyco.php today (EASYCO_MODULES is a build arg of the installer, not read by the app); listed so a future one needs a reason.
        $buildOnly = ['EASYCO_MODULES'];
        foreach ($keys as $key) {
            if (! in_array($key, $buildOnly, true)) {
                $this->assertContains($key, $passed, "config/easyco.php reads $key but x-laravel-env does not pass it");
            }
        }
        $this->assertStringContainsString("\nEASYCO_LICENCE_PUBLIC_KEYS=\n", (string) file_get_contents($root.'/.env.docker.example'));
    }

    public function test_every_service_that_builds_gets_the_secret_and_the_arg(): void
    {
        $services = $this->services();
        $this->assertGreaterThanOrEqual(5, count($services));
        preg_match('/^x-app-image: &app-image\n(.*?)(?=^\S)/ms', $this->compose(), $m);
        $appImage = $m[1] ?? '';
        $this->assertStringContainsString('<<: *module-build', $appImage, 'the shared app image build carries it');

        $builders = [];
        foreach ($services as $name => $text) {
            $viaAnchor = str_contains($text, '<<: *app-image');
            if (! $viaAnchor && ! preg_match('/^    build:/m', $text)) {
                continue;
            }
            $builders[] = $name;
            $this->assertTrue($viaAnchor || str_contains($text, '<<: *module-build'), "service $name builds without the module secret and arg");
        }

        sort($builders);
        $this->assertSame(['app', 'queue', 'scheduler', 'varnish', 'web'], $builders);
    }
}
