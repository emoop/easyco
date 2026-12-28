<?php

namespace Tests\Feature;

use App\Filament\Resources\TagResource;
use App\Filament\Resources\TagResource\Pages\CreateTag;
use App\Filament\Resources\TagResource\Pages\EditTag;
use App\Filament\Resources\TagResource\Pages\ListTags;
use App\Filament\Resources\ProductResource;
use App\Filament\Resources\ProductResource\Pages\ListProducts;
use App\Filament\StaffPanelUser;
use EasyCo\Catalog\Contracts\ProductRepository;
use EasyCo\Catalog\Contracts\ProductTagRepository;
use EasyCo\Catalog\Contracts\TagRepository;
use EasyCo\Catalog\Persistence\Eloquent\TagModel;
use EasyCo\Catalog\Persistence\Eloquent\ProductModel;
use EasyCo\Catalog\Product;
use EasyCo\Catalog\ProductTag;
use EasyCo\Catalog\Tag;
use EasyCo\Staff\Contracts\PasswordHasher;
use EasyCo\Staff\Contracts\RoleRepository;
use EasyCo\Staff\Contracts\StaffRepository;
use EasyCo\Staff\Seeders\StaffSystemRolesSeeder;
use EasyCo\Staff\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class TagResourceTest extends TestCase
{
    use RefreshDatabase;

    private function staffWithRole(string $roleName): StaffPanelUser
    {
        $roleRepository = app(RoleRepository::class);
        $role = $roleRepository->findSystemRoleByName($roleName);

        if ($role === null) {
            app(StaffSystemRolesSeeder::class)->run($roleRepository);
            $role = $roleRepository->findSystemRoleByName($roleName);
        }

        $email = strtolower(str_replace(' ', '.', $roleName)).'@example.com';
        $staff = Staff::create($email, app(PasswordHasher::class)->hash('password123'), $roleName, $role);
        app(StaffRepository::class)->save($staff);

        return StaffPanelUser::find($staff->id());
    }

    private function actingAsPanelAdministrator(): StaffPanelUser
    {
        $model = $this->staffWithRole('Administrator');
        $this->actingAs($model, 'staff');

        return $model;
    }

    public function test_creating_a_tag_persists_it_through_the_domain_layer(): void
    {
        $this->actingAsPanelAdministrator();

        Livewire::test(CreateTag::class)
            ->fillForm(['name' => 'Summer', 'slug' => 'summer'])
            ->call('create')
            ->assertHasNoFormErrors();

        $tag = app(TagRepository::class)->all()[0] ?? null;

        $this->assertNotNull($tag);
        $this->assertSame('Summer', $tag->name());
        $this->assertSame('summer', $tag->slug());
    }

    public function test_editing_a_tag_updates_it_through_the_domain_layer(): void
    {
        $this->actingAsPanelAdministrator();

        $tag = new Tag(id: null, name: 'Summer', slug: 'summer');
        app(TagRepository::class)->save($tag);

        Livewire::test(EditTag::class, ['record' => $tag->id()])
            ->fillForm(['name' => 'Summer Sale', 'slug' => 'summer-sale'])
            ->call('save')
            ->assertHasNoFormErrors();

        $reloaded = app(TagRepository::class)->findById($tag->id());

        $this->assertSame('Summer Sale', $reloaded->name());
        $this->assertSame('summer-sale', $reloaded->slug());
    }

    public function test_a_duplicate_slug_is_rejected_on_create(): void
    {
        $this->actingAsPanelAdministrator();

        app(TagRepository::class)->save(new Tag(id: null, name: 'Summer', slug: 'colliding-slug'));

        Livewire::test(CreateTag::class)
            ->fillForm(['name' => 'Not Summer', 'slug' => 'colliding-slug'])
            ->call('create')
            ->assertHasFormErrors(['slug']);
    }

    public function test_a_duplicate_slug_is_rejected_on_edit(): void
    {
        $this->actingAsPanelAdministrator();

        app(TagRepository::class)->save(new Tag(id: null, name: 'Summer', slug: 'summer'));
        $winter = new Tag(id: null, name: 'Winter', slug: 'winter');
        app(TagRepository::class)->save($winter);

        Livewire::test(EditTag::class, ['record' => $winter->id()])
            ->fillForm(['slug' => 'summer'])
            ->call('save')
            ->assertHasFormErrors(['slug']);
    }

    public function test_editing_a_tag_with_its_own_unchanged_slug_does_not_false_positive(): void
    {
        $this->actingAsPanelAdministrator();

        $tag = new Tag(id: null, name: 'Summer', slug: 'summer');
        app(TagRepository::class)->save($tag);

        Livewire::test(EditTag::class, ['record' => $tag->id()])
            ->fillForm(['name' => 'Summer', 'slug' => 'summer'])
            ->call('save')
            ->assertHasNoFormErrors();
    }

    /** See BrandResourceTest's identical test for the full reasoning — same "Show Tags field" toggle, same closed nav+direct-URL gap. */
    public function test_the_resource_is_fully_hidden_when_the_tags_field_setting_is_off(): void
    {
        $this->actingAsPanelAdministrator();

        app(\App\Settings\Contracts\SiteSettingsRepository::class)->set('catalog.tags_field_enabled', '0');

        $this->assertFalse(TagResource::canViewAny());
        $this->get(TagResource::getUrl('index'))->assertForbidden();

        app(\App\Settings\Contracts\SiteSettingsRepository::class)->set('catalog.tags_field_enabled', '1');

        $this->assertTrue(TagResource::canViewAny());
        $this->get(TagResource::getUrl('index'))->assertOk();
    }

    public function test_the_real_permission_matrix_across_all_three_shipped_roles(): void
    {
        $this->actingAsPanelAdministrator();
        $this->get(TagResource::getUrl('index'))->assertOk();
        $this->get(TagResource::getUrl('create'))->assertOk();

        $manager = $this->staffWithRole('Manager');
        $this->actingAs($manager, 'staff');
        session()->forget('password_hash_staff');
        $this->get(TagResource::getUrl('index'))->assertOk();
        $this->get(TagResource::getUrl('create'))->assertOk();

        $productEntry = $this->staffWithRole('Product Entry');
        $this->actingAs($productEntry, 'staff');
        session()->forget('password_hash_staff');
        $this->get(TagResource::getUrl('index'))->assertOk();
        $this->get(TagResource::getUrl('create'))->assertForbidden();
    }

    public function test_a_tags_row_navigates_to_view_and_edit_button_visibility_matches_permission(): void
    {
        $this->actingAsPanelAdministrator();

        $tag = new Tag(id: null, name: 'Summer', slug: 'summer');
        app(TagRepository::class)->save($tag);
        $tagModel = TagModel::find($tag->id());

        $component = Livewire::test(ListTags::class);

        $component->assertTableActionVisible('edit', $tagModel);

        $recordUrl = $component->instance()->getTable()->getRecordUrl($tagModel);
        $this->assertSame(TagResource::getUrl('view', ['record' => $tagModel]), $recordUrl);

        $this->get($recordUrl)->assertOk();
        $this->get(TagResource::getUrl('edit', ['record' => $tagModel]))->assertOk();

        $productEntry = $this->staffWithRole('Product Entry');
        $this->actingAs($productEntry, 'staff');
        session()->forget('password_hash_staff');

        $componentAsProductEntry = Livewire::test(ListTags::class);
        $componentAsProductEntry->assertTableActionHidden('edit', $tagModel);

        $this->get(TagResource::getUrl('view', ['record' => $tagModel]))->assertOk();
        $this->get(TagResource::getUrl('edit', ['record' => $tagModel]))->assertForbidden();
    }

    public function test_the_count_column_shows_the_real_number_of_products_using_this_tag(): void
    {
        $this->actingAsPanelAdministrator();

        $tag = new Tag(id: null, name: 'Summer', slug: 'summer');
        app(TagRepository::class)->save($tag);

        for ($i = 1; $i <= 3; $i++) {
            $product = Product::createSimple("Product {$i}", "SKU-{$i}", "product-{$i}", createdAt: now()->toDateTimeImmutable());
            app(ProductRepository::class)->save($product);
            app(ProductTagRepository::class)->save(new ProductTag(id: null, productId: $product->id(), tagId: $tag->id()));
        }

        $component = Livewire::test(ListTags::class);

        $component->assertTableColumnStateSet('products_count', 3, record: TagModel::find($tag->id()));
    }

    public function test_delete_is_blocked_when_the_tag_is_still_in_use(): void
    {
        $this->actingAsPanelAdministrator();

        $tag = new Tag(id: null, name: 'Summer', slug: 'summer');
        app(TagRepository::class)->save($tag);

        $product = Product::createSimple('Air Max', 'SKU-1', 'air-max', createdAt: now()->toDateTimeImmutable());
        app(ProductRepository::class)->save($product);
        app(ProductTagRepository::class)->save(new ProductTag(id: null, productId: $product->id(), tagId: $tag->id()));

        Livewire::test(ListTags::class)
            ->callTableAction('delete', TagModel::find($tag->id()))
            ->assertNotified();

        $this->assertNotNull(app(TagRepository::class)->findById($tag->id()));
    }

    public function test_delete_succeeds_when_the_tag_is_genuinely_unused(): void
    {
        $this->actingAsPanelAdministrator();

        $tag = new Tag(id: null, name: 'Summer', slug: 'summer');
        app(TagRepository::class)->save($tag);

        Livewire::test(ListTags::class)
            ->callTableAction('delete', TagModel::find($tag->id()));

        $this->assertNull(app(TagRepository::class)->findById($tag->id()));
    }

    /**
     * The drill-down page is retired — products_count's ->url() now
     * redirects into ProductResource's own real list, pre-filtered via
     * the NEW 'tags' SelectFilter (Filament's real #[Url(as: 'filters')]
     * binding on ListRecords::$tableFilters). Only this tag's own
     * products may appear. Also exercises the filter directly as a
     * normal, manually-usable one (options list included).
     */
    public function test_the_products_count_link_redirects_into_products_filtered_to_that_tag_only(): void
    {
        $this->actingAsPanelAdministrator();

        $summer = new Tag(id: null, name: 'Summer', slug: 'summer');
        app(TagRepository::class)->save($summer);
        $winter = new Tag(id: null, name: 'Winter', slug: 'winter');
        app(TagRepository::class)->save($winter);

        $summerProduct = Product::createSimple('Light Summer Dress', 'SKU-SUMMER', 'light-summer-dress', createdAt: now()->toDateTimeImmutable());
        app(ProductRepository::class)->save($summerProduct);
        app(ProductTagRepository::class)->save(new ProductTag(id: null, productId: $summerProduct->id(), tagId: $summer->id()));

        $winterProduct = Product::createSimple('Heavy Winter Parka', 'SKU-WINTER', 'heavy-winter-parka', createdAt: now()->toDateTimeImmutable());
        app(ProductRepository::class)->save($winterProduct);
        app(ProductTagRepository::class)->save(new ProductTag(id: null, productId: $winterProduct->id(), tagId: $winter->id()));

        $untagged = Product::createSimple('Plain Untagged Glove', 'SKU-NONE', 'plain-untagged-glove', createdAt: now()->toDateTimeImmutable());
        app(ProductRepository::class)->save($untagged);

        $summerModel = TagModel::find($summer->id());
        $component = Livewire::test(ListTags::class);
        $component->assertTableColumnStateSet('products_count', 1, record: $summerModel);

        $column = $component->instance()->getTable()->getColumn('products_count')->record($summerModel);
        $generatedUrl = $column->getUrl($column->getState());
        $this->assertNotNull($generatedUrl);
        $this->assertStringContainsString(ProductResource::getUrl('index'), $generatedUrl);

        Livewire::test(ListProducts::class)
            ->set('statusView', 'all')
            ->filterTable('tags', $summer->id())
            ->assertCanSeeTableRecords([ProductModel::find($summerProduct->id())])
            ->assertCanNotSeeTableRecords([
                ProductModel::find($winterProduct->id()),
                ProductModel::find($untagged->id()),
            ]);

        $this->get($generatedUrl)
            ->assertOk()
            ->assertSee('Light Summer Dress')
            ->assertDontSee('Heavy Winter Parka')
            ->assertDontSee('Plain Untagged Glove');
    }

    /** The retired route genuinely no longer exists — not silently still reachable. */
    public function test_the_old_products_drill_down_route_no_longer_exists(): void
    {
        $this->actingAsPanelAdministrator();

        $tag = new Tag(id: null, name: 'Summer', slug: 'summer');
        app(TagRepository::class)->save($tag);

        $this->get('/admin/tags/'.$tag->id().'/products')->assertNotFound();
    }
}
