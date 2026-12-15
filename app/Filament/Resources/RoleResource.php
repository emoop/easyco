<?php

namespace App\Filament\Resources;

use App\Filament\Concerns\AuthorizesViaStaffPermission;
use App\Filament\NavigationGroup;
use App\Filament\Resources\RoleResource\Pages\CreateRole;
use App\Filament\Resources\RoleResource\Pages\EditRole;
use App\Filament\Resources\RoleResource\Pages\ListRoles;
use App\Filament\Resources\RoleResource\Pages\ViewRole;
use App\Filament\Support\RoleLabel;
use App\Services\Staff\StaffAdministration;
use BackedEnum;
use EasyCo\Staff\Enums\Permission;
use EasyCo\Staff\Persistence\Eloquent\RoleModel;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Role management — admin-panel-design.md §10 Part 2. Gated entirely by
 * Permission::STAFF_MANAGE (the enum's own docblock — "create, edit,
 * deactivate staff and assign their roles" — covers Role management
 * too; no separate permission exists for it and none is invented here).
 *
 * No delete action anywhere on this Resource — Role has no delete()
 * domain method (staff-access-domain-design.md §12.1's own "no
 * delete() — not asked for" decision), so deletePermission() is
 * deliberately left unoverridden, keeping AuthorizesViaStaffPermission's
 * fail-closed default (canDelete() === false) in force.
 */
class RoleResource extends Resource
{
    use AuthorizesViaStaffPermission;

    protected static ?string $model = RoleModel::class;

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-shield-check';

    // Without these, Filament derives the label from the model class's
    // own name (RoleModel) rather than the domain concept, rendering as
    // "Role Models" in navigation/breadcrumbs — a real, confirmed
    // cosmetic bug found via this task's manual smoke test. Overridden
    // as methods, not the $modelLabel/$pluralModelLabel static
    // properties — those are plain ?string, so they can't hold a __()
    // call result (evaluated once at class-load time, before a request's
    // locale is even known); HasLabels::getModelLabel()/
    // getPluralModelLabel() are real methods Filament calls at render
    // time and are the confirmed, correct override point instead.
    public static function getModelLabel(): string
    {
        return __('roles.label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('roles.plural_label');
    }

    /**
     * Navigation grouping — admin-panel-design.md's stated top-level
     * structure (this task). Sort 10/20/30 orders Role, Staff, then
     * Settings within the Admin group.
     */
    public static function getNavigationGroup(): NavigationGroup
    {
        return NavigationGroup::ADMIN;
    }

    public static function getNavigationSort(): ?int
    {
        return 10;
    }

    protected static function viewAnyPermission(): ?Permission
    {
        return Permission::STAFF_MANAGE;
    }

    protected static function createPermission(): ?Permission
    {
        return Permission::STAFF_MANAGE;
    }

    protected static function editPermission(): ?Permission
    {
        return Permission::STAFF_MANAGE;
    }

    /**
     * Viewing a role uses the same permission as viewing the list —
     * anyone who can reach the Roles table at all can view any
     * individual role's full detail. There is no separate "view detail"
     * permission in the vocabulary and none is invented here.
     */
    protected static function viewPermission(): ?Permission
    {
        return static::viewAnyPermission();
    }

    /**
     * System roles are never editable through the admin UI, regardless
     * of permission — mirrors Role::rename()/updatePermissions()'s own
     * CannotModifySystemRoleException guard (staff-access-domain-
     * design.md §12.1). Checked here so the Edit action is never even
     * reachable for a system role in the table/page, rather than
     * reachable-but-guaranteed-to-throw at submission.
     */
    public static function canEdit(Model $record): bool
    {
        if ($record->is_system) {
            return false;
        }

        // SEC-5c: a role that grants more than the acting staff member holds is not theirs to edit (StaffAdministration refuses it too)
        if (array_diff($record->permissions, array_map(static fn (Permission $permission): string => $permission->value, app(StaffAdministration::class)->actorPermissions())) !== []) {
            return false;
        }

        return parent::canEdit($record);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')
                ->label(__('roles.fields.name'))
                ->required(),
            CheckboxList::make('permissions')
                ->label(__('roles.fields.permissions'))
                // SEC-5c: only the permissions the acting staff member holds themself (StaffAdministration checks again)
                ->options(fn (): array => array_intersect_key(self::permissionOptions(), array_flip(array_map(static fn (Permission $permission): string => $permission->value, app(StaffAdministration::class)->actorPermissions()))))
                // Not required — an empty selection is valid
                // (staff-access-domain-design.md §11: "an empty role"
                // is an explicitly tested, valid case).
                ->columns(2),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(__('roles.fields.name'))
                    // STAFF-fix-1.1: a system role shows its label (keyed by its code), a custom one its name as typed
                    ->formatStateUsing(fn (RoleModel $record): string => RoleLabel::of($record))
                    ->searchable()
                    ->sortable(),
                IconColumn::make('is_system')
                    ->label(__('roles.table.type'))
                    ->boolean()
                    ->trueIcon('heroicon-o-lock-closed')
                    ->falseIcon('heroicon-o-pencil')
                    ->trueColor('warning')
                    ->falseColor('success'),
                TextColumn::make('permissions')
                    ->label(__('roles.fields.permissions'))
                    ->state(fn (RoleModel $record): string => trans_choice('roles.permissions_count', count($record->permissions), ['count' => count($record->permissions)])),
                TextColumn::make('created_at')
                    ->label(__('roles.fields.created_at'))
                    ->dateTime()
                    ->sortable(),
            ])
            // Every row (system or custom) now navigates to the
            // read-only View page — reachable by anyone who can see this
            // table at all (viewPermission() === viewAnyPermission()),
            // so the row-click destination is no longer conditional on
            // canEdit() the way it was before ViewRole existed. Edit
            // stays a separate, explicitly-gated button next to it,
            // visible only for non-system roles — see canEdit()'s own
            // docblock and this class's earlier "Filament's own default
            // row-click URL" finding for why ->visible() on EditAction
            // is still required regardless of ->recordUrl() below.
            ->recordActions([
                ViewAction::make(),
                EditAction::make()
                    ->visible(fn (RoleModel $record): bool => static::canEdit($record)),
            ])
            ->recordUrl(fn (RoleModel $record): string => static::getUrl('view', ['record' => $record]));
    }

    /**
     * Read-only — every group from permissionGroups() below, each
     * listing all Permission cases in that group with a clear
     * granted/not-granted visual distinction. Deliberately shows the
     * FULL 17-permission picture, not just what this role grants:
     * per the domain owner's own question after using the panel ("how
     * does a new admin know which role fits which purpose, if all they
     * see is a permission count?"), an admin comparing two roles side
     * by side needs to see both what's granted and what's withheld.
     */
    public static function infolist(Schema $schema): Schema
    {
        $sections = [];

        foreach (self::permissionGroups() as $groupLabel => $permissions) {
            $entries = [];

            foreach ($permissions as $permission) {
                $entries[] = IconEntry::make($permission->value)
                    ->label(self::permissionLabel($permission))
                    ->state(fn (RoleModel $record): bool => in_array($permission->value, $record->permissions, true))
                    ->boolean()
                    ->trueIcon('heroicon-o-check-circle')
                    ->falseIcon('heroicon-o-x-circle')
                    ->trueColor('success')
                    ->falseColor('gray');
            }

            $sections[] = Section::make(__("roles.permission_groups.{$groupLabel}"))
                ->schema($entries)
                ->columns(2);
        }

        return $schema->components([
            TextEntry::make('name')
                ->label(__('roles.fields.name'))
                ->formatStateUsing(fn (RoleModel $record): string => RoleLabel::of($record)),
            TextEntry::make('is_system')
                ->label(__('roles.table.type'))
                ->formatStateUsing(fn (bool $state): string => $state ? __('roles.type.system') : __('roles.type.custom')),
            ...$sections,
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRoles::route('/'),
            'create' => CreateRole::route('/create'),
            'view' => ViewRole::route('/{record}'),
            'edit' => EditRole::route('/{record}/edit'),
        ];
    }

    /**
     * Mirrors Permission.php's own comment groupings exactly (Catalog /
     * Cost and pricing / Orders / Point of sale / Marketing / Reporting
     * / System). This is a static, hand-maintained map rather than a
     * method on the enum itself — Permission.php's own docblock states
     * "No methods on this enum — pure vocabulary," and that boundary is
     * kept here: a future new Permission needs this mapping updated by
     * hand (unlike permissionOptions() above, which derives itself
     * automatically), a real accepted maintenance tradeoff, not an
     * oversight. test_permission_groups_account_for_every_real_permission_exactly_once
     * (RoleResourceTest) is the regression test that catches a forgotten
     * update — as it did for PRODUCT_DELETE, which is why it is listed
     * here as well as in the enum and the seeder.
     *
     * @return array<string, Permission[]>
     */
    private static function permissionGroups(): array
    {
        return [
            'Catalog' => [Permission::PRODUCT_VIEW, Permission::PRODUCT_MANAGE, Permission::PRODUCT_DELETE, Permission::TAXONOMY_MANAGE],
            'Cost and pricing' => [Permission::COST_VIEW, Permission::COST_MANAGE, Permission::PRICE_MANAGE],
            'Orders' => [Permission::ORDER_VIEW, Permission::ORDER_MANAGE, Permission::REFUND_CASH, Permission::REFUND_BANK, Permission::REFUND_CANCEL, Permission::ORDER_DISCOUNT, Permission::PAYMENT_RECONCILE],
            'Point of sale' => [Permission::POS_OPERATE, Permission::POS_DISCOUNT],
            'Shipping' => [Permission::SHIPPING_MANAGE],
            'Content' => [Permission::CONTENT_MANAGE],
            'Marketing' => [Permission::PROMOTION_MANAGE],
            'Reporting' => [Permission::REPORT_VIEW],
            'System' => [Permission::SETTINGS_MANAGE, Permission::STAFF_MANAGE, Permission::AI_MANAGE, Permission::PRIVACY_MANAGE, Permission::CUSTOMER_VIEW, Permission::MODULES_MANAGE],
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function permissionOptions(): array
    {
        $options = [];

        foreach (Permission::cases() as $permission) {
            $options[$permission->value] = self::permissionLabel($permission);
        }

        return $options;
    }

    /**
     * The single call site for a Permission's translated display label —
     * used by both permissionOptions() (the create/edit checklist) and
     * infolist()'s per-permission entries, so the two can never drift
     * from each other the way two separate ucfirst/str_replace call
     * sites once could have.
     */
    private static function permissionLabel(Permission $permission): string
    {
        return __("roles.permissions.{$permission->value}");
    }
}
