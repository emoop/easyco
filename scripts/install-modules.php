<?php

declare(strict_types=1);

/**
 * Installs optional modules (composer packages of type `easyco-module`) next to the core WITHOUT touching the tracked composer.json / composer.lock
 * (paid-modules-design.md §4, MOD-5). Plain PHP, so it runs the same on Windows/Laragon and in Docker.
 *
 *   EASYCO_MODULES='[{"package":"vendor/name","constraint":"^1.0","repository":{"type":"vcs","url":"https://example.com/vendor/name.git"}}]' \
 *       php scripts/install-modules.php [--root=DIR] [-- <extra args for composer install, e.g. --no-dev --optimize-autoloader>]
 *
 *   - EASYCO_MODULES empty or absent: does nothing, exit 0.
 *   - It copies composer.json -> composer.modules.json and composer.lock -> composer.modules.lock (both gitignored), adds the repositories and the
 *     requirements THERE, resolves with COMPOSER=composer.modules.json, and refuses (exit 5, nothing installed) when the resolution would change anything
 *     but the listed packages, or when a listed package is not of type easyco-module, declares composer scripts, or is/needs a composer plugin.
 *   - Then `composer install --no-scripts` against composer.modules.lock: vendor/ gets the module, InstalledVersions sees it.
 *   - Credentials: only composer's own mechanisms (COMPOSER_AUTH, auth.json in COMPOSER_HOME). This script never reads, prints, logs or writes a token; the
 *     output of composer is passed through a redactor first. A repository URL that carries credentials is refused.
 *   - A later plain `composer install` (composer.json + composer.lock) returns vendor/ to the core-only state.
 *
 * Exit codes (a platform often shows only «exit code: N» of the failing step, so each cause has its own number; the text printed never contains a token):
 *   0 done / nothing to do
 *   2 bad input: EASYCO_MODULES is not the expected JSON list, an unknown argument, or composer.json / composer.lock are missing or unreadable
 *   3 COMPOSER_AUTH is set but is not a valid JSON object (checked BEFORE composer is called; the value is never printed)
 *   4 composer could not resolve the modules (network, repository access / token, versions)
 *   5 refused by the safety check (something other than the listed packages would change, or the module is not of type easyco-module / has scripts, a plugin or bin)
 *   6 composer install failed (or the work files composer.modules.* could not be written)
 *   7 the tracked composer.json / composer.lock changed (must never happen)
 */

const MODULE_TYPE = 'easyco-module';

exit(main($argv));

/** @param list<string> $argv */
function main(array $argv): int
{
    $root = dirname(__DIR__);
    $composerArgs = [];
    $rest = array_slice($argv, 1);

    while ($rest !== []) {
        $arg = array_shift($rest);
        if ($arg === '--') {
            $composerArgs = $rest;
            break;
        }
        if (str_starts_with($arg, '--root=')) {
            $root = substr($arg, 7);

            continue;
        }

        return fail(2, 'unknown argument "'.$arg.'" (usage: php scripts/install-modules.php [--root=DIR] [-- composer install args])');
    }

    $raw = getenv('EASYCO_MODULES');
    if ($raw === false || trim($raw) === '') {
        say('EASYCO_MODULES is empty: no module to install.');

        return 0;
    }

    $modules = parse($raw);
    if (is_string($modules)) {
        return fail(2, $modules);
    }

    $root = rtrim(str_replace('\\', '/', (string) realpath($root)), '/');
    if ($root === '' || ! is_file($root.'/composer.json') || ! is_file($root.'/composer.lock')) {
        return fail(2, 'composer.json and composer.lock are needed in the project folder.');
    }

    $auth = getenv('COMPOSER_AUTH');
    if ($auth !== false && trim($auth) !== '' && ! is_array(json_decode($auth, true))) {
        return fail(3, 'COMPOSER_AUTH is set but is not a valid JSON object, e.g. {"github-oauth":{"github.com":"<token>"}} (the value is not shown).');
    }

    $tracked = ['composer.json' => hash_file('sha256', $root.'/composer.json'), 'composer.lock' => hash_file('sha256', $root.'/composer.lock')];
    $code = run($root, $modules, $composerArgs);

    foreach ($tracked as $file => $hash) {
        if (hash_file('sha256', $root.'/'.$file) !== $hash) {
            return fail(7, $file.' changed while installing the modules. This must never happen; check the working tree before going on.');
        }
    }

    return $code;
}

/** @return list<array{package: string, constraint: string, type: string, url: string}>|string a list, or the reason the input is refused */
function parse(string $raw): array|string
{
    $list = json_decode($raw, true);
    if (! is_array($list) || ! array_is_list($list) || $list === []) {
        return 'EASYCO_MODULES must be a JSON list of {"package", "constraint", "repository": {"type", "url"}}.';
    }

    $out = [];
    foreach ($list as $i => $item) {
        $n = 'EASYCO_MODULES['.$i.']';
        $package = is_array($item) ? ($item['package'] ?? null) : null;
        $constraint = $item['constraint'] ?? null;
        $type = $item['repository']['type'] ?? null;
        $url = $item['repository']['url'] ?? null;

        if (! is_string($package) || preg_match('~^[a-z0-9]([_.-]?[a-z0-9]+)*/[a-z0-9](([_.]|-{1,2})?[a-z0-9]+)*$~', $package) !== 1) {
            return $n.': "package" must be a composer name like vendor/name.';
        }
        if (! is_string($constraint) || trim($constraint) === '' || preg_match('#^[A-Za-z0-9 .,@|^~*<>=!_+-]+$#', $constraint) !== 1) {
            return $n.': "constraint" must be a composer version constraint like ^1.0.';
        }
        if (! in_array($type, ['vcs', 'path'], true) || ! is_string($url) || trim($url) === '' || preg_match('~[\x00-\x1f]~', $url) === 1) {
            return $n.': "repository" needs a "type" of vcs or path and a "url".';
        }
        if (preg_match('~^[a-z][a-z0-9+.-]*://[^/@]*@~i', $url) === 1) {
            return $n.': the repository url must not carry credentials; give them to composer through COMPOSER_AUTH or auth.json.';
        }
        $out[] = ['package' => $package, 'constraint' => trim($constraint), 'type' => $type, 'url' => $url];
    }

    return $out;
}

/** @param list<array{package: string, constraint: string, type: string, url: string}> $modules @param list<string> $composerArgs */
function run(string $root, array $modules, array $composerArgs): int
{
    $json = $root.'/composer.modules.json';
    $lock = $root.'/composer.modules.lock';

    $composer = json_decode((string) file_get_contents($root.'/composer.json'), true);
    if (! is_array($composer)) {
        return fail(2, 'composer.json is not readable JSON.');
    }

    $repositories = $composer['repositories'] ?? [];
    $isList = is_array($repositories) && array_is_list($repositories);
    foreach ($modules as $i => $module) {
        $entry = ['type' => $module['type'], 'url' => $module['url']];
        // a path package is mirrored (copied), never symlinked: vendor/ must stay valid wherever it is copied to
        $module['type'] === 'path' ? $entry['options'] = ['symlink' => false] : null;
        $isList ? $repositories[] = $entry : $repositories['easyco-module-'.$i] = $entry;
        $composer['require'][$module['package']] = $module['constraint'];
    }
    $composer['repositories'] = $repositories;
    ksort($composer['require']);

    if (! copy($root.'/composer.lock', $lock) || file_put_contents($json, encode($composer)) === false) {
        return fail(6, 'could not write composer.modules.json / composer.modules.lock.');
    }

    $discard = static function () use ($json, $lock): void {
        @unlink($json);
        @unlink($lock);
    };

    // 1. resolve ONLY: a partial update (the new requirements; every other package stays as locked), no install, no scripts
    $names = array_map(static fn (array $m): string => $m['package'], $modules);
    // the platform flags (--ignore-platform-reqs, --ignore-platform-req=ext-x) go to BOTH calls, or the resolution would refuse what the install accepts; nothing else is forwarded to it
    $platform = array_values(array_filter($composerArgs, static fn (string $a): bool => $a === '--ignore-platform-reqs' || str_starts_with($a, '--ignore-platform-req=')));
    $status = composer($root, ['update', ...$names, '--no-install', '--no-scripts', '--no-interaction', '--no-audit', ...$platform]);
    if ($status !== 0) {
        $discard();

        return fail(4, 'composer could not resolve the modules; nothing was installed.');
    }

    $problems = check((array) json_decode((string) file_get_contents($root.'/composer.lock'), true), (array) json_decode((string) file_get_contents($lock), true), $names);
    if ($problems !== []) {
        $discard();
        foreach ($problems as $problem) {
            say('REFUSED: '.$problem);
        }

        return fail(5, 'the modules were not installed (see above); vendor/ is unchanged.');
    }

    // 2. install exactly that lock; the module's own scripts never run
    $status = composer($root, ['install', '--no-scripts', '--no-interaction', '--prefer-dist', ...$composerArgs]);
    if ($status !== 0) {
        return fail(6, 'composer install failed.');
    }

    say('Installed: '.implode(', ', $names).'. A plain `composer install` returns vendor/ to the core-only state.');

    return 0;
}

/**
 * What the resolution may change: ONLY the listed packages.
 *
 * @param  array<string, mixed>  $before  composer.lock
 * @param  array<string, mixed>  $after  composer.modules.lock
 * @param  list<string>  $listed
 * @return list<string> the reasons to refuse (empty = fine)
 */
function check(array $before, array $after, array $listed): array
{
    $index = static function (array $lock): array {
        $all = [];
        foreach (['packages', 'packages-dev'] as $section) {
            foreach ((array) ($lock[$section] ?? []) as $package) {
                if (is_array($package) && isset($package['name'])) {
                    $all[(string) $package['name']] = $package + ['_dev' => $section === 'packages-dev'];
                }
            }
        }

        return $all;
    };

    // The core's OWN packages (path repositories, packages/EasyCo/*) are the working tree itself: composer names their version after the checked-out git branch
    // ("dev-main" in the lock, "dev-feature/x" on a branch, something else inside Docker where there is no .git). That is not a change of a dependency.
    $isPath = static fn (array $package): bool => ($package['dist']['type'] ?? null) === 'path';
    $old = $index($before);
    $new = $index($after);
    $problems = [];

    foreach ($new as $name => $package) {
        if (in_array($name, $listed, true)) {
            continue;
        }
        if (! isset($old[$name])) {
            $problems[] = 'the resolution would also add "'.$name.'" (a module may only add itself).';
        } elseif (! ($isPath($old[$name]) && $isPath($package)) && (($old[$name]['version'] ?? null) !== ($package['version'] ?? null) || ($old[$name]['dist']['reference'] ?? null) !== ($package['dist']['reference'] ?? null))) {
            $problems[] = 'the resolution would change the locked package "'.$name.'" ('.($old[$name]['version'] ?? '?').' -> '.($package['version'] ?? '?').').';
        }
    }
    foreach ($old as $name => $_) {
        if (! isset($new[$name])) {
            $problems[] = 'the resolution would remove "'.$name.'".';
        }
    }

    foreach ($listed as $name) {
        $package = $new[$name] ?? null;
        if ($package === null) {
            $problems[] = '"'.$name.'" is not in the resolved lock.';

            continue;
        }
        if (($package['type'] ?? 'library') !== MODULE_TYPE) {
            $problems[] = '"'.$name.'" is of type "'.($package['type'] ?? 'library').'", not "'.MODULE_TYPE.'".';
        }
        if (! empty($package['scripts'])) {
            $problems[] = '"'.$name.'" declares composer scripts; a module must not.';
        }
        if (in_array($package['type'] ?? '', ['composer-plugin', 'composer-installer'], true) || isset($package['require']['composer-plugin-api']) || isset($package['extra']['class'])) {
            $problems[] = '"'.$name.'" is or needs a composer plugin; a module must not.';
        }
        if (! empty($package['bin'])) {
            $problems[] = '"'.$name.'" ships executables (bin); a module must not.';
        }
    }

    return $problems;
}

/** @param list<string> $args */
function composer(string $root, array $args): int
{
    $bin = getenv('EASYCO_COMPOSER') ?: 'composer';
    $command = $bin;
    foreach ($args as $arg) {
        $command .= ' '.escapeshellarg($arg);
    }

    $out = tempnam(sys_get_temp_dir(), 'ecm');
    $env = getenv();
    $env['COMPOSER'] = 'composer.modules.json';
    $env['COMPOSER_NO_INTERACTION'] = '1';
    // a stray `COMPOSER_AUTH` stays as the caller set it: composer reads it itself (but a blank one is dropped: composer rejects it as malformed)
    if (isset($env['COMPOSER_AUTH']) && trim((string) $env['COMPOSER_AUTH']) === '') {
        unset($env['COMPOSER_AUTH']);
    }

    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $out, 'a']], $pipes, $root, $env);
    if (! is_resource($process)) {
        say('could not start composer ("'.$bin.'"); set EASYCO_COMPOSER to its path.');

        return 1;
    }
    fclose($pipes[0]);
    $status = proc_close($process);

    echo redact((string) file_get_contents($out), secrets());
    @unlink($out);

    return $status;
}

/** @return list<string> every value of COMPOSER_AUTH: only used to MASK them in composer's output */
function secrets(): array
{
    $auth = getenv('COMPOSER_AUTH');
    $found = [];
    $walk = static function (mixed $value) use (&$walk, &$found): void {
        if (is_array($value)) {
            array_map($walk, $value);
        } elseif (is_string($value) && strlen($value) >= 4) {
            $found[] = $value;
        }
    };
    $walk(is_string($auth) ? json_decode($auth, true) : null);

    return $found;
}

/** @param list<string> $secrets */
function redact(string $text, array $secrets): string
{
    foreach ($secrets as $secret) {
        $text = str_replace($secret, '***', $text);
    }
    $text = (string) preg_replace('~(?i)(authorization:\s*)\S+(\s+\S+)?~', '$1***', $text);
    $text = (string) preg_replace('~\b(gh[pousr]_|github_pat_|glpat-|xox[abpr]-)[A-Za-z0-9_\-]{8,}~', '***', $text);
    $text = (string) preg_replace('~(://)[^/@\s:]+:[^/@\s]+@~', '$1***@', $text);

    return $text;
}

/** @param array<string, mixed> $data */
function encode(array $data): string
{
    return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
}

function say(string $line): void
{
    fwrite(STDOUT, $line."\n");
}

function fail(int $code, string $message): int
{
    fwrite(STDERR, $message."\n");

    return $code;
}
