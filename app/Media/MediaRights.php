<?php

namespace App\Media;

use App\Media\Usage\MediaUsageRegistry;
use App\Services\AuthenticatedStaffResolver;
use EasyCo\Media\Persistence\Eloquent\MediaAssetModel;
use EasyCo\Staff\Enums\Permission;
use EasyCo\Staff\Persistence\Eloquent\StaffModel;
use EasyCo\Staff\Staff;
use Filament\Facades\Filament;

/**
 * THE ONE PLACE that answers «may this staff member upload a picture, and may they change or delete THIS one?» (SEC-5f, media-library-design.md §7, validation-architecture.md §3.2).
 * The picker (MediaPickerBrowser, its fields and the field watcher), the «Медия» library (its upload, details, delete, delete-selected and delete-all-unused actions) and the queued
 * «delete all unused» run (DeleteUnusedMediaJob, through QueuedActorGuard) all ask it; the mapping below exists nowhere else.
 *
 *  - UPLOAD: the content, the catalog or the taxonomy permission (a brand's logo is uploaded by whoever manages brands), in the picker and in the library alike.
 *  - CHANGING an asset (its alt text, which every place that shows it shares) and DELETING it follow where it is USED: it needs the permission of EVERY place that uses it
 *    (USAGE_PERMISSIONS, by the `kind` of the use). A use that a module's provider registered through the `media.usages` hook needs MODULE_USAGE, whatever kind it names.
 *  - An asset that nothing uses follows the library rule (UNUSED_ASSET: the content OR the catalog permission); for the ALT TEXT alone, the member who uploaded it may also set it
 *    while nothing uses it (SEC-5f.1).
 *
 * The usage registry is read fresh for each question (its providers remember what they read), and what a staff member may do is read from the member's own current permissions,
 * never from a value kept in a component: a permission taken away stops the very next action. A member who does not exist, or is not signed in, may do nothing.
 *
 * Reading an asset's alt text is NOT a change: it is public text, and the picker lists and searches by it. The picker shows it for the pictures it lists
 * (MediaPickerBrowser::loadAlt) and shows the field read-only when this class says the member may not change it.
 */
final class MediaRights
{
    /** Who may upload, in the picker and in the library; also who may open the library page. */
    public const UPLOAD = [Permission::CONTENT_MANAGE, Permission::PRODUCT_MANAGE, Permission::TAXONOMY_MANAGE];

    /** The library rule: who may change or delete an asset that nothing uses (and start «delete all unused»). One of them is enough. */
    public const UNUSED_ASSET = [Permission::CONTENT_MANAGE, Permission::PRODUCT_MANAGE];

    /** What a use registered by a module needs, whatever kind the module's provider gives it (a later API step may let a module name its own). */
    public const MODULE_USAGE = Permission::CONTENT_MANAGE;

    /**
     * The usage kind (MediaUsage::$kind of a built-in provider) → the permission of the place. Every kind a built-in provider produces is here:
     * MediaRightsMapTest fails when one has no entry (or an entry has no provider), so a new kind cannot fall through to «allowed».
     *
     * @var array<string, Permission>
     */
    public const USAGE_PERMISSIONS = [
        'product' => Permission::PRODUCT_MANAGE,
        'variation' => Permission::PRODUCT_MANAGE,
        'brand' => Permission::TAXONOMY_MANAGE,
        'category' => Permission::TAXONOMY_MANAGE,
        'season' => Permission::TAXONOMY_MANAGE,
        'collection' => Permission::TAXONOMY_MANAGE,
        'attribute_value' => Permission::TAXONOMY_MANAGE,
        'html_block' => Permission::CONTENT_MANAGE,
        'html_block_body' => Permission::CONTENT_MANAGE,
        'html_block_background' => Permission::CONTENT_MANAGE,
        'html_block_card' => Permission::CONTENT_MANAGE,
        'design' => Permission::CONTENT_MANAGE,
        'site_icon' => Permission::CONTENT_MANAGE,
        'site_logo' => Permission::CONTENT_MANAGE,
    ];

    /** The staff member of this panel request, or null (nobody signed in, or not a staff account). */
    public static function currentStaff(): ?Staff
    {
        $user = Filament::auth()->user();

        if (! $user instanceof StaffModel) {
            return null;
        }

        return app(AuthenticatedStaffResolver::class)->resolveById((string) $user->getAuthIdentifier());
    }

    /** Upload, and the right to open the library page. */
    public static function mayUpload(?Staff $staff = null): bool
    {
        return self::holdsAny($staff ?? self::currentStaff(), self::UPLOAD);
    }

    /** Delete-all-unused: the library rule for an asset that nothing uses. */
    public static function mayDeleteUnused(?Staff $staff = null): bool
    {
        return self::holdsAny($staff ?? self::currentStaff(), self::UNUSED_ASSET);
    }

    /**
     * May this member change the alt text of this asset? As for deleting, with ONE addition (SEC-5f.1): while nothing uses the picture, the member who uploaded it
     * (`catalog_media.uploaded_by`) may set its alt text, provided they still hold an upload permission — so a brand manager can describe the logo they have just uploaded before it is
     * on a brand. Once any place uses it, only the usage rule applies, to the uploader like to anyone else.
     */
    public static function mayChangeAlt(int $id, ?Staff $staff = null): bool
    {
        return self::mayChange($id, $staff, ownUploadCounts: true);
    }

    /** May this member delete this asset? (MediaDeleter still refuses an asset that is used.) */
    public static function mayDelete(int $id, ?Staff $staff = null): bool
    {
        return self::mayChange($id, $staff);
    }

    /**
     * The permissions of the places that use the asset, without repeats; an empty list means nothing uses it.
     *
     * @return list<Permission>
     */
    public static function requiredFor(int $id): array
    {
        $needed = [];

        foreach ((new MediaUsageRegistry)->usagesWithOrigin($id) as $use) {
            $permission = $use['builtIn'] ? (self::USAGE_PERMISSIONS[$use['usage']->kind] ?? self::MODULE_USAGE) : self::MODULE_USAGE;
            $needed[$permission->value] = $permission;
        }

        return array_values($needed);
    }

    private static function mayChange(int $id, ?Staff $staff, bool $ownUploadCounts = false): bool
    {
        $staff ??= self::currentStaff();

        if ($staff === null) {
            return false;
        }

        $needed = self::requiredFor($id);

        if ($needed === []) {
            return self::holdsAny($staff, self::UNUSED_ASSET)
                || ($ownUploadCounts && self::holdsAny($staff, self::UPLOAD) && self::uploadedBy($id) === (int) $staff->id());
        }

        foreach ($needed as $permission) {
            if (! $staff->can($permission)) {
                return false;
            }
        }

        return true;
    }

    /** The staff id recorded when the asset was uploaded, or null (unknown asset, or an upload that recorded nobody). */
    private static function uploadedBy(int $id): ?int
    {
        $by = MediaAssetModel::query()->whereKey($id)->value('uploaded_by');

        return is_numeric($by) ? (int) $by : null;
    }

    /** @param  list<Permission>  $any */
    private static function holdsAny(?Staff $staff, array $any): bool
    {
        if ($staff === null) {
            return false;
        }

        foreach ($any as $permission) {
            if ($staff->can($permission)) {
                return true;
            }
        }

        return false;
    }
}
