<?php

namespace Tests\Unit\Architecture;

use PhpToken;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * STAFF-fix-1.1: every Filament table column, filter and form field in app/Filament and packages/EasyCo/* /src has an explicit
 * label from a lang key. Without one Filament derives the label from the attribute name, in English («Created at», «Slug»), and the
 * Bulgarian admin shows it as is.
 *
 * Read off the source with PHP's own tokenizer. A component is every `X::make(` whose X is imported from (or written in full as)
 * Filament\Forms\Components\*, Filament\Tables\Columns\* or Filament\Tables\Filters\*, plus the app's own field MediaPicker. Not
 * components with a label: Hidden, Repeater\TableColumn (its make() argument IS the header, so that argument must be the lang call),
 * the RichEditor tools and the column layouts.
 *
 * Its label counts as «from a lang key» when, in the component's own chain:
 *  - `->label(...)` contains __( / trans( / trans_choice( ; or
 *  - `->label($var)` / `->label($var(...))` and the same file assigns `$var = ...` with one of those calls (a local helper such as
 *    `$label = static fn (string $name): string => __('design.home.tiles.settings.'.$name)`); or
 *  - `->hiddenLabel()`: no label is shown at all.
 * Everything else is listed in EXCEPTIONS with its reason, the way RepeatableReadCallersTest pins its call sites; a stale exception
 * fails too.
 */
class AdminLabelsTest extends TestCase
{
    /** file => ["Class make(argument)" => reason] */
    private const EXCEPTIONS = [
        'app/Filament/Design/Zones/ProductSummaryZone.php' => [
            "Select make('id')" => 'the single field of a ->simple() repeater: Filament shows no label for it, the repeater has one',
        ],
        'app/Filament/Resources/MeasurementTemplateResource.php' => [
            "Select make('measure_id')" => 'the single field of a ->simple() repeater: Filament shows no label for it, the repeater has one',
        ],
        'app/Filament/Pages/Settings/CookieSettingsPage.php' => [
            'Textarea make("texts.{$locale}.{$key}")' => 'labelled on the next statement: $field->label(__(\'cookies_admin.text_fields.\'.$key))',
            'TextInput make("texts.{$locale}.{$key}")' => 'labelled on the next statement: $field->label(__(\'cookies_admin.text_fields.\'.$key))',
        ],
        'app/Filament/Resources/OrderResource/PaymentReceiptDialog.php' => [
            'DatePicker make($name)' => 'dayField(): the label is a parameter, both callers pass __(\'orders.receipt.record.received_on\')',
        ],
        'app/Filament/Resources/OrderResource.php' => [
            "IconColumn make('attention')" => "deliberately no header ('') over the small attention marker; its tooltip says what it is",
        ],
        'app/Filament/Resources/ProductResource.php' => [
            "Filter make('attribute_usage')" => "the drill-down filter from the attributes list, deliberately without a label ('')",
        ],
        'app/Filament/Resources/ShippingMethodResource.php' => [
            "TextInput make('rates.'.\$code)" => 'one field per shipping class: the label is the class name the merchant typed',
        ],
        'app/Filament/Resources/ProductResource/Pages/EditVariableProduct.php' => [
            'Select make("axis_value_{$definitionId}")' => 'one field per variation axis: the label is the attribute name the merchant typed',
        ],
    ];

    private const NAMESPACES = ['Filament\\Forms\\Components\\', 'Filament\\Tables\\Columns\\', 'Filament\\Tables\\Filters\\'];

    private const OWN_FIELDS = ['App\\Filament\\Forms\\Components\\MediaPicker'];

    /** never carry a label of their own */
    private const NOT_LABELLED = [
        'Filament\\Forms\\Components\\Hidden',
        'Filament\\Forms\\Components\\RichEditor\\',
        'Filament\\Tables\\Columns\\Layout\\',
        'Filament\\Tables\\Columns\\Summarizers\\',
    ];

    private const TABLE_COLUMN = 'Filament\\Forms\\Components\\Repeater\\TableColumn';

    /** a call of __( / trans( / trans_choice( as a function, not as a method (`->trans(`, `::trans(`) */
    private const LANG_CALL = '/(?<!->)(?<!::)(?<![\w$])(__|trans|trans_choice)\(/';

    public function test_every_column_filter_and_field_has_a_label_from_a_lang_key(): void
    {
        $components = $this->components();
        $this->assertGreaterThan(300, count($components), 'the scan found too few components: the scanner is broken');

        $wrong = [];

        foreach ($components as $c) {
            if (! $c['ok'] && ! isset(self::EXCEPTIONS[$c['file']][$c['key']])) {
                $wrong[] = "{$c['file']}:{$c['line']} {$c['key']} has no ->label(__(…)): Filament would show «{$c['default']}»";
            }
        }

        $this->assertSame([], $wrong, 'give each one ->label(__(\'<file>.fields.<name>\')), or list it in EXCEPTIONS with a reason');
    }

    public function test_every_exception_is_still_needed(): void
    {
        $found = [];

        foreach ($this->components() as $c) {
            if (! $c['ok']) {
                $found[$c['file']][$c['key']] = true;
            }
        }

        $stale = [];

        foreach (self::EXCEPTIONS as $file => $keys) {
            foreach (array_keys($keys) as $key) {
                if (! isset($found[$file][$key])) {
                    $stale[] = "{$file} {$key}";
                }
            }
        }

        $this->assertSame([], $stale, 'these exceptions no longer match an unlabelled component: remove them');
    }

    /** The scanner itself, on a sample. */
    public function test_the_scanner_tells_a_lang_label_from_a_missing_one(): void
    {
        $sample = <<<'PHP'
            <?php
            use Filament\Forms\Components\TextInput;
            use Filament\Forms\Components\Hidden;
            use Filament\Forms\Components\Repeater\TableColumn as RepeaterTableColumn;
            use Filament\Tables\Columns\TextColumn;
            use Filament\Actions\Action;
            class Sample {
                public function a(): array {
                    $label = static fn (string $n): string => __('x.'.$n);
                    return [
                        TextColumn::make('name')->label(__('x.name'))->searchable(),
                        TextColumn::make('created_at')->dateTime(),
                        TextInput::make('city')->label($label('city')),
                        TextInput::make('code')->label($other),
                        TextInput::make('slug')->hiddenLabel(),
                        TextInput::make('note')->label('Note'),
                        \Filament\Tables\Filters\Filter::make('active'),
                        Hidden::make('token'),
                        Action::make('save'),
                        RepeaterTableColumn::make(__('x.qty')),
                        RepeaterTableColumn::make('Qty'),
                    ];
                }
            }
            PHP;

        $result = array_map(
            static fn (array $c): string => $c['key'].' '.($c['ok'] ? 'ok' : 'MISSING «'.$c['default'].'»'),
            $this->componentsIn($sample, 'sample.php'),
        );

        $this->assertSame([
            "TextColumn make('name') ok",
            "TextColumn make('created_at') MISSING «Created at»",
            "TextInput make('city') ok",
            "TextInput make('code') MISSING «Code»",
            "TextInput make('slug') ok",
            "TextInput make('note') MISSING «Note»",
            "Filter make('active') MISSING «Active»",
            "RepeaterTableColumn make(__('x.qty')) ok",
            "RepeaterTableColumn make('Qty') MISSING «'Qty'»",
        ], $result);
    }

    // ---- the scanner ----------------------------------------------------------------------------------------------------------

    /** @return list<array{file: string, line: int, key: string, ok: bool, default: string}> */
    private function components(): array
    {
        static $cache = null;

        if ($cache !== null) {
            return $cache;
        }

        $root = dirname(__DIR__, 3);
        $components = [];

        foreach (array_merge([$root.'/app/Filament'], glob($root.'/packages/EasyCo/*/src', GLOB_ONLYDIR) ?: []) as $dir) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
                if (! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }

                $source = (string) file_get_contents($file->getPathname());

                if (! str_contains($source, 'Filament\\')) {
                    continue;
                }

                $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
                array_push($components, ...$this->componentsIn($source, $relative));
            }
        }

        return $cache = $components;
    }

    /** @return list<array{file: string, line: int, key: string, ok: bool, default: string}> */
    private function componentsIn(string $source, string $file): array
    {
        $imports = $this->imports($source);
        $tokens = array_values(array_filter(PhpToken::tokenize($source), static fn (PhpToken $t): bool => ! $t->isIgnorable()));
        $langVariables = $this->langVariables($tokens);
        $components = [];

        foreach ($tokens as $i => $token) {
            if ($token->text !== 'make' || ($tokens[$i - 1]->text ?? null) !== '::' || ($tokens[$i + 1]->text ?? null) !== '(' || ! isset($tokens[$i - 2])) {
                continue;
            }

            $written = $tokens[$i - 2]->text;
            $class = str_starts_with($written, '\\') ? ltrim($written, '\\') : ($imports[$written] ?? null);

            if ($class === null || ! $this->isLabelled($class)) {
                continue;
            }

            $argument = $this->until($tokens, $i + 2, [')', ',']);
            $chain = $this->until($tokens, $i + 1, [',', ';', ')', ']', '}']);
            $short = $written[0] === '\\' ? substr($written, strrpos($written, '\\') + 1) : $written;

            if ($class === self::TABLE_COLUMN) {
                $ok = preg_match(self::LANG_CALL, $argument) === 1;
                $default = $argument;
            } else {
                $ok = $this->hasLangLabel($chain, $langVariables);
                $default = $this->filamentDefault($argument);
            }

            $components[] = ['file' => $file, 'line' => $token->line, 'key' => "{$short} make({$argument})", 'ok' => $ok, 'default' => $default];
        }

        return $components;
    }

    private function isLabelled(string $class): bool
    {
        foreach (self::NOT_LABELLED as $prefix) {
            if ($class === $prefix || (str_ends_with($prefix, '\\') && str_starts_with($class, $prefix))) {
                return false;
            }
        }

        if ($class === self::TABLE_COLUMN || in_array($class, self::OWN_FIELDS, true)) {
            return true;
        }

        foreach (self::NAMESPACES as $namespace) {
            if (str_starts_with($class, $namespace)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, true> $langVariables */
    private function hasLangLabel(string $chain, array $langVariables): bool
    {
        if (str_contains($chain, '->hiddenLabel(')) {
            return true;
        }

        $offset = 0;

        while (($at = strpos($chain, '->label(', $offset)) !== false) {
            $argument = $this->balanced($chain, $at + strlen('->label('));
            $offset = $at + 1;

            if (preg_match(self::LANG_CALL, $argument) === 1) {
                return true;
            }

            if (preg_match('/\A(\$\w+)(\(.*\))?\z/s', $argument, $m) === 1 && isset($langVariables[$m[1]])) {
                return true;
            }
        }

        return false;
    }

    /**
     * `$var` => true when the file assigns it something that calls a lang function (up to the `;`).
     *
     * @param  list<PhpToken>  $tokens
     * @return array<string, true>
     */
    private function langVariables(array $tokens): array
    {
        $variables = [];

        foreach ($tokens as $i => $token) {
            if ($token->is(T_VARIABLE) && ($tokens[$i + 1]->text ?? null) === '=') {
                $value = '';

                for ($j = $i + 2; isset($tokens[$j]) && $tokens[$j]->text !== ';'; $j++) {
                    $value .= $tokens[$j]->text;
                }

                if (preg_match(self::LANG_CALL, $value) === 1) {
                    $variables[$token->text] = true;
                }
            }
        }

        return $variables;
    }

    /** the text from $at up to the first of $stops at depth 0 */
    private function until(array $tokens, int $at, array $stops): string
    {
        $text = '';

        for ($j = $at, $depth = 0; isset($tokens[$j]); $j++) {
            $t = $tokens[$j]->text;

            if ($depth === 0 && in_array($t, $stops, true)) {
                break;
            }

            $depth += in_array($t, ['(', '[', '{'], true) || $tokens[$j]->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES]) ? 1 : (in_array($t, [')', ']', '}'], true) ? -1 : 0);
            $text .= $t;
        }

        return $text;
    }

    /** the text inside the parenthesis opened just before $from */
    private function balanced(string $text, int $from): string
    {
        $depth = 1;

        for ($k = $from; $k < strlen($text); $k++) {
            $depth += $text[$k] === '(' ? 1 : ($text[$k] === ')' ? -1 : 0);

            if ($depth === 0) {
                return substr($text, $from, $k - $from);
            }
        }

        return substr($text, $from);
    }

    /** what Filament shows without a label: the last segment of the name, snake/kebab to words, first letter up */
    private function filamentDefault(string $argument): string
    {
        if (preg_match('/\A[\'"]([\w.\-]+)[\'"]\z/', $argument, $m) !== 1) {
            return $argument;
        }

        $name = substr($m[1], (int) strrpos('.'.$m[1], '.'));

        return ucfirst(str_replace(['-', '_'], ' ', $name));
    }

    /** @return array<string, string> short name (or alias) => class */
    private function imports(string $source): array
    {
        preg_match_all('/^use\s+([\w\\\\]+)(?:\s+as\s+(\w+))?\s*;/m', $source, $matches, PREG_SET_ORDER);
        $imports = [];

        foreach ($matches as $m) {
            $imports[($m[2] ?? '') !== '' ? $m[2] : substr($m[1], (int) strrpos('\\'.$m[1], '\\'))] = $m[1];
        }

        return $imports;
    }
}
