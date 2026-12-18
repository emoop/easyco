<?php

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * SEC-5e (F11): Filament's built-in actions (Delete, Edit, View, Create, DeleteBulk …) allow everyone when there is no policy, and this project has none. So every
 * one of them in app/Filament is tied to a permission, in one of two ways:
 *  - it lives in a Resource (the Resource file, or a file in its folder: Pages, RelationManagers) that uses AuthorizesViaStaffPermission, which answers the
 *    Resource's get*AuthorizationResponse() from the staff permission (AuthorizesViaStaffPermissionTest); or
 *  - the call carries `->authorize(…)`, `->visible(…)` or `->hidden(…)` itself (a custom Page, a widget, a Design zone).
 * A built-in action that is neither fails here. The scanner is BuiltInActionScanner, checked by its own self-test below.
 */
class BuiltInActionsAreAuthorizedTest extends TestCase
{
    private const TRAIT = 'AuthorizesViaStaffPermission';

    public function test_every_built_in_action_in_the_panel_is_tied_to_a_permission(): void
    {
        $root = dirname(__DIR__, 3);
        $violations = [];
        $seen = 0;

        foreach ($this->phpFilesUnder($root.'/app/Filament') as $file) {
            $relative = str_replace('\\', '/', substr($file, strlen($root) + 1));
            $source = (string) file_get_contents($file);
            $hits = BuiltInActionScanner::scan($source);
            $seen += count($hits);

            if ($hits === [] || $this->resourceUsesTheTrait($root, $relative)) {
                continue;
            }

            foreach ($hits as $hit) {
                if (! $hit['tied']) {
                    $violations[] = "{$relative}:{$hit['line']} {$hit['action']}::make() has neither ->authorize(), ->visible() nor ->hidden(), and is not in a Resource that uses ".self::TRAIT;
                }
            }
        }

        $this->assertGreaterThan(20, $seen, 'the scan found the panel\'s built-in actions (a scanner that finds none proves nothing)');
        $this->assertSame([], $violations, implode("\n", $violations));
    }

    public function test_the_trait_answers_filaments_authorization_responses_for_every_ability_it_uses(): void
    {
        $root = dirname(__DIR__, 3);
        $trait = (string) file_get_contents($root.'/app/Filament/Concerns/AuthorizesViaStaffPermission.php');

        $this->assertStringContainsString('public static function getAuthorizationResponse(', $trait, 'the trait answers Filament\'s get*AuthorizationResponse() through the root method');

        foreach (['viewAny', 'create', 'update', 'view', 'delete', 'deleteAny'] as $ability) {
            $this->assertStringContainsString("'{$ability}'", $trait, "the ability {$ability} is mapped to a permission");
        }
    }

    // ---- the scanner's own self-test -------------------------------------------------------------------------------------------------------

    public function test_the_scanner_flags_a_bare_built_in_action(): void
    {
        $hits = BuiltInActionScanner::scan("<?php\nreturn [\n    DeleteAction::make(),\n    \\Filament\\Actions\\EditAction::make()->label('x'),\n];");

        $this->assertCount(2, $hits);
        $this->assertSame([false, false], array_column($hits, 'tied'));
        $this->assertSame(['DeleteAction', 'EditAction'], array_column($hits, 'action'));
        $this->assertSame([3, 4], array_column($hits, 'line'));
    }

    public function test_the_scanner_accepts_a_tie_anywhere_in_the_chain_of_that_call_only(): void
    {
        $hits = BuiltInActionScanner::scan(<<<'PHP'
        <?php
        $a = [
            DeleteAction::make()
                ->label(__('x (y)'))
                ->requiresConfirmation(fn () => (function (): bool { return true; })())
                ->authorize(fn (): bool => $this->may()),
            ViewAction::make(),
            EditAction::make()->visible(fn (): bool => true)->color('x'),
            CreateAction::make()->hidden(),
            DeleteBulkAction::make()->authorizeAny(['a', 'b']),
        ];
        PHP);

        $this->assertSame(['DeleteAction' => true, 'ViewAction' => false, 'EditAction' => true, 'CreateAction' => true, 'DeleteBulkAction' => true], array_column($hits, 'tied', 'action'));
        $this->assertSame(['label', 'requiresConfirmation', 'authorize'], $hits[0]['chain']);
    }

    public function test_the_scanner_ignores_comments_class_references_and_other_actions(): void
    {
        $hits = BuiltInActionScanner::scan(<<<'PHP'
        <?php
        // DeleteAction::make() in a comment
        /** EditAction::make() in a docblock */
        $x = $action instanceof DeleteAction;
        $y = Action::make('custom');
        $z = BulkAction::make('mass');
        $k = DeleteAction::class;
        PHP);

        $this->assertSame([], $hits);
    }

    public function test_the_scanner_does_not_take_a_tie_of_the_next_statement(): void
    {
        $hits = BuiltInActionScanner::scan("<?php\n\$a = DeleteAction::make();\n\$b = Action::make('x')->visible(fn () => true);");

        $this->assertFalse($hits[0]['tied']);
    }

    // ---------------------------------------------------------------------------------------------------------------------------------------------------

    /** the Resource that owns the file (itself, or the folder it is in) uses the trait */
    private function resourceUsesTheTrait(string $root, string $relative): bool
    {
        if (preg_match('#^app/Filament/Resources/(\w+Resource)(?:\.php|/)#', $relative, $m) !== 1) {
            return false;
        }

        $resource = $root.'/app/Filament/Resources/'.$m[1].'.php';

        return is_file($resource) && str_contains((string) file_get_contents($resource), 'use '.self::TRAIT.';');
    }

    /** @return list<string> */
    private function phpFilesUnder(string $directory): array
    {
        $files = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $file->getExtension() === 'php' && $files[] = $file->getPathname();
        }

        sort($files);

        return $files;
    }
}
