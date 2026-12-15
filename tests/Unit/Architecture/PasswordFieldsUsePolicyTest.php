<?php

namespace Tests\Unit\Architecture;

use PhpToken;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * STAFF-fix-1 (validation-architecture.md §3 «Password strength», §6 «passwords»): every Filament field that writes a STAFF or
 * CUSTOMER password uses the shared PasswordPolicy through App\Rules\PasswordRule, with its audience (`PasswordRule::staff(` /
 * `PasswordRule::customer(`). A password field with no rule, or with its own min/regex, fails here.
 *
 * Read off the source with PHP's own tokenizer, in app/ and packages/EasyCo/* /src: a form field is every `X::make(...)` chain that
 * calls `->password(` or whose name contains «password» (a TextInput: Filament has no other password component). The full list is pinned with what each field is (staff, customer, or
 * `other`: a credential for an outside service such as a courier API or SMTP, not an account password), so a new password field
 * is looked at and classified here rather than slipping by. The way RepeatableReadCallersTest pins its call sites.
 */
class PasswordFieldsUsePolicyTest extends TestCase
{
    /** file => [the field's make() argument, as written => staff | customer | other] */
    private const KNOWN_FIELDS = [
        // STAFF-2 «Моят профил»: the new password is the staff password and uses the rule; the current password is only CHECKED against the stored one and the repeat only compared with the new one
        'app/Filament/Pages/MyProfile.php' => ["'current_password'" => 'other', "'new_password'" => 'staff', "'new_password_confirmation'" => 'other'],
        'app/Filament/Pages/Settings/CouriersSettings.php' => ['$path' => 'other'],       // a courier API secret
        'app/Filament/Pages/Settings/MailSettings.php' => ['$field->name' => 'other'],    // the SMTP password
        'app/Filament/Resources/StaffResource.php' => ["'password'" => 'staff'],
    ];

    private const RULE_OF = [
        'staff' => 'PasswordRule::staff(',
        'customer' => 'PasswordRule::customer(',
    ];

    public function test_the_password_fields_are_the_known_ones(): void
    {
        $found = [];

        foreach ($this->fields() as $field) {
            $found[$field['file']][$field['name']] = self::KNOWN_FIELDS[$field['file']][$field['name']] ?? 'UNCLASSIFIED';
        }

        ksort($found);
        $known = self::KNOWN_FIELDS;
        ksort($known);

        $this->assertSame($known, $found, 'a password field was added or removed: classify it in KNOWN_FIELDS (a staff or customer password must use PasswordRule)');
    }

    public function test_every_staff_and_customer_password_field_uses_the_shared_policy_rule(): void
    {
        $fields = $this->fields();
        $this->assertNotEmpty($fields, 'the scan found no password field at all: the scanner is broken');

        $wrong = [];

        foreach ($fields as $field) {
            $kind = self::KNOWN_FIELDS[$field['file']][$field['name']] ?? null;

            if (! isset(self::RULE_OF[$kind])) {
                continue;
            }

            if (! str_contains($field['chain'], self::RULE_OF[$kind])) {
                $wrong[] = "{$field['file']}:{$field['line']} {$field['name']} ({$kind}) does not call ".self::RULE_OF[$kind].'...)';
            }

            foreach (['->minLength(', '->maxLength(', '->length(', '->regex(', "'min:", "'max:", 'Password::'] as $ownRule) {
                if (str_contains($field['chain'], $ownRule)) {
                    $wrong[] = "{$field['file']}:{$field['line']} {$field['name']} has its own rule {$ownRule}: the policy is the only one";
                }
            }
        }

        $this->assertSame([], $wrong);
    }

    /** The rule has no check of its own: it asks PasswordPolicy and only maps the code to a message. */
    public function test_password_rule_delegates_to_the_policy(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3).'/app/Rules/PasswordRule.php');

        $this->assertSame(1, substr_count($source, 'PasswordPolicy::problem($'));
        $this->assertSame(0, preg_match_all('/strlen\(|mb_strlen\(|preg_match\(|common-passwords/', $source));
    }

    /** The scanner itself, on a sample. */
    public function test_the_scanner_finds_password_fields_and_their_chain(): void
    {
        $sample = <<<'PHP'
            <?php
            class Sample {
                public function form(): array {
                    return [
                        TextInput::make('name')->required(),
                        TextInput::make('password')->password()->rule(fn (Get $get) => PasswordRule::staff($get('email'))),
                        TextInput::make('new_password')->minLength(8),
                        TextInput::make($key)->label('x')->password(),
                        Action::make('removePassword')->action(fn () => 1),
                    ];
                }
            }
            PHP;

        $fields = array_map(
            static fn (array $f): string => $f['name'].' '.(str_contains($f['chain'], 'PasswordRule::staff(') ? 'rule' : 'none'),
            $this->fieldsIn(PhpToken::tokenize($sample), 'sample.php'),
        );

        $this->assertSame(["'password' rule", "'new_password' none", '$key none'], $fields);
    }

    // ---- the scanner ----------------------------------------------------------------------------------------------------------

    /** @return list<array{file: string, line: int, name: string, chain: string}> */
    private function fields(): array
    {
        $root = dirname(__DIR__, 3);
        $fields = [];

        foreach (array_merge([$root.'/app'], glob($root.'/packages/EasyCo/*/src', GLOB_ONLYDIR) ?: []) as $dir) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
                if (! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }

                $source = (string) file_get_contents($file->getPathname());

                if (! str_contains($source, 'Filament\\') || stripos($source, 'password') === false) {
                    continue;
                }

                $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
                array_push($fields, ...$this->fieldsIn(PhpToken::tokenize($source), $relative));
            }
        }

        return $fields;
    }

    /**
     * Every `TextInput::make(<arg>)...` chain (Filament has no other component that takes a password): from `make` to the `,` `;` `]` or `)` that ends it at its own depth. A field when the chain calls
     * `->password(` or its argument contains «password».
     *
     * @param  list<PhpToken>  $all
     * @return list<array{file: string, line: int, name: string, chain: string}>
     */
    private function fieldsIn(array $all, string $file): array
    {
        $tokens = array_values(array_filter($all, static fn (PhpToken $t): bool => ! $t->isIgnorable()));
        $fields = [];

        foreach ($tokens as $i => $token) {
            if ($token->text !== 'make' || ($tokens[$i - 1]->text ?? null) !== '::' || ($tokens[$i + 1]->text ?? null) !== '('
                || ! str_ends_with($tokens[$i - 2]->text ?? '', 'TextInput')) {
                continue;
            }

            // the make() argument as written, up to its first comma
            $name = '';

            for ($j = $i + 2, $depth = 0; isset($tokens[$j]); $j++) {
                $text = $tokens[$j]->text;

                if ($depth === 0 && in_array($text, [')', ','], true)) {
                    break;
                }

                $depth += in_array($text, ['(', '[', '{'], true) ? 1 : (in_array($text, [')', ']', '}'], true) ? -1 : 0);
                $name .= $text;
            }

            // the whole chain, from make( to the token that ends it at its own depth
            $chain = '';

            for ($j = $i + 1, $depth = 0; isset($tokens[$j]); $j++) {
                $text = $tokens[$j]->text;

                if ($depth === 0 && in_array($text, [',', ';', ')', ']', '}'], true)) {
                    break;
                }

                $depth += in_array($text, ['(', '[', '{'], true) ? 1 : (in_array($text, [')', ']', '}'], true) ? -1 : 0);
                $chain .= $text;
            }

            $isField = str_contains($chain, '->password(') || stripos($name, 'password') !== false;

            if ($isField) {
                $fields[] = ['file' => $file, 'line' => $token->line, 'name' => $name, 'chain' => $chain];
            }
        }

        return $fields;
    }
}
