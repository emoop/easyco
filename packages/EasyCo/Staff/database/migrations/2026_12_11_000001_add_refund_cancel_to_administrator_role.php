<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Grants `Permission::REFUND_CANCEL` (`'refund_cancel'`) to an ALREADY-INSTALLED Administrator role ONLY — SEC-4b (security review 2026-12-09, finding 8).
     * Cancelling an OWED refund frees its room in every refund cap, so it is no longer covered by the payout channel's permission alone: a cashier with
     * `refund_cash` could record a return, pay cash off the books, cancel the OWED refund and refund the same room again. Administrator only by default;
     * the Manager (which holds `refund_cash`) and every merchant role are never touched — a merchant grants it on the role screen.
     * The same reasoning and shape as 2026_12_07_000001_add_modules_manage_to_administrator_role: StaffSystemRolesSeeder::seedIfMissing() only ever CREATES
     * a role, so fresh installs get the permission from the seeder and an existing store needs this data migration. NARROW AND IDEMPOTENT:
     * `WHERE name = 'Administrator' AND is_system = 1`; a store without an Administrator role is a no-op. `down()` removes exactly this value.
     */
    private const PERMISSION = 'refund_cancel';

    private const ADMINISTRATOR_ROLE_NAME = 'Administrator';

    public function up(): void
    {
        $this->rewriteAdministratorPermissions(
            fn (array $permissions): array => in_array(self::PERMISSION, $permissions, true)
                ? $permissions
                : [...$permissions, self::PERMISSION]
        );
    }

    public function down(): void
    {
        $this->rewriteAdministratorPermissions(
            fn (array $permissions): array => array_values(array_diff($permissions, [self::PERMISSION]))
        );
    }

    /** @param callable(string[]): string[] $mutate */
    private function rewriteAdministratorPermissions(callable $mutate): void
    {
        $role = DB::table('staff_roles')
            ->where('name', self::ADMINISTRATOR_ROLE_NAME)
            ->where('is_system', true)
            ->first(['id', 'permissions']);

        if ($role === null) {
            return;
        }

        /** @var string[] $permissions */
        $permissions = json_decode((string) $role->permissions, true) ?? [];

        DB::table('staff_roles')
            ->where('id', $role->id)
            ->update(['permissions' => json_encode(array_values($mutate($permissions)))]);
    }
};
