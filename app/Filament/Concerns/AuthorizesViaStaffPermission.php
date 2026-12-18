<?php

namespace App\Filament\Concerns;

use App\Services\AuthenticatedStaffResolver;
use EasyCo\Staff\Enums\Permission;
use EasyCo\Staff\Persistence\Eloquent\StaffModel;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * The single authorization mechanism every Filament Resource uses —
 * admin-panel-design.md §4: "one Permission system, not two." Delegates
 * to the existing `Staff::can(Permission)` domain method, exactly what
 * `App\Http\Middleware\EnsureStaffHasPermission` already does for the
 * JSON API — never Filament's own policy conventions, never a
 * third-party plugin (`filament-shield` explicitly ruled out).
 *
 * DELIBERATELY NO `canAccess()` HOOK HERE, even though a plain custom
 * Filament Page (like the Site Settings locale page) needs exactly this
 * shape of check too — a real, confirmed regression this session: a
 * `Resource` already inherits a working `canAccess(): bool { return
 * static::canViewAny(); }` from Filament's own `HasAuthorization` trait,
 * and a `canAccess()` defined here would silently override that with a
 * version keyed to `accessPermission()` — which no Resource ever
 * declares — permanently returning `false` for every Resource using
 * this trait. `accessPermission()` stays here as a hook (harmless, no
 * collision), but each consuming Page defines its own local
 * `canAccess(): bool { return static::staffCanForAction(static::
 * accessPermission()); }` directly, reusing `staffCanForAction()` below
 * (a private trait method is still callable from the consuming class's
 * own methods) without shadowing Resource's inherited one.
 *
 * RESOLVED: THE "RELOAD STAFF ON EVERY CHECK" COST — flagged three
 * times over (this trait's own previous docblock, `Staff`'s class
 * docblock, `EnsureStaffHasPermission`'s docblock) and left
 * deliberately unsolved while the admin panel had few, short lists.
 * It stopped being negligible once a Filament Table started calling
 * canView()/canEdit()-style checks PER ROW (confirmed by a real
 * query-count test on the Orders list, admin-panel-design.md §14) — an
 * N-row page reloaded the full Staff + Role pair N times over. Fixed
 * by routing the reload through `App\Services\AuthenticatedStaffResolver`
 * (bound `scoped()`, not `singleton()` — see its own docblock for why),
 * which memoizes the result for the rest of the request: at most one
 * real Staff load per request now, not one per check. A permission
 * change (a role edit, a deactivation) is visible starting the NEXT
 * request, never mid-request — already-accepted elsewhere in this
 * codebase for every other `scoped()` binding, and explicitly fine per
 * `EnsureStaffHasPermission`'s own rule 3 (denied "without waiting for
 * their session to expire" — a session, not one in-flight request).
 *
 * THE BUILT-IN ACTIONS ANSWER TO THE SAME PERMISSIONS (SEC-5e, F11).
 * Filament's own Delete / Edit / View / Create / DeleteBulk actions do not
 * call `canDelete()` and its siblings: they ask the Resource's
 * `get*AuthorizationResponse()` methods, which all end in
 * `getAuthorizationResponse($ability, $record)`, and that one looks for a
 * Laravel policy and ALLOWS when there is none (this project has none). So a
 * built-in action was open to every staff member who could reach the page.
 * `getAuthorizationResponse()` is therefore answered here, from the
 * `*Permission()` hooks below, for the ability names Filament uses
 * (viewAny, create, update, view, delete, deleteAny, reorder, replicate);
 * any other ability (forceDelete, restore, …) is denied, fail closed. The
 * Resource's own `canEdit()` / `canView()` / `canCreate()` overrides still
 * apply on top (Filament only lets them deny). Used on a custom Page that
 * is not a Resource the method is never called: such a Page ties its own
 * built-in actions to a permission by hand (BuiltInActionsAreAuthorizedTest).
 */
trait AuthorizesViaStaffPermission
{
    /**
     * @param  string|UnitEnum  $action  the policy ability name Filament asks about
     */
    public static function getAuthorizationResponse(string | UnitEnum $action, ?Model $record = null): Response
    {
        $ability = $action instanceof \BackedEnum ? (string) $action->value : ($action instanceof UnitEnum ? $action->name : $action);

        $permission = match ($ability) {
            'viewAny' => static::viewAnyPermission(),
            'create', 'replicate' => static::createPermission(),
            'update', 'reorder' => static::editPermission(),
            'view' => static::viewPermission(),
            'delete', 'deleteAny' => static::deletePermission(),
            default => null,
        };

        return static::staffCanForAction($permission) ? Response::allow() : Response::deny();
    }

    public static function canViewAny(): bool
    {
        return static::staffCanForAction(static::viewAnyPermission());
    }

    public static function canCreate(): bool
    {
        return static::staffCanForAction(static::createPermission());
    }

    public static function canEdit(Model $record): bool
    {
        return static::staffCanForAction(static::editPermission());
    }

    public static function canView(Model $record): bool
    {
        return static::staffCanForAction(static::viewPermission());
    }

    public static function canDelete(Model $record): bool
    {
        return static::staffCanForAction(static::deletePermission());
    }

    /**
     * Every consuming Resource overrides the ones it needs. Default
     * null — see staffCanForAction()'s fail-closed behavior below.
     * Deliberately NOT abstract: a read-only Resource (e.g. a future
     * Order Resource, per admin-panel-design.md §6) legitimately never
     * overrides createPermission()/editPermission()/deletePermission()
     * at all. viewPermission() added when RoleResource's ViewRole page
     * became this trait's first real View-page consumer — not a
     * speculative addition.
     */
    protected static function viewAnyPermission(): ?Permission
    {
        return null;
    }

    protected static function createPermission(): ?Permission
    {
        return null;
    }

    protected static function editPermission(): ?Permission
    {
        return null;
    }

    protected static function viewPermission(): ?Permission
    {
        return null;
    }

    protected static function deletePermission(): ?Permission
    {
        return null;
    }

    /** For a consuming Page's own local canAccess() — see this trait's class docblock for why it isn't defined here. */
    protected static function accessPermission(): ?Permission
    {
        return null;
    }

    /**
     * Fail closed if no permission was declared for this action —
     * mirrors EnsureStaffHasPermission's own rule 1 posture
     * (staff-access-domain-design.md §5): an undeclared permission is
     * denied to everyone, not open to everyone. A Resource that
     * genuinely has no create/edit/delete capability (read-only)
     * correctly returns false here by construction — the null default
     * above IS the "no capability" case for those three, only
     * viewAnyPermission() should realistically stay null-by-mistake
     * (flag this in review if a real Resource forgets it).
     */
    private static function staffCanForAction(?Permission $permission): bool
    {
        if ($permission === null) {
            return false;
        }

        $authenticatedModel = \Filament\Facades\Filament::auth()->user();

        if (! $authenticatedModel instanceof StaffModel) {
            return false;
        }

        $staff = app(AuthenticatedStaffResolver::class)->resolveById((string) $authenticatedModel->getAuthIdentifier());

        if ($staff === null) {
            return false;
        }

        return $staff->can($permission);
    }
}
