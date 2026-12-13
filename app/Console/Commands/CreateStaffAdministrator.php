<?php

namespace App\Console\Commands;

use App\Rules\PasswordRule;
use App\Rules\StaffAccountFields;
use EasyCo\Staff\Contracts\PasswordHasher;
use EasyCo\Staff\Contracts\RoleRepository;
use EasyCo\Staff\Contracts\StaffRepository;
use EasyCo\Staff\Seeders\StaffSystemRolesSeeder;
use EasyCo\Staff\Staff;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

/**
 * `php artisan staff:create-administrator` — bootstraps the first Staff
 * (Administrator role), per staff-access-domain-design.md §8. A chicken-
 * and-egg problem answered explicitly there: STAFF_MANAGE is needed to
 * create staff, and initially no staff exist.
 *
 * NO DEFAULT CREDENTIALS EVER SHIP — this command always prompts for
 * name/email/password interactively; a seeded admin@example.com with a
 * known password is how installations get compromised in their first
 * week (design doc §8's own reasoning).
 *
 * Refuses to run if any Staff already exists, unless --force is given —
 * bootstrapping is a one-time act; a command that can silently mint
 * administrators forever on a live system is itself a hazard.
 *
 * STAFF-fix-1: the password passes the same PasswordPolicy as the admin
 * form (staff audience, App\Rules\PasswordRule). An empty or weak secret
 * prints the policy's message and exits 1, before anything is hashed or
 * saved; `secret()` returns null for an empty answer, which used to reach
 * PasswordHasher::hash(string) as a TypeError.
 *
 * STAFF-fix-1.1: the name and email pass the staff form's own rules
 * (App\Rules\StaffAccountFields) right after they are asked; an empty or
 * invalid one prints the validation message and exits 1 before the
 * password is even asked, so nothing reaches Staff::create().
 */
class CreateStaffAdministrator extends Command
{
    protected $signature = 'staff:create-administrator {--force}';

    protected $description = 'Create the first Staff (Administrator role) — see staff-access-domain-design.md §8';

    public function handle(StaffRepository $staffRepository, RoleRepository $roleRepository, PasswordHasher $passwordHasher): int
    {
        if ($staffRepository->any() && ! $this->option('force')) {
            $this->error('A Staff member already exists. Pass --force to create another anyway.');

            return self::FAILURE;
        }

        $administratorRole = $roleRepository->findSystemRoleByName(StaffSystemRolesSeeder::ADMINISTRATOR);

        if ($administratorRole === null) {
            // Fail loud, do not fabricate a Role — mirrors
            // EloquentPriceResolver's fail-loud-on-unseeded-system-list
            // posture.
            $this->error(
                'The Administrator system role has not been seeded. Run '.
                '`php artisan db:seed --class=EasyCo\\Staff\\Seeders\\StaffSystemRolesSeeder` first.'
            );

            return self::FAILURE;
        }

        $name = $this->ask('Name');
        $email = $this->ask('Email');

        $fields = Validator::make(
            ['name' => $name, 'email' => $email],
            ['name' => StaffAccountFields::name(), 'email' => StaffAccountFields::email()],
            [],
            StaffAccountFields::attributes(),
        );

        if ($fields->fails()) {
            foreach ($fields->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        $password = (string) $this->secret('Password');

        $problem = $password === '' ? __('staff.password.required') : PasswordRule::staff($email)->message($password);

        if ($problem !== null) {
            $this->error($problem);

            return self::FAILURE;
        }

        $passwordHash = $passwordHasher->hash($password);
        $staff = Staff::create($email, $passwordHash, $name, $administratorRole);
        $staffRepository->save($staff);

        $this->info("Administrator created: {$staff->email()}");

        return self::SUCCESS;
    }
}
