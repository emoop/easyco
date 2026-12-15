<?php

namespace Tests\Feature;

use EasyCo\Staff\Contracts\PasswordHasher;
use EasyCo\Staff\Contracts\StaffRepository;
use EasyCo\Staff\Persistence\Eloquent\StaffModel;
use EasyCo\Staff\Seeders\StaffSystemRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CreateStaffAdministratorCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_happy_path_creates_a_working_administrator(): void
    {
        $this->seed(StaffSystemRolesSeeder::class);

        $this->artisan('staff:create-administrator')
            ->expectsQuestion('Name', 'Ivan Ivanov')
            ->expectsQuestion('Email', 'ivan@example.com')
            ->expectsQuestion('Password', 'a-strong-password')
            ->assertExitCode(0);

        $this->assertSame(1, StaffModel::count());

        $staff = app(StaffRepository::class)->findByEmail('ivan@example.com');
        $this->assertNotNull($staff);
        $this->assertSame('Administrator', $staff->role()->name());
        $this->assertTrue($staff->isActive());

        // Never compare the raw hash string — verify via the hasher.
        $this->assertTrue(app(PasswordHasher::class)->verify('a-strong-password', $staff->passwordHash()));
    }

    public function test_refuses_to_run_again_without_force_when_a_staff_already_exists(): void
    {
        $this->seed(StaffSystemRolesSeeder::class);

        $this->artisan('staff:create-administrator')
            ->expectsQuestion('Name', 'Ivan Ivanov')
            ->expectsQuestion('Email', 'ivan@example.com')
            ->expectsQuestion('Password', 'a-strong-password')
            ->assertExitCode(0);

        $this->artisan('staff:create-administrator')
            ->assertExitCode(1);

        $this->assertSame(1, StaffModel::count());
    }

    public function test_runs_again_with_force_when_a_staff_already_exists(): void
    {
        $this->seed(StaffSystemRolesSeeder::class);

        $this->artisan('staff:create-administrator')
            ->expectsQuestion('Name', 'Ivan Ivanov')
            ->expectsQuestion('Email', 'ivan@example.com')
            ->expectsQuestion('Password', 'a-strong-password')
            ->assertExitCode(0);

        $this->artisan('staff:create-administrator --force')
            ->expectsQuestion('Name', 'Maria Petrova')
            ->expectsQuestion('Email', 'maria@example.com')
            ->expectsQuestion('Password', 'another-strong-password')
            ->assertExitCode(0);

        $this->assertSame(2, StaffModel::count());
    }

    /** SEC-5c: an email that is already registered is refused whatever its case, before the password is asked; nothing is written. */
    public function test_a_duplicate_email_in_another_case_is_refused_with_a_message_and_a_failing_exit_code(): void
    {
        $this->seed(StaffSystemRolesSeeder::class);

        $this->artisan('staff:create-administrator')
            ->expectsQuestion('Name', 'Ivan Ivanov')
            ->expectsQuestion('Email', 'ivan@example.com')
            ->expectsQuestion('Password', 'a-strong-password')
            ->assertExitCode(0);

        $this->artisan('staff:create-administrator --force')
            ->expectsQuestion('Name', 'Twin')
            ->expectsQuestion('Email', 'IVAN@Example.com')
            ->expectsOutputToContain(__('staff.refused.email_taken'))
            ->assertExitCode(1);

        $this->assertSame(1, StaffModel::count());
    }

    public function test_fails_with_a_clear_message_when_the_administrator_role_has_not_been_seeded(): void
    {
        $this->artisan('staff:create-administrator')
            ->assertExitCode(1);

        $this->assertSame(0, StaffModel::count());
    }

    // ---- STAFF-fix-1: the staff PasswordPolicy (12+ characters) -----------------------------------------------------------

    public function test_an_empty_password_is_refused_with_a_message_not_a_type_error(): void
    {
        $this->seed(StaffSystemRolesSeeder::class);

        foreach (['', null] as $empty) {
            $this->artisan('staff:create-administrator')
                ->expectsQuestion('Name', 'Ivan Ivanov')
                ->expectsQuestion('Email', 'ivan@example.com')
                ->expectsQuestion('Password', $empty)
                ->expectsOutputToContain(__('staff.password.required'))
                ->assertExitCode(1);
        }

        $this->assertSame(0, StaffModel::count());
    }

    public function test_a_weak_password_is_refused(): void
    {
        $this->seed(StaffSystemRolesSeeder::class);

        foreach ([
            'a' => 'too_short',
            'abcdefghijk' => 'too_short',
            'ivan@example.com' => 'same_as_email',
            'password1234' => 'common',
        ] as $password => $problem) {
            $this->artisan('staff:create-administrator')
                ->expectsQuestion('Name', 'Ivan Ivanov')
                ->expectsQuestion('Email', 'ivan@example.com')
                ->expectsQuestion('Password', $password)
                ->expectsOutputToContain(__('staff.password.'.$problem))
                ->assertExitCode(1);
        }

        $this->assertSame(0, StaffModel::count());
    }

    public function test_a_twelve_character_password_is_accepted(): void
    {
        $this->seed(StaffSystemRolesSeeder::class);

        $this->artisan('staff:create-administrator')
            ->expectsQuestion('Name', 'Ivan Ivanov')
            ->expectsQuestion('Email', 'ivan@example.com')
            ->expectsQuestion('Password', 'kx7-Lm2q9-Rt')
            ->assertExitCode(0);

        $staff = app(StaffRepository::class)->findByEmail('ivan@example.com');
        $this->assertTrue(app(PasswordHasher::class)->verify('kx7-Lm2q9-Rt', $staff->passwordHash()));
    }

    // ---- STAFF-fix-1.1: the name and email pass the staff form's rules (StaffAccountFields) --------------------------------

    public function test_an_empty_name_is_refused_before_the_password_is_asked(): void
    {
        $this->seed(StaffSystemRolesSeeder::class);

        foreach (['', null, '   '] as $empty) {
            $this->artisan('staff:create-administrator')
                ->expectsQuestion('Name', $empty)
                ->expectsQuestion('Email', 'ivan@example.com')
                ->expectsOutputToContain(__('validation.required', ['attribute' => __('staff.fields.name')]))
                ->assertExitCode(1);
        }

        $this->assertSame(0, StaffModel::count());
    }

    public function test_an_empty_email_is_refused(): void
    {
        $this->seed(StaffSystemRolesSeeder::class);

        foreach (['', null] as $empty) {
            $this->artisan('staff:create-administrator')
                ->expectsQuestion('Name', 'Ivan Ivanov')
                ->expectsQuestion('Email', $empty)
                ->expectsOutputToContain(__('validation.required', ['attribute' => __('staff.fields.email')]))
                ->assertExitCode(1);
        }

        $this->assertSame(0, StaffModel::count());
    }

    public function test_a_bad_or_too_long_email_and_a_too_long_name_are_refused(): void
    {
        $this->seed(StaffSystemRolesSeeder::class);

        foreach (['not-an-email', 'ivan@', str_repeat('a', 245).'@example.com'] as $email) {   // the last: 257 characters
            $this->artisan('staff:create-administrator')
                ->expectsQuestion('Name', 'Ivan Ivanov')
                ->expectsQuestion('Email', $email)
                ->assertExitCode(1);
        }

        $this->artisan('staff:create-administrator')
            ->expectsQuestion('Name', 'Ivan Ivanov')
            ->expectsQuestion('Email', 'not-an-email')
            ->expectsOutputToContain(__('validation.email', ['attribute' => __('staff.fields.email')]))
            ->assertExitCode(1);

        $this->artisan('staff:create-administrator')
            ->expectsQuestion('Name', str_repeat('И', 256))
            ->expectsQuestion('Email', 'ivan@example.com')
            ->expectsOutputToContain(__('validation.max.string', ['attribute' => __('staff.fields.name'), 'max' => 255]))
            ->assertExitCode(1);

        $this->assertSame(0, StaffModel::count());
    }
}
