<?php

namespace Tests\Feature\Security;

use App\Filament\Pages\Auth\AdminLogin;
use App\Security\Lockout\AdminLoginLockout;
use App\Security\Lockout\CustomerLoginLockout;
use App\Security\Lockout\OwnPasswordLockout;
use App\Security\SecurityMode;
use EasyCo\Staff\Contracts\PasswordHasher as StaffPasswordHasher;
use EasyCo\Staff\Contracts\RoleRepository;
use EasyCo\Staff\Contracts\StaffRepository;
use EasyCo\Staff\Seeders\StaffSystemRolesSeeder;
use EasyCo\Staff\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Tests\Feature\Account\Concerns\DrivesAccountApi;
use Tests\TestCase;

/**
 * SEC-5e (F9): the login lockout blocks by default and has TWO counters: per (account, IP) and per account alone, for staff and customers alike.
 * Neither counter nor its lock says whether the account exists, and the reset-password path is outside the lockout.
 */
class AccountLockoutCounterTest extends TestCase
{
    use DrivesAccountApi;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->driveAccountApi();
        config(['security.mode' => 'block', 'ratelimits.registration' => 100]);
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        Carbon::setTestNow(Carbon::parse('2026-12-11 10:00:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** failures of ONE account from `$addresses` different addresses (one each: no single address ever reaches its own 5) */
    private function failFromManyAddresses(object $lockout, string $email, int $addresses): void
    {
        for ($i = 1; $i <= $addresses; $i++) {
            $lockout->recordFailure($email, '203.0.113.'.$i);
        }
    }

    private function staff(string $email): void
    {
        $role = app(RoleRepository::class)->findSystemRoleByName('Product Entry');

        if ($role === null) {
            app(StaffSystemRolesSeeder::class)->run(app(RoleRepository::class));
            $role = app(RoleRepository::class)->findSystemRoleByName('Product Entry');
        }

        app(StaffRepository::class)->save(Staff::create($email, app(StaffPasswordHasher::class)->hash('right-password'), 'Test Staff', $role));
    }

    private function adminSubmit(string $email, string $password): ?string
    {
        Auth::guard('staff')->logout();

        $test = Livewire::test(AdminLogin::class)->fillForm(['email' => $email, 'password' => $password])->call('authenticate');

        return $test->errors()->get('data.email')[0] ?? null;
    }

    // ---- the mode ------------------------------------------------------------------------------------------------------------------

    public function test_the_lockout_blocks_unless_the_mode_is_set_to_log_explicitly(): void
    {
        foreach ([null, 'block', 'anything-else', '', 'Log'] as $mode) {
            config(['security.mode' => $mode]);
            $this->assertTrue(SecurityMode::blocks(), 'mode '.var_export($mode, true));
        }

        config(['security.mode' => 'log']);
        $this->assertFalse(SecurityMode::blocks());
    }

    public function test_the_shipped_defaults_say_block(): void
    {
        $root = dirname(__DIR__, 3);

        $this->assertStringContainsString("env('SECURITY_MODE', 'block')", (string) file_get_contents($root.'/config/security.php'));
        $this->assertStringContainsString('SECURITY_MODE: ${SECURITY_MODE:-block}', (string) file_get_contents($root.'/docker-compose.yml'));
        $this->assertMatchesRegularExpression('/^SECURITY_MODE=block$/m', (string) file_get_contents($root.'/.env.example'));
    }

    // ---- the per-account counter: staff -----------------------------------------------------------------------------------------------

    public function test_twenty_failures_from_different_addresses_lock_a_staff_account_and_the_answer_is_the_generic_one(): void
    {
        $this->staff('owner@example.com');
        $lockout = app(AdminLoginLockout::class);

        $wrong = $this->adminSubmit('owner@example.com', 'wrong-password');
        $this->assertNotNull($wrong);

        // 19 more from 19 other addresses: not locked yet (each address has ONE failure, the account has 20 with the first)
        $this->failFromManyAddresses($lockout, 'owner@example.com', 18);
        $this->assertSame(0, $lockout->lockedFor('owner@example.com', '198.51.100.9'), '19 failures: no lock');

        $lockout->recordFailure('owner@example.com', '203.0.113.200');
        $this->assertEqualsWithDelta(600, $lockout->lockedFor('owner@example.com', '198.51.100.9'), 2, 'the 20th starts the 10 minute lock, for an address that never failed');

        $locked = $this->adminSubmit('owner@example.com', 'right-password');
        $this->assertSame($wrong, $locked, 'the same message as a wrong password');
        $this->assertFalse(Auth::guard('staff')->check());

        Carbon::setTestNow(Carbon::now()->addSeconds(601));
        $this->assertNull($this->adminSubmit('owner@example.com', 'right-password'));
        $this->assertTrue(Auth::guard('staff')->check());
    }

    public function test_the_account_steps_are_ten_minutes_one_hour_then_a_day(): void
    {
        $lockout = app(AdminLoginLockout::class);

        $this->failFromManyAddresses($lockout, 'steps@example.com', 20);
        $this->assertEqualsWithDelta(600, $lockout->lockedFor('steps@example.com', '198.51.100.1'), 2);

        Carbon::setTestNow(Carbon::now()->addSeconds(601));
        $this->failFromManyAddresses($lockout, 'steps@example.com', 20);
        $this->assertEqualsWithDelta(3600, $lockout->lockedFor('steps@example.com', '198.51.100.1'), 2);

        Carbon::setTestNow(Carbon::now()->addSeconds(3601));
        $this->failFromManyAddresses($lockout, 'steps@example.com', 20);
        $this->assertEqualsWithDelta(86400, $lockout->lockedFor('steps@example.com', '198.51.100.1'), 2);
    }

    public function test_the_pair_counter_still_locks_one_address_after_five_failures_and_the_account_stays_open_for_others(): void
    {
        $lockout = app(AdminLoginLockout::class);

        for ($i = 0; $i < 5; $i++) {
            $lockout->recordFailure('pair@example.com', '203.0.113.7');
        }

        $this->assertEqualsWithDelta(300, $lockout->lockedFor('pair@example.com', '203.0.113.7'), 2);
        $this->assertSame(0, $lockout->lockedFor('pair@example.com', '203.0.113.8'), 'another address is not locked by the pair counter');
    }

    public function test_a_success_clears_both_counters(): void
    {
        $lockout = app(AdminLoginLockout::class);
        $this->failFromManyAddresses($lockout, 'ok@example.com', 10);
        $lockout->recordSuccess('ok@example.com', '203.0.113.1');

        // 10 earlier failures were cleared: 19 more do not reach 20
        $this->failFromManyAddresses($lockout, 'ok@example.com', 19);
        $this->assertSame(0, $lockout->lockedFor('ok@example.com', '198.51.100.1'));
    }

    public function test_log_mode_does_not_refuse_a_locked_account(): void
    {
        $this->staff('owner@example.com');
        $this->failFromManyAddresses(app(AdminLoginLockout::class), 'owner@example.com', 20);

        config(['security.mode' => 'log']);
        $this->assertNull($this->adminSubmit('owner@example.com', 'right-password'));
    }

    // ---- no account enumeration -------------------------------------------------------------------------------------------------------

    public function test_a_name_nobody_has_locks_exactly_like_a_real_account(): void
    {
        $this->staff('owner@example.com');
        $lockout = app(AdminLoginLockout::class);

        $this->failFromManyAddresses($lockout, 'owner@example.com', 20);
        $this->failFromManyAddresses($lockout, 'nobody@example.com', 20);

        $this->assertSame($lockout->lockedFor('owner@example.com', '198.51.100.1'), $lockout->lockedFor('nobody@example.com', '198.51.100.1'));
        $this->assertSame(
            $this->adminSubmit('owner@example.com', 'right-password'),
            $this->adminSubmit('nobody@example.com', 'right-password'),
            'a locked real account and a locked unknown name answer with the same message'
        );
    }

    public function test_the_customer_answer_is_the_same_for_a_locked_real_account_a_locked_unknown_name_and_a_plain_wrong_password(): void
    {
        $this->verifiedAccount('user@example.com');
        $lockout = app(CustomerLoginLockout::class);

        $plain = $this->login('user@example.com', 'the-wrong-password-1');

        $this->failFromManyAddresses($lockout, 'user@example.com', 20);
        $this->failFromManyAddresses($lockout, 'nobody@example.com', 20);

        $lockedReal = $this->login('user@example.com');
        $lockedUnknown = $this->login('nobody@example.com');

        $plain->assertStatus(401);
        $lockedReal->assertStatus(401);
        $lockedUnknown->assertStatus(401);
        $this->assertSame($plain->getContent(), $lockedReal->getContent());
        $this->assertSame($plain->getContent(), $lockedUnknown->getContent());
        $this->getJson('/api/account/me')->assertStatus(401);
    }

    // ---- the customer: both counters, and the way out ----------------------------------------------------------------------------------------

    public function test_a_customer_account_locks_after_twenty_failures_from_any_addresses_and_the_scopes_do_not_mix(): void
    {
        $this->verifiedAccount('user@example.com');
        $this->failFromManyAddresses(app(CustomerLoginLockout::class), 'user@example.com', 20);

        $this->login('user@example.com')->assertStatus(401);
        $this->assertSame(0, app(AdminLoginLockout::class)->lockedFor('user@example.com', '198.51.100.1'), 'the admin scope never sees the customer counter');

        Carbon::setTestNow(Carbon::now()->addSeconds(601));
        $this->login('user@example.com')->assertOk();
    }

    public function test_the_reset_password_path_works_while_the_account_is_locked(): void
    {
        $this->verifiedAccount('user@example.com');
        $this->failFromManyAddresses(app(CustomerLoginLockout::class), 'user@example.com', 20);
        $this->login('user@example.com')->assertStatus(401);

        $this->postJson('/api/account/password/forgot', ['email' => 'user@example.com'])->assertStatus(202);

        $row = \Illuminate\Support\Facades\DB::table('account_password_reset_tokens')->where('email', 'user@example.com')->first();
        $this->assertNotNull($row, 'the reset request is accepted while locked');
    }

    // ---- the own-password check keeps its single counter ----------------------------------------------------------------------------------------

    public function test_the_own_password_check_is_unchanged_by_the_account_counter(): void
    {
        $lockout = app(OwnPasswordLockout::class);

        for ($i = 0; $i < 5; $i++) {
            $lockout->recordFailure('42', OwnPasswordLockout::ANY_ADDRESS);
        }

        $this->assertEqualsWithDelta(300, $lockout->lockedFor('42', OwnPasswordLockout::ANY_ADDRESS), 2);
        $this->assertNull(Cache::get('security.lockout.account.staff_password.'.AdminLoginLockout::hash('42')), 'no second counter for a scope whose key is the account');
    }
}
