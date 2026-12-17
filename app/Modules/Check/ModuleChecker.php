<?php

namespace App\Modules\Check;

use App\Support\Scan\PackageSourceScanner;
use EasyCo\Modules\ComposerModuleSource;
use EasyCo\Modules\ModuleApiRange;
use InvalidArgumentException;

/**
 * VAL-2e: `php artisan easyco:check-module <path>`. Checks a module's folder against the module API BEFORE it is released. STATIC ONLY: it reads text (PHP's tokenizer, a regular
 * expression over a template, composer.json). It never loads, includes, autoloads or runs a line of the module's code; the only classes it reflects are the CORE's own.
 *
 * The rules (RULES is the list the document and the tests read):
 *   1. api.class, api.member   every class and member of the core the module's `src/` uses is in the module-api.md list (CoreUseScanner: one scanner, here and in the core's tests)
 *   2. table.write, table.schema, table.read   no raw write or schema change on a core table (CoreTableChecker, on `src/` and `database/`)
 *   3. panel.*                 the panel views stay inside what the core's panel profile keeps (PanelViewChecker)
 *   4. manifest.api-range      the manifest's requiresModuleApi() parses and fits this core's module_api (read from the file, never by calling the manifest)
 *   5. composer.type           composer.json says `"type": "easyco-module"`
 *
 * What passes is not a certificate: the check cannot see a name built from pieces, a call through the container, a template, or what a module does at run time. The API, the
 * review and the licence are the fence for a package from outside; this tool tells an author early what the core would refuse or what the list does not promise.
 */
final class ModuleChecker
{
    /** rule id => what it says (the tests and module-api.md §13 list them) */
    public const RULES = [
        'api.class' => 'a class of the core that module-api.md does not list',
        'api.member' => 'a member (method, constant, property, enum case) of a core class that module-api.md does not list',
        'table.write' => 'a direct write to a core table',
        'table.schema' => 'a schema change on a core table',
        'table.read' => 'a direct read of a core table',
        'panel.style' => 'a <style> element or a style attribute in a panel view',
        'panel.element' => 'an element the panel profile drops (button, form, script, iframe, img, svg, …)',
        'panel.alpine' => 'an Alpine attribute (x-*, @event, :attribute) in a panel view',
        'panel.handler' => 'an event handler attribute (onclick, …) in a panel view',
        'panel.class' => 'a class outside the panel kit (ModulePanelSanitizer::CLASSES)',
        'panel.wire' => 'wire:model not bound to voucherInput.<name>, or another wire:* attribute',
        'panel.view-missing' => 'a panel view that is bound but not found',
        'manifest.api-range' => 'requiresModuleApi() is not a range, does not fit this core, or cannot be read from the file',
        'composer.type' => 'composer.json is missing, unreadable, or its type is not easyco-module',
    ];

    public function __construct(
        private readonly string $coreRoot,
        private readonly string $moduleApi,
        private readonly ?ModuleApiList $api = null,
    ) {}

    public function check(string $path): CheckReport
    {
        $root = realpath($path);

        if ($root === false || ! is_dir($root)) {
            throw new InvalidArgumentException('"'.$path.'" is not a folder.');
        }

        $root = str_replace('\\', '/', $root);
        $api = $this->api ?? ModuleApiList::read($this->coreRoot.'/packages/EasyCo/documents/module-api.md');
        $scanner = new CoreUseScanner($api);
        $tables = new CoreTableChecker($this->coreRoot);

        $src = $this->phpFiles($root, ['src']);
        $database = $this->phpFiles($root, ['database']);
        $findings = [];

        // 1: the API list
        foreach ($src as $file => $source) {
            $scan = $scanner->scan($source);

            foreach ($scan['uses'] as $use) {
                if ($use->listed) {
                    continue;
                }

                $findings[] = $use->member === null
                    ? new Finding('api.class', $file, $use->line, $use->class.' is a class of the core that module-api.md does not list: it is private to the core (module-api.md §2, rule 4)')
                    : new Finding('api.member', $file, $use->line, $use->label().' is not in the module-api.md list: only the listed members are promised'.($use->inferred ? ' (the type of the receiver is not written in the source; it was taken from the member\'s name: type the variable to make this certain)' : ''));
            }
        }

        // 2: the core's tables
        foreach ([...$src, ...$database] as $file => $source) {
            array_push($findings, ...$tables->check($source, $file));
        }

        // 3: the panel views
        $panel = (new PanelViewChecker)->check($root, $src);
        array_push($findings, ...$panel['findings']);

        // 4 and 5: the manifest and composer.json
        array_push($findings, ...$this->composerAndManifest($root));

        usort($findings, static fn (Finding $a, Finding $b): int => [$b->isError(), $a->file, $a->line, $a->rule] <=> [$a->isError(), $b->file, $b->line, $b->rule]);

        return new CheckReport($root, $this->moduleApi, $findings, ['php_files' => count($src) + count($database), 'views' => $panel['views'], 'panel_views' => $panel['panelViews']]);
    }

    /** @param list<string> $directories @return array<string, string> relative path => source (no `vendor`, no `tests`) */
    private function phpFiles(string $root, array $directories): array
    {
        $out = [];

        foreach ($directories as $directory) {
            if (! is_dir($root.'/'.$directory)) {
                continue;
            }

            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/'.$directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->getExtension() === 'php' && ! str_ends_with($file->getFilename(), '.blade.php')) {
                    $out[ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($root))), '/')] = (string) file_get_contents($file->getPathname());
                }
            }
        }

        ksort($out);

        return $out;
    }

    /** @return list<Finding> */
    private function composerAndManifest(string $root): array
    {
        $text = is_file($root.'/composer.json') ? (string) file_get_contents($root.'/composer.json') : null;
        $json = $text === null ? null : json_decode($text, true);

        if (! is_array($json)) {
            return [new Finding('composer.type', 'composer.json', 0, $text === null ? 'composer.json is missing' : 'composer.json is not valid JSON')];
        }

        $findings = [];

        if (($json['type'] ?? null) !== ComposerModuleSource::TYPE) {
            $findings[] = new Finding('composer.type', 'composer.json', 0, 'the composer type is '.(is_string($json['type'] ?? null) ? '"'.$json['type'].'"' : 'not set').', it must be "'.ComposerModuleSource::TYPE.'"');
        }

        $class = $json['extra'][ComposerModuleSource::TYPE]['manifest'] ?? null;

        if (! is_string($class) || $class === '') {
            $findings[] = new Finding('manifest.api-range', 'composer.json', 0, 'extra.easyco-module.manifest does not name the manifest class: its requiresModuleApi() cannot be found');

            return $findings;
        }

        $file = $this->manifestFile($root, ltrim($class, '\\'), is_array($json['autoload']['psr-4'] ?? null) ? $json['autoload']['psr-4'] : []);

        if ($file === null) {
            $findings[] = new Finding('manifest.api-range', 'composer.json', 0, 'the manifest class '.$class.' is not under a psr-4 path of composer.json: its file was not found');

            return $findings;
        }

        $relative = ltrim(substr($file, strlen($root)), '/');
        [$range, $line] = $this->declaredRange((string) file_get_contents($file));

        if ($range === null) {
            $findings[] = new Finding('manifest.api-range', $relative, $line, 'requiresModuleApi() must return a string literal (or a constant of the class) so that it can be read without running the module');
        } elseif (! ModuleApiRange::isValid($range)) {
            $findings[] = new Finding('manifest.api-range', $relative, $line, '"'.$range.'" is not a version range (^1.0, ~1.2 or 1.0)');
        } elseif (! ModuleApiRange::satisfies($range, $this->moduleApi)) {
            $findings[] = new Finding('manifest.api-range', $relative, $line, 'asks for module API '.$range.', this core has '.$this->moduleApi.': the core would refuse to register the module');
        }

        return $findings;
    }

    /** @param array<string, mixed> $psr4 */
    private function manifestFile(string $root, string $class, array $psr4): ?string
    {
        foreach ($psr4 as $prefix => $directory) {
            $directory = is_array($directory) ? ($directory[0] ?? null) : $directory;

            if (! is_string($directory) || ! str_starts_with($class, (string) $prefix)) {
                continue;
            }

            $candidate = $root.'/'.trim($directory, '/').'/'.str_replace('\\', '/', substr($class, strlen((string) $prefix))).'.php';

            if (is_file($candidate)) {
                return str_replace('\\', '/', $candidate);
            }
        }

        return null;
    }

    /** @return array{0: ?string, 1: int} the literal `requiresModuleApi()` returns, and its line */
    private function declaredRange(string $source): array
    {
        $tokens = PackageSourceScanner::significant($source);
        $constants = PackageSourceScanner::constants($tokens);

        foreach ($tokens as $i => $token) {
            if (! $token->is(T_FUNCTION) || ($tokens[$i + 1]->text ?? '') !== 'requiresModuleApi') {
                continue;
            }

            for ($j = $i; isset($tokens[$j]); $j++) {
                if ($tokens[$j]->is(T_RETURN)) {
                    return [PackageSourceScanner::literal($tokens, $j + 1, $constants), $tokens[$j]->line];
                }

                if ($tokens[$j]->text === '}') {
                    break;
                }
            }

            return [null, $token->line];
        }

        return [null, 0];
    }
}
