<?php

namespace Tests\Feature\Media;

use App\Content\HtmlBlocks\HtmlBlockModel;
use App\Filament\Resources\MediaResource;
use App\Filament\Resources\MediaResource\Pages\ListMedia;
use App\Livewire\MediaPickerBrowser;
use App\Media\BulkDeleteRun;
use App\Media\DeleteUnusedMediaJob;
use App\Media\MediaRights;
use App\Media\Usage\MediaUsage;
use App\Media\Usage\MediaUsageProvider;
use App\Media\Usage\MediaUsageRegistry;
use EasyCo\Catalog\Contracts\ProductRepository;
use EasyCo\Catalog\Persistence\Eloquent\BrandModel;
use EasyCo\Catalog\Persistence\Eloquent\ProductModel;
use EasyCo\Catalog\Product;
use EasyCo\Extensibility\Hook;
use EasyCo\Extensibility\HookRegistry;
use EasyCo\Media\Persistence\Eloquent\MediaAssetModel;
use EasyCo\Media\Persistence\Eloquent\ProductMediaModel;
use EasyCo\Staff\Enums\Permission;
use Filament\Actions\Testing\TestAction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Concerns\BuildsShippingZones;
use Tests\Concerns\GivesProductsAShippingClass;
use Tests\TestCase;

/**
 * SEC-5f: ONE rule for the picker and the library (App\Media\MediaRights).
 *
 *  - upload: the content, catalog OR taxonomy permission, in the picker and in the library;
 *  - the alt text and the deletion of an asset need the permission of EVERY place that uses it (product / variation → catalog; brand, category, season, collection, attribute value →
 *    taxonomy; pages, HTML blocks, design, logo → content); a place a module registered needs the content permission, whatever kind it names;
 *  - an asset nothing uses: the library rule (content OR catalog);
 *  - the same answer in the picker (confirm), the library (details, delete, delete selected, delete all unused) and the queued run.
 */
class MediaRightsTest extends TestCase
{
    use BuildsImageFixtures;
    use BuildsShippingZones;
    use GivesProductsAShippingClass;
    use RefreshDatabase;

    private const FIELD = 'data.logo_media_asset_id';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->giveProductsAShippingClass();
        app()->setLocale('bg');
        app(HookRegistry::class)->clear(MediaUsageRegistry::HOOK);
        Storage::fake('public');
        Cache::flush();
    }

    private function asset(array $override = []): MediaAssetModel
    {
        $uuid = uniqid();
        $variants = array_map(fn (string $tier): array => ['tier' => $tier, 'width' => 100, 'height' => 100, 'quality' => 80, 'path' => "uploads/2026/10/{$uuid}-{$tier}.webp"], ['thumbnail', 'medium', 'large']);
        $row = MediaAssetModel::query()->create($override + ['type' => 'image', 'disk' => 'public', 'path' => "uploads/2026/10/{$uuid}.jpg", 'processing_status' => 'ready', 'variants' => $variants, 'original_name' => "{$uuid}.jpg", 'size_bytes' => 2048, 'width' => 40, 'height' => 30]);

        Storage::disk('public')->put($row->path, 'o');

        return $row;
    }

    private function onProduct(MediaAssetModel $asset): void
    {
        $product = Product::createSimple('Product '.$asset->id, 'SKU-'.$asset->id, 'slug-'.$asset->id, createdAt: now()->toDateTimeImmutable());
        app(ProductRepository::class)->save($product);
        ProductMediaModel::query()->create(['product_id' => ProductModel::query()->findOrFail($product->id())->id, 'media_id' => $asset->id, 'sort_order' => 0, 'autoplay' => false]);
    }

    private function onBrand(MediaAssetModel $asset): void
    {
        BrandModel::query()->create(['name' => 'Brand '.$asset->id, 'slug' => 'brand-'.$asset->id, 'logo_media_asset_id' => $asset->id]);
    }

    private function onPage(MediaAssetModel $asset): void
    {
        HtmlBlockModel::query()->create(['title' => 'Block '.$asset->id, 'body' => '<p>x</p>', 'pictures' => [['media_asset_id' => $asset->id, 'alt' => '', 'url' => '']]]);
    }

    /** a place that a module registered, giving its use the kind it likes */
    private function onModulePlace(MediaAssetModel $asset, string $kind): void
    {
        $id = (int) $asset->id;

        Hook::filter(MediaUsageRegistry::HOOK, function (array $providers) use ($id, $kind): array {
            $providers[] = new class($id, $kind) implements MediaUsageProvider
            {
                public function __construct(private readonly int $id, private readonly string $kind)
                {
                }

                public function counts(array $ids): array
                {
                    return in_array($this->id, $ids, true) ? [$this->id => 1] : [];
                }

                public function usagesOf(int $id): array
                {
                    return $id === $this->id ? [new MediaUsage($this->kind, 'A module place')] : [];
                }

                public function excludeUsed(Builder $query): void
                {
                    $query->where('catalog_media.id', '!=', $this->id);
                }
            };

            return $providers;
        });
    }

    private function browser(array $params = [])
    {
        return Livewire::test(MediaPickerBrowser::class, $params + ['field' => self::FIELD]);
    }

    // ---- the decisions, as questions to the one class ----------------------------------------------------------------------------

    public function test_upload_is_for_content_catalog_or_taxonomy_and_for_nobody_else(): void
    {
        foreach ([Permission::CONTENT_MANAGE, Permission::PRODUCT_MANAGE, Permission::TAXONOMY_MANAGE] as $permission) {
            $this->actingAsCustomRole([Permission::ORDER_VIEW, $permission]);
            $this->assertTrue(MediaRights::mayUpload(), $permission->value);
            $this->assertTrue(MediaResource::staffMayUse(), 'the library opens for the same members: '.$permission->value);
            $this->assertTrue(\App\Media\MediaPickerAccess::allowed(), 'and so does the picker: '.$permission->value);
        }

        $this->actingAsCustomRole([Permission::ORDER_VIEW, Permission::ORDER_MANAGE]);
        $this->assertFalse(MediaRights::mayUpload());
        $this->assertFalse(MediaResource::staffMayUse());
        $this->assertFalse(\App\Media\MediaPickerAccess::allowed());
    }

    public function test_an_asset_nothing_uses_follows_the_library_rule(): void
    {
        $asset = $this->asset();

        foreach ([[Permission::CONTENT_MANAGE, true], [Permission::PRODUCT_MANAGE, true], [Permission::TAXONOMY_MANAGE, false], [Permission::ORDER_VIEW, false]] as [$permission, $may]) {
            $this->actingAsCustomRole([$permission]);
            $this->assertSame($may, MediaRights::mayChangeAlt((int) $asset->id), $permission->value.' alt');
            $this->assertSame($may, MediaRights::mayDelete((int) $asset->id), $permission->value.' delete');
            $this->assertSame($may, MediaRights::mayDeleteUnused(), $permission->value.' delete all unused');
        }

        $this->assertSame([], MediaRights::requiredFor((int) $asset->id));
    }

    public function test_every_kind_of_place_needs_its_own_permission(): void
    {
        $product = $this->asset();
        $this->onProduct($product);
        $brand = $this->asset();
        $this->onBrand($brand);
        $page = $this->asset();
        $this->onPage($page);

        $table = [
            [$product, Permission::PRODUCT_MANAGE, [Permission::CONTENT_MANAGE, Permission::TAXONOMY_MANAGE]],
            [$brand, Permission::TAXONOMY_MANAGE, [Permission::CONTENT_MANAGE, Permission::PRODUCT_MANAGE]],
            [$page, Permission::CONTENT_MANAGE, [Permission::PRODUCT_MANAGE, Permission::TAXONOMY_MANAGE]],
        ];

        foreach ($table as [$asset, $needs, $others]) {
            $this->assertSame([$needs], MediaRights::requiredFor((int) $asset->id));

            $this->actingAsCustomRole([$needs]);
            $this->assertTrue(MediaRights::mayChangeAlt((int) $asset->id), $needs->value);
            $this->assertTrue(MediaRights::mayDelete((int) $asset->id), $needs->value);

            $this->actingAsCustomRole($others);
            $this->assertFalse(MediaRights::mayChangeAlt((int) $asset->id), 'not '.implode(', ', array_map(fn ($p) => $p->value, $others)));
            $this->assertFalse(MediaRights::mayDelete((int) $asset->id));
        }
    }

    public function test_an_asset_used_on_a_product_and_on_a_page_needs_both(): void
    {
        $asset = $this->asset();
        $this->onProduct($asset);
        $this->onPage($asset);

        $this->assertEqualsCanonicalizing([Permission::PRODUCT_MANAGE, Permission::CONTENT_MANAGE], MediaRights::requiredFor((int) $asset->id));

        foreach ([[Permission::PRODUCT_MANAGE], [Permission::CONTENT_MANAGE], [Permission::TAXONOMY_MANAGE]] as $one) {
            $this->actingAsCustomRole($one);
            $this->assertFalse(MediaRights::mayChangeAlt((int) $asset->id), $one[0]->value.' alone');
            $this->assertFalse(MediaRights::mayDelete((int) $asset->id), $one[0]->value.' alone');
        }

        $this->actingAsCustomRole([Permission::PRODUCT_MANAGE, Permission::CONTENT_MANAGE]);
        $this->assertTrue(MediaRights::mayChangeAlt((int) $asset->id));
        $this->assertTrue(MediaRights::mayDelete((int) $asset->id));
    }

    public function test_a_place_a_module_registered_needs_the_content_permission_whatever_kind_it_names(): void
    {
        $asset = $this->asset();
        $this->onModulePlace($asset, 'product'); // a kind the core maps to the catalog permission: a module's use is never mapped by the word it brings

        $this->assertSame([Permission::CONTENT_MANAGE], MediaRights::requiredFor((int) $asset->id));

        $this->actingAsCustomRole([Permission::PRODUCT_MANAGE]);
        $this->assertFalse(MediaRights::mayChangeAlt((int) $asset->id));

        $this->actingAsCustomRole([Permission::TAXONOMY_MANAGE]);
        $this->assertFalse(MediaRights::mayChangeAlt((int) $asset->id));

        $this->actingAsCustomRole([Permission::CONTENT_MANAGE]);
        $this->assertTrue(MediaRights::mayChangeAlt((int) $asset->id));
        $this->assertTrue(MediaRights::mayDelete((int) $asset->id));
    }

    public function test_a_module_place_together_with_a_catalog_place_needs_both(): void
    {
        $asset = $this->asset();
        $this->onProduct($asset);
        $this->onModulePlace($asset, 'something_new');

        $this->actingAsCustomRole([Permission::PRODUCT_MANAGE]);
        $this->assertFalse(MediaRights::mayChangeAlt((int) $asset->id));

        $this->actingAsCustomRole([Permission::PRODUCT_MANAGE, Permission::CONTENT_MANAGE]);
        $this->assertTrue(MediaRights::mayChangeAlt((int) $asset->id));
    }

    public function test_nobody_signed_in_and_an_inactive_member_may_do_nothing(): void
    {
        $asset = $this->asset();

        $this->assertFalse(MediaRights::mayUpload());
        $this->assertFalse(MediaRights::mayChangeAlt((int) $asset->id));
        $this->assertFalse(MediaRights::mayDelete((int) $asset->id));
        $this->assertFalse(MediaRights::mayDeleteUnused());

        $staff = $this->actingAsStaff('Administrator');
        \EasyCo\Staff\Persistence\Eloquent\StaffModel::query()->whereKey($staff->id)->update(['is_active' => false]);
        app()->forgetScopedInstances();

        $inactive = app(\EasyCo\Staff\Contracts\StaffRepository::class)->findById((string) $staff->id);
        $this->assertFalse(MediaRights::mayUpload($inactive));
        $this->assertFalse(MediaRights::mayChangeAlt((int) $asset->id, $inactive));
    }

    // ---- the picker --------------------------------------------------------------------------------------------------------------

    public function test_taxonomy_only_can_upload_a_brand_logo_but_not_change_the_alt_of_a_picture_used_on_a_product(): void
    {
        Queue::fake();
        $this->actingAsCustomRole([Permission::TAXONOMY_MANAGE]);

        // upload: allowed, in the picker
        $this->browser(['tab' => 'upload'])->set('files', [UploadedFile::fake()->createWithContent('logo.png', $this->png())]);
        $this->assertSame(1, MediaAssetModel::query()->where('original_name', 'logo.png')->count(), 'the brand logo was uploaded');

        // and in the library
        $this->assertTrue(MediaResource::staffMayUse());
        Livewire::test(ListMedia::class)->assertSuccessful();

        // the alt of a picture used on a product: shown, read-only, and a changed text is refused with nothing written
        $onProduct = $this->asset(['alt_text' => 'red dress']);
        $this->onProduct($onProduct);

        $component = $this->browser()->call('toggle', $onProduct->id);
        $this->assertSame('red dress', $component->get('alt'), 'reading is not a change');
        $this->assertFalse($component->get('altEditable'));
        $this->assertStringContainsString(__('media.rights.alt_readonly'), $component->html());

        $component->set('alt', 'something else')->call('confirm')->assertHasErrors(['alt'])->assertNotDispatched('media-picked');
        $this->assertSame('red dress', $onProduct->fresh()->alt_text);

        // picking it without touching the text is fine (a brand logo may be a picture the catalog shows too)
        $this->browser()->call('toggle', $onProduct->id)->call('confirm')->assertHasNoErrors()->assertDispatched('media-picked');
        $this->assertSame('red dress', $onProduct->fresh()->alt_text);

        // the library says the same
        $this->assertFalse(MediaResource::saveAltText((int) $onProduct->id, 'library edit'));
        $this->assertSame('red dress', $onProduct->fresh()->alt_text);
    }

    /** SEC-5f.1: the member who uploaded a picture may describe it while nothing uses it; nobody else of the same permission may, and once it is used the usage rule applies. */
    public function test_the_uploader_may_set_the_alt_of_their_own_unused_upload_and_nobody_else_with_the_same_permission(): void
    {
        Queue::fake();
        $uploader = $this->actingAsCustomRole([Permission::TAXONOMY_MANAGE]);
        $this->browser(['tab' => 'upload'])->set('files', [UploadedFile::fake()->createWithContent('logo.png', $this->png())]);
        $logo = MediaAssetModel::query()->where('original_name', 'logo.png')->firstOrFail();
        $logo->update(['processing_status' => 'ready', 'variants' => [['tier' => 'thumbnail', 'width' => 10, 'height' => 10, 'quality' => 80, 'path' => 'x-thumbnail.webp']]]);

        $this->assertSame((int) $uploader->id, (int) $logo->uploaded_by, 'the upload recorded who made it');
        $this->assertSame([], MediaRights::requiredFor((int) $logo->id));

        // the uploader: the alt is theirs to set, in the picker and in the library; deleting keeps the library rule
        $component = $this->browser()->call('toggle', $logo->id);
        $this->assertTrue($component->get('altEditable'));
        $component->set('alt', 'Brand logo')->call('confirm')->assertHasNoErrors()->assertDispatched('media-picked');
        $this->assertSame('Brand logo', $logo->fresh()->alt_text);
        $this->assertTrue(MediaResource::saveAltText((int) $logo->id, 'Brand logo, round'));
        $this->assertFalse(MediaRights::mayDelete((int) $logo->id), 'delete follows the library rule: the uploader with the taxonomy permission only may not');

        // another member with the same permission: not
        $this->actingAsCustomRole([Permission::TAXONOMY_MANAGE]);
        $component = $this->browser()->call('toggle', $logo->id);
        $this->assertFalse($component->get('altEditable'));
        $component->set('alt', 'someone else')->call('confirm')->assertHasErrors(['alt']);
        $this->assertFalse(MediaResource::saveAltText((int) $logo->id, 'someone else'));
        $this->assertSame('Brand logo, round', $logo->fresh()->alt_text);

        // the picture is now used on a brand: the usage rule, for the uploader too (taxonomy: yes) ...
        $this->onBrand($logo);
        $this->actingAs(\App\Filament\StaffPanelUser::find($uploader->id), 'staff');
        session()->forget('password_hash_staff');
        app()->forgetScopedInstances();
        $this->assertTrue(MediaRights::mayChangeAlt((int) $logo->id));

        // ... and once a product uses it as well the uploader needs the catalog permission, being the uploader no longer helps
        $this->onProduct($logo);
        $this->assertFalse(MediaRights::mayChangeAlt((int) $logo->id));
    }

    public function test_an_uploader_who_lost_every_upload_permission_or_is_deactivated_may_not_set_the_alt(): void
    {
        $asset = $this->asset(['alt_text' => 'old']);
        $member = $this->actingAsCustomRole([Permission::TAXONOMY_MANAGE]);
        $asset->update(['uploaded_by' => $member->id]);
        $this->assertTrue(MediaRights::mayChangeAlt((int) $asset->id));

        // the same person, now without a media permission
        $other = $this->actingAsCustomRole([Permission::ORDER_VIEW]);
        $asset->update(['uploaded_by' => $other->id]);
        $this->assertFalse(MediaRights::mayChangeAlt((int) $asset->id));

        // the uploader, deactivated since
        $gone = $this->actingAsCustomRole([Permission::TAXONOMY_MANAGE]);
        $asset->update(['uploaded_by' => $gone->id]);
        \EasyCo\Staff\Persistence\Eloquent\StaffModel::query()->whereKey($gone->id)->update(['is_active' => false]);
        $this->assertFalse(MediaRights::mayChangeAlt((int) $asset->id, app(\EasyCo\Staff\Contracts\StaffRepository::class)->findById((string) $gone->id)));

        // an asset that recorded nobody (an older upload, a console one) is not anyone's own
        $asset->update(['uploaded_by' => null]);
        $this->actingAsCustomRole([Permission::TAXONOMY_MANAGE]);
        $this->assertFalse(MediaRights::mayChangeAlt((int) $asset->id));
    }

    public function test_the_alt_of_a_brand_logo_is_changed_by_taxonomy_and_not_by_catalog(): void
    {
        $logo = $this->asset(['alt_text' => 'old']);
        $this->onBrand($logo);

        $this->actingAsCustomRole([Permission::PRODUCT_MANAGE]);
        $this->browser()->call('toggle', $logo->id)->set('alt', 'by catalog')->call('confirm')->assertHasErrors(['alt']);
        $this->assertFalse(MediaResource::saveAltText((int) $logo->id, 'by catalog'));
        $this->assertSame('old', $logo->fresh()->alt_text);

        $this->actingAsCustomRole([Permission::TAXONOMY_MANAGE]);
        $component = $this->browser()->call('toggle', $logo->id);
        $this->assertTrue($component->get('altEditable'));
        $component->set('alt', 'by taxonomy')->call('confirm')->assertHasNoErrors()->assertDispatched('media-picked');
        $this->assertSame('by taxonomy', $logo->fresh()->alt_text);
    }

    public function test_the_picker_reads_alt_text_only_of_the_pictures_it_lists(): void
    {
        $this->actingAsCustomRole([Permission::CONTENT_MANAGE]);
        $listed = $this->asset(['alt_text' => 'listed text']);
        $notListed = $this->asset(['alt_text' => 'hidden text', 'processing_status' => 'failed', 'variants' => null]);

        $this->assertSame('listed text', $this->browser()->call('toggle', $listed->id)->get('alt'));

        $component = $this->browser()->call('toggle', $notListed->id);
        $this->assertSame('', $component->get('alt'), 'a picture the picker does not list gives no text');
        $this->assertFalse($component->get('altEditable'));
    }

    public function test_the_picker_asks_again_on_the_request_that_changes_the_text(): void
    {
        $asset = $this->asset(['alt_text' => 'old']);
        $this->actingAsCustomRole([Permission::CONTENT_MANAGE]);
        $component = $this->browser()->call('toggle', $asset->id)->set('alt', 'new');

        // the picture is used on a product while the dialog is open; the member does not manage products
        $this->onProduct($asset);

        $component->call('confirm')->assertHasErrors(['alt']);
        $this->assertSame('old', $asset->fresh()->alt_text);
    }

    // ---- the library -------------------------------------------------------------------------------------------------------------

    public function test_the_library_details_save_the_alt_only_for_a_member_who_may_change_the_picture(): void
    {
        $asset = $this->asset(['alt_text' => 'old']);
        $this->onProduct($asset);

        $this->actingAsCustomRole([Permission::CONTENT_MANAGE]);
        Livewire::test(ListMedia::class)
            ->callAction(TestAction::make('details')->table($asset), ['alt_text' => 'content edit'])
            ->assertNotified(__('media.rights.refused'));
        $this->assertSame('old', $asset->fresh()->alt_text);

        $this->actingAsCustomRole([Permission::PRODUCT_MANAGE]);
        Livewire::test(ListMedia::class)
            ->callAction(TestAction::make('details')->table($asset), ['alt_text' => 'catalog edit'])
            ->assertNotified(__('media.library.details.saved'));
        $this->assertSame('catalog edit', $asset->fresh()->alt_text);
    }

    public function test_the_single_delete_follows_the_same_rule_and_a_taxonomy_only_member_cannot_delete_an_unused_picture(): void
    {
        $asset = $this->asset();

        $this->actingAsCustomRole([Permission::TAXONOMY_MANAGE]);

        try {
            Livewire::test(ListMedia::class)->callAction([TestAction::make('details')->table($asset), TestAction::make('delete')->table($asset)]);
        } catch (\Throwable) {
            // the action is not authorised for this member
        }

        $this->assertNotNull(MediaAssetModel::query()->find($asset->id), 'nothing was deleted');

        $this->actingAsCustomRole([Permission::PRODUCT_MANAGE]);
        Livewire::test(ListMedia::class)->callAction([TestAction::make('details')->table($asset), TestAction::make('delete')->table($asset)])->assertNotified(__('media.library.delete.done'));
        $this->assertNull(MediaAssetModel::query()->find($asset->id));
    }

    public function test_delete_selected_leaves_what_the_member_may_not_delete_and_says_so(): void
    {
        Queue::fake();
        $a = $this->asset();
        $b = $this->asset();

        $this->actingAsCustomRole([Permission::TAXONOMY_MANAGE]);
        Livewire::test(ListMedia::class)
            ->callTableBulkAction('deleteSelected', [$a, $b])
            ->assertNotified(__('media.rights.selected_refused', ['n' => 2]));

        $this->assertSame(2, MediaAssetModel::query()->whereIn('id', [$a->id, $b->id])->count(), 'nothing was deleted');

        $this->actingAsCustomRole([Permission::CONTENT_MANAGE]);
        Livewire::test(ListMedia::class)->callTableBulkAction('deleteSelected', [$a, $b])->assertNotified(__('media.library.delete.selected_done', ['deleted' => 2, 'skipped' => 0]));
        $this->assertSame(0, MediaAssetModel::query()->whereIn('id', [$a->id, $b->id])->count());
    }

    public function test_delete_all_unused_is_not_offered_to_taxonomy_only_and_a_direct_call_queues_nothing(): void
    {
        Queue::fake();
        $this->asset();

        // the same call, by a member the library rule allows: it queues the run (so the refusal below is the rule's, not a broken call)
        $this->actingAsCustomRole([Permission::CONTENT_MANAGE]);
        Livewire::test(ListMedia::class)->filterTable('use', 'unused')->callAction('deleteAllUnused', ['confirm' => '1'])->assertNotified(__('media.library.delete.all_started'));
        Queue::assertPushed(DeleteUnusedMediaJob::class, 1);
        Cache::flush();

        Queue::fake();
        $this->actingAsCustomRole([Permission::TAXONOMY_MANAGE]);
        $component = Livewire::test(ListMedia::class)->filterTable('use', 'unused');
        $component->assertActionHidden('deleteAllUnused');

        try {
            $component->callAction('deleteAllUnused', ['confirm' => '1']);
        } catch (\Throwable) {
            // not authorised
        }

        Queue::assertNothingPushed();
    }

    // ---- the queued run ----------------------------------------------------------------------------------------------------------

    public function test_the_queued_run_skips_when_the_rule_says_no_and_runs_when_it_says_yes(): void
    {
        $taxonomy = $this->actingAsCustomRole([Permission::TAXONOMY_MANAGE]);
        $catalog = $this->actingAsCustomRole([Permission::PRODUCT_MANAGE]);
        $asset = $this->asset(['path' => 'bench/'.uniqid().'.jpg', 'variants' => null, 'missing_at' => now(), 'size_bytes' => null]);
        $filters = ['use' => 'unused', 'state' => 'missing'];

        $runId = BulkDeleteRun::start($filters, 1, (int) $taxonomy->id);
        (new DeleteUnusedMediaJob($runId, $filters, (int) $taxonomy->id))->handle(app(\App\Media\MediaDeleter::class), app(\App\Services\ActivityLogger::class), app(\App\Services\QueuedActorGuard::class));

        $this->assertNotNull(MediaAssetModel::query()->find($asset->id), 'the taxonomy permission alone does not delete unused pictures');
        $this->assertSame('actor_not_allowed', BulkDeleteRun::progress($runId)['error']);

        $runId = BulkDeleteRun::start($filters, 1, (int) $catalog->id);
        (new DeleteUnusedMediaJob($runId, $filters, (int) $catalog->id))->handle(app(\App\Media\MediaDeleter::class), app(\App\Services\ActivityLogger::class), app(\App\Services\QueuedActorGuard::class));
        $this->assertNull(MediaAssetModel::query()->find($asset->id));
    }
}
