<?php

namespace Tests\Unit\Architecture;

use Tests\TestCase;

/**
 * SEC-ACC (validation-architecture.md §3.1, «Account row writes»): a customer account row is written by the Account domain — its entity (`changeEmail`, `changePasswordHash`,
 * `verifyEmail`, `register`) and `AccountRepository::save()` — and by nothing else in `app/` and the other packages. This test names every other place that still writes the model
 * (`forceFill`, `->save()`, `update(`, `delete(`, `create(` … in a source that names `AccountModel`), with the reason. The email change and the password change are NOT in the list: they
 * go through the domain. (The direct writes of the TABLES `customer_accounts`, `account_tokens` … by name are pinned in `RawTableWriteTest`.) The scanner is tested on its own, further down.
 */
class AccountWriteDoorTest extends TestCase
{
    use ValueDoorSources;

    /** file => the writes it may hold, and why. */
    private const PINNED = [
        'app/Http/Controllers/Api/AccountVerificationController.php' => 1, // the verification write is CONDITIONAL on the state the link and the password were checked against (one UPDATE … WHERE … = 1); the repository has no conditional write
        'packages/EasyCo/Account/src/Security/AccountSessionVersion.php' => 1, // the session-version bump is one atomic `session_version + 1` that ends the other sessions; part of the Account package, pinned in RawTableWriteTest too
    ];

    public function test_an_account_row_is_written_only_by_the_account_domain(): void
    {
        $found = [];

        foreach ($this->doorSources() as $path => $source) {
            if (str_starts_with($path, 'packages/EasyCo/Account/src/Persistence/')) {
                continue; // the repository IS the door
            }

            $hits = ValueDoorScanner::accountWrites($source);

            if ($hits !== []) {
                $found[$path] = count($hits);
            }
        }

        ksort($found);

        $this->assertSame(self::PINNED, $found, 'the account model is written outside the Account domain: go through Account (changeEmail / changePasswordHash / verifyEmail) and AccountRepository::save()');
    }

    public function test_the_email_change_and_the_password_change_use_the_repository(): void
    {
        foreach (['AccountEmailController', 'AccountPasswordController'] as $controller) {
            $source = (string) file_get_contents(base_path("app/Http/Controllers/Api/$controller.php"));

            $this->assertStringContainsString('AccountRepository', $source, "$controller does not use the repository");
            $this->assertStringNotContainsString('forceFill', $source, "$controller writes the account model itself");
        }
    }

    // ---- the scanner ----

    public function test_the_scanner_finds_each_write_of_the_model(): void
    {
        $source = <<<'PHP'
        <?php
        use EasyCo\Account\Persistence\Eloquent\AccountModel;
        $account = AccountModel::query()->find(1);
        $account->forceFill(['password' => $hash])->save();
        $account->save();
        AccountModel::query()->whereKey(1)->update(['email' => 'x']);
        AccountModel::query()->where('id', 1)->delete();
        AccountModel::create([]);
        PHP;

        $what = array_column(ValueDoorScanner::accountWrites($source), 'what');

        $this->assertSame([
            'forceFill',
            '->save() on the account model',
            '->save() on the account model',
            '->update( on AccountModel',
            '->delete( on AccountModel',
            '->create( on AccountModel',
        ], $what);
    }

    public function test_the_scanner_leaves_a_repository_call_and_other_sources_alone(): void
    {
        $with = <<<'PHP'
        <?php
        use EasyCo\Account\Persistence\Eloquent\AccountModel;
        $row = AccountModel::query()->where('email', $e)->first();
        $this->accounts->save($entity);
        $order->save();
        $x = AccountModel::query()->count();
        PHP;

        $this->assertSame([], ValueDoorScanner::accountWrites($with));
        $this->assertSame([], ValueDoorScanner::accountWrites("<?php\n\$a->forceFill([]);\n\$a->update([]);\n"), 'a source that does not name the account model is not read');
    }
}
