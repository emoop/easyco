<?php

namespace App\Modules\Check;

use App\Modules\ModulePanelSanitizer;
use App\Support\Scan\PackageSourceScanner;
use ReflectionClassConstant;
use ReflectionMethod;

/**
 * VAL-2e: the panel views of a module (module-api.md §8.5, §9), read as TEXT before the module is ever released: what the core's panel profile (`ModulePanelSanitizer`) would
 * remove or drop is found in the source of the view, with its line. The sanitiser stays the authority at run time; this tells the author early what will not survive.
 *
 * WHICH VIEWS. A panel is bound in the module's provider as `$app->bind(CarrierRegistration::panelKey('x'), fn () => 'ns::view')`. The check reads every `panelKey(` statement of the
 * module's PHP for a view name `ns::view`, finds the folder `loadViewsFrom(<path>, 'ns')` names (or `resources/views`), and checks that view and the views it `@include`s from the same
 * namespace. The module's admin pages are NOT panels (they are Filament/Livewire pages: Alpine, buttons and forms are right there) and are not checked.
 *
 * WHAT IS CHECKED, per element and attribute of the Blade text (Blade comments, `{{ }}`, `{!! !!}`, `@php` and `@directive(...)` are blanked first, line breaks kept):
 *   panel.style    a `<style>` element, or a `style` attribute
 *   panel.element  an element the sanitiser drops (`<button>`, `<form>`, `<script>`, `<iframe>`, `<img>`, `<svg>`, … = ModulePanelSanitizer::DROP)
 *   panel.alpine   an Alpine attribute: `x-*`, `@event`, `:attribute`
 *   panel.handler  an event handler attribute (`onclick`, …)
 *   panel.class    a class token that is not in ModulePanelSanitizer::CLASSES
 *   panel.wire     `wire:model` bound to anything but `voucherInput.<name>`, and every other `wire:*`
 *
 * LIMITS (stated plainly): a class or a wire value built by a Blade expression cannot be read: it is a NOTE, and the sanitiser decides at run time. A view bound by a name the PHP does
 * not spell out (built from pieces) is not found; the check then says it found no panel. It reads text: it does not render the view.
 */
final class PanelViewChecker
{
    /**
     * @param  array<string, string>  $sources  relative path => PHP source of the module's `src/` (and anything else the provider may be in)
     * @return array{findings: list<Finding>, views: int, panelViews: int}
     */
    public function check(string $root, array $sources): array
    {
        $findings = [];
        $bound = $this->boundViews($sources);
        $viewDirs = $this->viewFolders($root, $sources);
        $queue = [];
        $seen = [];

        foreach ($bound as [$name, $file, $line]) {
            [$namespace, $view] = explode('::', $name, 2);
            $path = $this->viewPath($root, $viewDirs, $namespace, $view);

            if ($path === null) {
                $findings[] = new Finding('panel.view-missing', $file, $line, 'the panel view "'.$name.'" is bound here but no file of the module holds it (looked for '.$view.'.blade.php in the folder "'.$namespace.'" names)');

                continue;
            }

            $queue[] = [$namespace, $path];
        }

        if ($bound === []) {
            $findings[] = new Finding('panel.none', '', 0, 'no panel view is bound with CarrierRegistration::panelKey() in the module\'s PHP: the panel checks were skipped', Finding::NOTE);
        }

        while ($queue !== []) {
            [$namespace, $path] = array_shift($queue);

            if (isset($seen[$path])) {
                continue;
            }
            $seen[$path] = true;

            $text = (string) file_get_contents($path);
            $relative = ltrim(str_replace('\\', '/', substr($path, strlen($root))), '/');

            array_push($findings, ...$this->checkBlade($text, $relative));

            foreach ($this->includes($text) as $included) {
                [$ns, $name] = str_contains($included, '::') ? explode('::', $included, 2) : [$namespace, $included];
                $next = $ns === $namespace ? $this->viewPath($root, $viewDirs, $ns, $name) : null;

                if ($next !== null) {
                    $queue[] = [$namespace, $next];
                }
            }
        }

        return ['findings' => $findings, 'views' => count($seen), 'panelViews' => count($bound)];
    }

    // ---- which views -------------------------------------------------------------------------------------------------------------------

    /** @param array<string, string> $sources @return list<array{0: string, 1: string, 2: int}> view name, file, line of every `panelKey(` statement's `ns::view` */
    private function boundViews(array $sources): array
    {
        $out = [];

        foreach ($sources as $file => $source) {
            $tokens = PackageSourceScanner::significant($source);
            $constants = PackageSourceScanner::constants($tokens);

            foreach ($tokens as $i => $token) {
                if (! $token->is(T_STRING) || $token->text !== 'panelKey' || ($tokens[$i + 1]->text ?? '') !== '(') {
                    continue;
                }

                for ($j = $i; isset($tokens[$j]) && $tokens[$j]->text !== ';'; $j++) {
                    $name = $tokens[$j]->is(T_CONSTANT_ENCAPSED_STRING) ? substr($tokens[$j]->text, 1, -1) : (in_array($tokens[$j]->text, ['self', 'static'], true) && ($tokens[$j + 1]->text ?? '') === '::' ? ($constants[$tokens[$j + 2]->text ?? ''] ?? null) : null);

                    if ($name !== null && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]*::[A-Za-z0-9][A-Za-z0-9_.\/-]*$/D', $name) === 1) {
                        $out[$name.'|'.$file] = [$name, $file, $tokens[$j]->line];
                    }
                }
            }
        }

        return array_values($out);
    }

    /** @param array<string, string> $sources @return array<string, string> namespace => absolute folder, from `loadViewsFrom(<path>, 'ns')` */
    private function viewFolders(string $root, array $sources): array
    {
        $folders = [];

        foreach ($sources as $file => $source) {
            $tokens = PackageSourceScanner::significant($source);

            foreach ($tokens as $i => $token) {
                if (! $token->is(T_STRING) || $token->text !== 'loadViewsFrom' || ($tokens[$i + 1]->text ?? '') !== '(') {
                    continue;
                }

                $close = PackageSourceScanner::matching($tokens, $i + 1);
                $depth = 0;
                $comma = null;

                for ($j = $i + 2; $j < ($close ?? $i + 2); $j++) {
                    if (in_array($tokens[$j]->text, ['(', '[', '{'], true)) {
                        $depth++;
                    } elseif (in_array($tokens[$j]->text, [')', ']', '}'], true)) {
                        $depth--;
                    } elseif ($depth === 0 && $tokens[$j]->text === ',') {
                        $comma = $j;

                        break;
                    }
                }

                if ($comma === null || ! ($tokens[$comma + 1] ?? null)?->is(T_CONSTANT_ENCAPSED_STRING)) {
                    continue;
                }

                $namespace = substr($tokens[$comma + 1]->text, 1, -1);
                $pathText = '';
                $levels = 0;
                $usesDir = false;

                for ($j = $i + 2; $j < $comma; $j++) {
                    if ($tokens[$j]->is(T_CONSTANT_ENCAPSED_STRING)) {
                        $pathText .= substr($tokens[$j]->text, 1, -1);
                    } elseif ($tokens[$j]->is(T_DIR)) {
                        $usesDir = true;
                    } elseif ($tokens[$j]->text === 'dirname' && ($tokens[$j + 1]->text ?? '') === '(') {
                        $levels++;
                    }
                }

                $base = $root.'/'.dirname($file);
                $folder = $usesDir ? $base : $root;

                for ($n = 0; $n < $levels; $n++) {
                    $folder = dirname($folder);
                }

                $resolved = realpath($folder.'/'.ltrim($pathText, '/'));

                if ($resolved !== false && str_starts_with(str_replace('\\', '/', $resolved), str_replace('\\', '/', (string) realpath($root)))) {
                    $folders[$namespace] = str_replace('\\', '/', $resolved);
                }
            }
        }

        return $folders;
    }

    /** @param array<string, string> $folders */
    private function viewPath(string $root, array $folders, string $namespace, string $view): ?string
    {
        $folder = $folders[$namespace] ?? str_replace('\\', '/', $root).'/resources/views';

        foreach (['.blade.php', '.php'] as $extension) {
            $path = $folder.'/'.str_replace('.', '/', $view).$extension;

            if (is_file($path)) {
                return $path;
            }
        }

        return null;
    }

    /** @return list<string> the view names `@include('x')`, `@includeIf`, `@includeWhen(cond, 'x')`, `@includeUnless`, `@includeFirst(['x'])` name literally */
    private function includes(string $text): array
    {
        preg_match_all('/@include(?:If|When|Unless|First)?\s*\(([^)]*)\)/', $text, $matches);
        $names = [];

        foreach ($matches[1] as $arguments) {
            preg_match_all('/[\'"]([A-Za-z0-9_.:-]+)[\'"]/', $arguments, $literals);
            array_push($names, ...$literals[1]);
        }

        return $names;
    }

    // ---- one view ------------------------------------------------------------------------------------------------------------------------

    /** @return list<Finding> */
    public function checkBlade(string $text, string $file): array
    {
        $findings = [];
        $clean = $this->blank($text);
        $drop = (new ReflectionClassConstant(ModulePanelSanitizer::class, 'DROP'))->getValue();
        $classes = ModulePanelSanitizer::CLASSES;

        preg_match_all('/<([a-zA-Z][a-zA-Z0-9:._-]*)((?:"[^"]*"|\'[^\']*\'|[^>"\'])*)>/s', $clean, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        foreach ($tags as $tag) {
            $element = strtolower($tag[1][0]);
            $line = substr_count($clean, "\n", 0, $tag[0][1]) + 1;

            if ($element === 'style') {
                $findings[] = new Finding('panel.style', $file, $line, '<style> is removed from a panel: use the kit\'s classes (module-api.md §9)');
            } elseif (in_array($element, $drop, true)) {
                $findings[] = new Finding('panel.element', $file, $line, '<'.$element.'> is dropped from a panel by the core (a panel is plain fields bound to voucherInput.*; the create action is the core\'s)');
            }

            foreach ($this->attributes($tag[2][0]) as [$name, $value]) {
                $lower = strtolower($name);

                if ($lower === 'style') {
                    $findings[] = new Finding('panel.style', $file, $line, 'a style attribute is removed from a panel: use the kit\'s classes (module-api.md §9)');
                } elseif (str_starts_with($lower, 'x-') || str_starts_with($lower, '@') || (str_starts_with($lower, ':') && ! str_starts_with($element, 'x-'))) {
                    $findings[] = new Finding('panel.alpine', $file, $line, 'the Alpine attribute "'.$name.'" is removed from a panel (no JavaScript in a panel)');
                } elseif (preg_match('/^on[a-z]+$/', $lower) === 1) {
                    $findings[] = new Finding('panel.handler', $file, $line, 'the event handler "'.$name.'" is removed from a panel');
                } elseif (str_starts_with($lower, 'wire:')) {
                    $findings = [...$findings, ...$this->wire($lower, $value, $file, $line)];
                } elseif ($lower === 'class') {
                    $findings = [...$findings, ...$this->classTokens((string) $value, $classes, $file, $line)];
                }
            }
        }

        return $findings;
    }

    /** @return list<Finding> */
    private function wire(string $name, ?string $value, string $file, int $line): array
    {
        if (preg_match('/^wire:model(\.[^.]+)*$/D', $name) !== 1) {
            return [new Finding('panel.wire', $file, $line, '"'.$name.'" is removed from a panel: only wire:model on voucherInput.<name> is kept')];
        }

        if ($value !== null && str_contains($value, '__BLADE__')) {
            return [new Finding('panel.wire', $file, $line, 'the value of "'.$name.'" is built by a Blade expression: the core keeps it only when it is voucherInput.<name>, and this check cannot read it', Finding::NOTE)];
        }

        // the sanitiser's own rule (its modifiers, its voucherInput.<name> shape): asked, not copied
        if ((new ReflectionMethod(ModulePanelSanitizer::class, 'wireModel'))->invoke(null, $name, (string) $value) !== true) {
            return [new Finding('panel.wire', $file, $line, '"'.$name.'="'.($value ?? '').'"" is removed from a panel: wire:model is kept only with the modifiers live, blur, lazy, number, boolean, debounce or throttle, bound to voucherInput.<name> (letters, digits, underscore)')];
        }

        return [];
    }

    /**
     * @param  list<string>  $kit
     * @return list<Finding>
     */
    private function classTokens(string $value, array $kit, string $file, int $line): array
    {
        $out = [];

        if (str_contains($value, '__BLADE__')) {
            $out[] = new Finding('panel.class', $file, $line, 'a class built by a Blade expression cannot be read by this check: the core keeps only the kit\'s classes (module-api.md §9.1)', Finding::NOTE);
            $value = str_replace('__BLADE__', ' ', $value);
        }

        foreach (preg_split('/\s+/', trim($value), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
            if (! in_array($token, $kit, true)) {
                $out[] = new Finding('panel.class', $file, $line, 'the class "'.$token.'" is not in the panel kit and is removed (ModulePanelSanitizer::CLASSES, module-api.md §9.1)');
            }
        }

        return $out;
    }

    /** @return list<array{0: string, 1: ?string}> name and value of every attribute of a tag's attribute text */
    private function attributes(string $text): array
    {
        preg_match_all('/([^\s"\'<>\/=]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+)))?/', $text, $matches, PREG_SET_ORDER);
        $out = [];

        foreach ($matches as $m) {
            if ($m[1] === '__BLADE__') {
                continue;
            }

            $value = ($m[2] ?? '') !== '' ? $m[2] : (($m[3] ?? '') !== '' ? $m[3] : (($m[4] ?? '') !== '' ? $m[4] : null));
            $out[] = [$m[1], $value ?? (isset($m[2]) || isset($m[3]) ? '' : null)];
        }

        return $out;
    }

    /** The Blade text with everything that is not HTML blanked (`__BLADE__` for an expression, spaces for the rest) and every line break kept, so a line number stays true. */
    private function blank(string $text): string
    {
        $keepBreaks = static fn (string $piece, string $with): string => $with.str_repeat("\n", substr_count($piece, "\n"));

        $text = preg_replace_callback('/\{\{--.*?--\}\}/s', static fn (array $m): string => $keepBreaks($m[0], ' '), $text) ?? $text;
        $text = preg_replace_callback('/@php(?!\s*\()\b.*?@endphp/s', static fn (array $m): string => $keepBreaks($m[0], ' '), $text) ?? $text;
        $text = preg_replace_callback('/\{!!.*?!!\}|\{\{.*?\}\}/s', static fn (array $m): string => $keepBreaks($m[0], '__BLADE__'), $text) ?? $text;

        $text = preg_replace_callback('/@[A-Za-z_]+\s*\((?:[^()]|\((?:[^()]|\([^()]*\))*\))*\)/s', static fn (array $m): string => $keepBreaks($m[0], '__BLADE__'), $text) ?? $text;

        // the directives that take no parentheses (`@else`, `@endif`, …) may stand inside a tag: they are Blade, not Alpine
        return preg_replace('/@(?:else|endif|endunless|endisset|endempty|empty|endauth|endguest|endforeach|endforelse|endfor|endwhile|endswitch|default|once|endonce|break|continue|endcan|endcannot|endenv|endproduction)\b(?![\w.:-])/', '__BLADE__', $text) ?? $text;
    }
}
