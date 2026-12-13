<?php

namespace EasyCo\Staff\Seeders;

use EasyCo\Staff\Contracts\RoleRepository;
use EasyCo\Staff\Enums\Permission;
use EasyCo\Staff\Role;
use Illuminate\Database\Seeder;

/**
 * Seeds the three reserved system Roles — Administrator, Manager,
 * Product Entry — every store must have, per
 * staff-access-domain-design.md §4.1. The permission lists below are
 * copied verbatim from that section's explicit per-role "Granted:"
 * lists (cross-checked against §4.1's own comparison table; both agree).
 *
 * Idempotent by design: findSystemRoleByName() is checked before each
 * create, so re-running this seeder (e.g. on every deploy) never
 * produces a duplicate. Mirrors PricingSystemListsSeeder's exact shape.
 */
class StaffSystemRolesSeeder extends Seeder
{
    /**
     * STAFF-fix-1.1: the three system roles' stored names. A system role can never be renamed (Role::rename() refuses), so
     * `is_system = true` + one of these names IS its stable identity, the one findSystemRoleByName() already relies on.
     */
    public const ADMINISTRATOR = 'Administrator';

    public const MANAGER = 'Manager';

    public const PRODUCT_ENTRY = 'Product Entry';

    /**
     * The stable code of each system role (stored name => code). Display labels are keyed by this code (app lang
     * `roles.system.<code>`), never by the English name; the name in the database is not changed.
     */
    public const CODES = [
        self::ADMINISTRATOR => 'administrator',
        self::MANAGER => 'manager',
        self::PRODUCT_ENTRY => 'product_entry',
    ];

    /** the code of a SYSTEM role, null for a role the merchant created (even one with the same name) */
    public static function codeOf(string $name, bool $isSystem): ?string
    {
        return $isSystem ? (self::CODES[$name] ?? null) : null;
    }

    public function run(RoleRepository $roleRepository): void
    {
        $this->seedIfMissing($roleRepository, self::ADMINISTRATOR, [
            Permission::PRODUCT_VIEW,
            Permission::PRODUCT_MANAGE,
            Permission::PRODUCT_DELETE,
            Permission::TAXONOMY_MANAGE,
            Permission::COST_VIEW,
            Permission::COST_MANAGE,
            Permission::PRICE_MANAGE,
            Permission::ORDER_VIEW,
            Permission::ORDER_MANAGE,
            Permission::REFUND_CASH,
            Permission::REFUND_BANK,
            Permission::REFUND_CANCEL,
            Permission::ORDER_DISCOUNT,
            Permission::PAYMENT_RECONCILE,
            Permission::SHIPPING_MANAGE,
            Permission::CONTENT_MANAGE,
            Permission::POS_OPERATE,
            Permission::POS_DISCOUNT,
            Permission::PROMOTION_MANAGE,
            Permission::REPORT_VIEW,
            Permission::SETTINGS_MANAGE,
            Permission::STAFF_MANAGE,
            Permission::AI_MANAGE,
            Permission::PRIVACY_MANAGE,
            Permission::CUSTOMER_VIEW,
            Permission::MODULES_MANAGE,
        ]);

        $this->seedIfMissing($roleRepository, self::MANAGER, [
            Permission::PRODUCT_VIEW,
            Permission::PRODUCT_MANAGE,
            Permission::TAXONOMY_MANAGE,
            Permission::COST_VIEW,
            Permission::COST_MANAGE,
            Permission::PRICE_MANAGE,
            Permission::ORDER_VIEW,
            Permission::ORDER_MANAGE,
            Permission::REFUND_CASH,
            Permission::ORDER_DISCOUNT,
            Permission::SHIPPING_MANAGE,
            Permission::CONTENT_MANAGE,
            Permission::POS_OPERATE,
            Permission::POS_DISCOUNT,
            Permission::REPORT_VIEW,
        ]);

        $this->seedIfMissing($roleRepository, self::PRODUCT_ENTRY, [
            Permission::PRODUCT_VIEW,
            Permission::PRODUCT_MANAGE,
        ]);
    }

    /** @param Permission[] $permissions */
    private function seedIfMissing(RoleRepository $roleRepository, string $name, array $permissions): void
    {
        if ($roleRepository->findSystemRoleByName($name) !== null) {
            return;
        }

        $roleRepository->save(Role::createSystemRole($name, $permissions));
    }
}
