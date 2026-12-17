<?php

namespace Tests\Unit\Architecture;

use App\Support\Scan\PackageSourceScanner;
use PHPUnit\Framework\TestCase;

/**
 * SEC-5c (validation-architecture.md §3.3, «a staff member or a role»): every write of a staff member or a role goes through
 * App\Services\Staff\StaffAdministration, which checks the acting staff member's rights, keeps one active administrator and refuses one's own
 * role change. Read off PHP's tokenizer, in app/, routes/, database/ and packages/EasyCo/ * /src (a package's own Persistence/ folder is the repository itself):
 *  - `->save(<argument>)` in a file that names StaffRepository or RoleRepository (a repository saves an aggregate; a model's own `->save()` takes none);
 *  - the aggregates' mutators `->changeRole(`, `->changePasswordHash(`, `->deactivate(`, `->reactivate(`, `->rename(`, `->updatePermissions(` in a file that imports
 *    EasyCo\Staff\Staff or EasyCo\Staff\Role;
 *  - their factories `Staff::create(`, `Role::create(`, `Role::createSystemRole(` in such a file.
 * The full list is pinned: a new site fails here until it goes through the writer or is classified on purpose.
 * Direct writes of the tables are RawTableWriteTest's.
 */
class StaffWriteDoorTest extends TestCase
{
    /** file => sorted list of the staff / role write sites found there */
    private const KNOWN_SITES = [
        // THE door
        'app/Services/Staff/StaffAdministration.php' => [
            'Role::create', 'Role::rename', 'Role::updatePermissions', 'RoleRepository::save', 'RoleRepository::save', 'Staff::changePasswordHash', 'Staff::changePasswordHash', 'Staff::changeRole', 'Staff::create',
            'Staff::deactivate', 'Staff::reactivate', 'StaffRepository::save', 'StaffRepository::save', 'StaffRepository::save',
        ],
        // (changePasswordHash and one save twice: updateStaff() sets a password on a member's row, changeOwnPassword() on the actor's own, STAFF-2)
        // the seeder of the system roles (it runs when the application is installed or updated, with no panel user)
        'packages/EasyCo/Staff/src/Seeders/StaffSystemRolesSeeder.php' => ['Role::createSystemRole', 'RoleRepository::save'],
    ];

    public function test_the_staff_and_role_write_sites_are_the_known_ones(): void
    {
        $found = [];

        foreach (PackageSourceScanner::sources(dirname(__DIR__, 3), ['app', 'routes', 'database', 'packages/EasyCo/*/src']) as $path => $source) {
            if (PackageSourceScanner::isPersistence($path)) {
                continue;
            }

            $sites = $this->sitesIn($source);

            if ($sites !== []) {
                sort($sites);
                $found[$path] = $sites;
            }
        }

        ksort($found);
        $known = self::KNOWN_SITES;
        ksort($known);

        $this->assertArrayHasKey('app/Services/Staff/StaffAdministration.php', $found, 'the scan found no write in StaffAdministration: the scanner is broken');
        $this->assertSame($known, $found, 'a staff member or a role is written outside App\Services\Staff\StaffAdministration. Call the writer (it checks the actor\'s rights, keeps one active administrator and refuses one\'s own role change), or classify the new site in KNOWN_SITES');
    }

    /** The scanner itself, on samples. */
    public function test_the_scanner_finds_each_kind_of_site_and_ignores_the_rest(): void
    {
        $sample = <<<'PHP'
            <?php
            namespace App\Sample;

            use EasyCo\Staff\Contracts\StaffRepository;
            use EasyCo\Staff\Contracts\RoleRepository;
            use EasyCo\Staff\Role;
            use EasyCo\Staff\Staff;

            class Sample
            {
                public function __construct(private StaffRepository $staff, private RoleRepository $roles) {}

                public function a(Staff $member, Role $role): void
                {
                    $member->changeRole($role);
                    $member->deactivate();
                    $member->reactivate();
                    $member->changePasswordHash('x');
                    $role->rename('x');
                    $role->updatePermissions([]);
                    $this->staff->save($member);
                    app(RoleRepository::class)->save($role);
                    $new = Staff::create('a@b.c', 'h', 'n', $role);
                    $r = Role::create('x', []);
                    $s = Role::createSystemRole('x', []);
                    $this->staff->findById('1');
                    $this->staff->countActive();
                    $model->save();
                    // $member->deactivate(); Staff::create('x');
                    $text = '$member->deactivate()';
                }
            }
            PHP;

        $sites = $this->sitesIn($sample);
        sort($sites);

        $this->assertSame([
            'Role::create', 'Role::createSystemRole', 'Role::rename', 'Role::updatePermissions', 'RoleRepository::save', 'Staff::changePasswordHash', 'Staff::changeRole', 'Staff::create',
            'Staff::deactivate', 'Staff::reactivate', 'StaffRepository::save',
        ], $sites);

        // a file that names neither the repositories nor the aggregates: `->save($x)`, `->deactivate()` and `Role::create(` there are other things
        $other = <<<'PHP'
            <?php
            namespace App\Sample;

            use EasyCo\Promotions\Promotion;
            use EasyCo\Address\AddressRepository;

            class Other
            {
                public function a(Promotion $promotion, AddressRepository $addresses): void
                {
                    $promotion->deactivate();
                    $promotion->rename('x');
                    $addresses->save($promotion);
                    Role::create('x', []);
                }
            }
            PHP;

        $this->assertSame([], $this->sitesIn($other));
    }

    /** @return list<string> */
    private function sitesIn(string $source): array
    {
        $tokens = PackageSourceScanner::significant($source);
        $text = implode(' ', array_map(static fn (\PhpToken $t): string => $t->text, $tokens));
        $namesRepository = preg_match('/\b(Eloquent)?(Staff|Role)Repository\b/', $text) === 1;
        $namesAggregate = preg_match('/EasyCo\\\\Staff\\\\(Staff|Role)\b/', $text) === 1 || preg_match('/^\s*<\?php\s+namespace EasyCo\\\\Staff\b/', $text) === 1;
        $sites = [];

        foreach ($tokens as $i => $token) {
            // ->method(
            if ($token->is(T_OBJECT_OPERATOR) && ($tokens[$i + 2]->text ?? null) === '(') {
                $method = $tokens[$i + 1]->text;

                if ($method === 'save' && $namesRepository && ($tokens[$i + 3]->text ?? ')') !== ')') {
                    $sites[] = $this->repositoryOf($tokens, $i).'::save';
                } elseif ($namesAggregate && in_array($method, ['changeRole', 'changePasswordHash', 'deactivate', 'reactivate'], true)) {
                    $sites[] = 'Staff::'.$method;
                } elseif ($namesAggregate && in_array($method, ['rename', 'updatePermissions'], true)) {
                    $sites[] = 'Role::'.$method;
                }
            }

            // Staff::create( / Role::create( / Role::createSystemRole(
            if ($namesAggregate && $token->is(T_STRING) && ($tokens[$i + 1]->text ?? null) === '::' && ($tokens[$i + 3]->text ?? null) === '(') {
                $method = $tokens[$i + 2]->text ?? '';

                if (($token->text === 'Staff' && $method === 'create') || ($token->text === 'Role' && in_array($method, ['create', 'createSystemRole'], true))) {
                    $sites[] = $token->text.'::'.$method;
                }
            }
        }

        return $sites;
    }

    /** @param list<\PhpToken> $tokens the repository a `->save(` is called on, by its name or the type it is declared with: StaffRepository unless the receiver says Role */
    private function repositoryOf(array $tokens, int $arrow): string
    {
        $receiver = $tokens[$arrow - 1] ?? null;
        $name = '';

        if ($receiver !== null && $receiver->text === ')' && ($tokens[$arrow - 2]->text ?? '') === 'class') {
            $name = (string) ($tokens[$arrow - 4]->text ?? '');   // app(RoleRepository::class)->
        } elseif ($receiver !== null) {
            $name = $receiver->text;                              // $this->roles-> / $roleRepository->
        }

        return stripos($name, 'role') !== false ? 'RoleRepository' : 'StaffRepository';
    }
}
