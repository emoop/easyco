<?php

namespace Tests\Feature;

use App\Content\HtmlBlocks\HtmlBlockModel;
use App\Filament\Resources\CategoryResource\Pages\CreateCategory;
use App\Filament\Resources\CategoryResource\Pages\EditCategory;
use App\Filament\StaffPanelUser;
use EasyCo\Catalog\Category;
use EasyCo\Catalog\Contracts\CategoryRepository;
use EasyCo\Catalog\Persistence\Eloquent\CategoryModel;
use EasyCo\Staff\Contracts\PasswordHasher;
use EasyCo\Staff\Contracts\RoleRepository;
use EasyCo\Staff\Contracts\StaffRepository;
use EasyCo\Staff\Seeders\StaffSystemRolesSeeder;
use EasyCo\Staff\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * VAL-4d.2: «Блок отгоре» (`catalog_categories.header_block_id`) is part of the Category aggregate and is written by the repository's one save()
 * with the rest of the category — no second statement beside it. What the two admin pages did with the column before (CD-1b) is characterised here
 * first and stays the same: set on create, set / keep / clear on edit; and the save still fires its model events exactly ONCE (the cache purge and the
 * menu recompile hang on them), now with the header block already in the row.
 */
class CategoryHeaderBlockWriteTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsPanelAdministrator(): void
    {
        $roleRepository = app(RoleRepository::class);
        $role = $roleRepository->findSystemRoleByName('Administrator');

        if ($role === null) {
            app(StaffSystemRolesSeeder::class)->run($roleRepository);
            $role = $roleRepository->findSystemRoleByName('Administrator');
        }

        $staff = Staff::create('administrator@example.com', app(PasswordHasher::class)->hash('password123'), 'Administrator', $role);
        app(StaffRepository::class)->save($staff);
        $this->actingAs(StaffPanelUser::find($staff->id()), 'staff');
    }

    private function block(string $title = 'Banner'): int
    {
        return (int) HtmlBlockModel::query()->create(['title' => $title, 'body' => '<p>x</p>'])->id;
    }

    private function headerOf(string|int $categoryId): ?int
    {
        $value = DB::table('catalog_categories')->where('id', $categoryId)->value('header_block_id');

        return $value === null ? null : (int) $value;
    }

    /** how many times a category was saved while $work ran (one count per saved event) */
    private function savedEventsDuring(callable $work): int
    {
        $saved = 0;
        CategoryModel::saved(static function () use (&$saved): void {
            $saved++;
        });
        $work();

        return $saved;
    }

    private function categoryRow(string|int $id): array
    {
        return (array) DB::table('catalog_categories')->where('id', $id)->first();
    }

    public function test_creating_with_a_header_block_stores_it_with_the_category_and_saves_once(): void
    {
        $this->actingAsPanelAdministrator();
        $block = $this->block();

        $saved = $this->savedEventsDuring(fn () => Livewire::test(CreateCategory::class)
            ->fillForm(['name' => 'Shoes', 'slug' => 'shoes', 'header_block_id' => $block])
            ->call('create')
            ->assertHasNoFormErrors());

        $row = DB::table('catalog_categories')->where('slug', 'shoes')->first();
        $this->assertNotNull($row);
        $this->assertSame($block, $this->headerOf($row->id));
        $this->assertSame('Shoes', $row->name);
        $this->assertNull($row->parent_id);
        $this->assertSame(1, $saved, 'one save, one set of model events: the purge and the menu recompile fire once');
    }

    public function test_creating_without_a_header_block_leaves_it_empty(): void
    {
        $this->actingAsPanelAdministrator();

        Livewire::test(CreateCategory::class)
            ->fillForm(['name' => 'Bags', 'slug' => 'bags'])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertNull($this->headerOf(DB::table('catalog_categories')->where('slug', 'bags')->value('id')));
    }

    public function test_editing_sets_keeps_and_clears_the_header_block_and_each_save_fires_once(): void
    {
        $this->actingAsPanelAdministrator();
        $first = $this->block('First');
        $second = $this->block('Second');
        $category = new Category(id: null, parentId: null, name: 'Shoes', slug: 'shoes');
        app(CategoryRepository::class)->save($category);
        $id = (string) $category->id();

        // set
        $saved = $this->savedEventsDuring(fn () => Livewire::test(EditCategory::class, ['record' => $id])
            ->fillForm(['header_block_id' => $first])->call('save')->assertHasNoFormErrors());
        $this->assertSame($first, $this->headerOf($id));
        $this->assertSame(1, $saved);

        // kept: a save that changes only the name does not touch the block
        Livewire::test(EditCategory::class, ['record' => $id])->fillForm(['name' => 'Boots'])->call('save')->assertHasNoFormErrors();
        $this->assertSame($first, $this->headerOf($id));
        $this->assertSame('Boots', $this->categoryRow($id)['name']);

        // changed
        Livewire::test(EditCategory::class, ['record' => $id])->fillForm(['header_block_id' => $second])->call('save')->assertHasNoFormErrors();
        $this->assertSame($second, $this->headerOf($id));

        // cleared
        Livewire::test(EditCategory::class, ['record' => $id])->fillForm(['header_block_id' => null])->call('save')->assertHasNoFormErrors();
        $this->assertNull($this->headerOf($id));
        $this->assertSame('Boots', $this->categoryRow($id)['name'], 'nothing else moved');
    }

    public function test_the_aggregate_carries_the_block_through_the_repository(): void
    {
        $block = $this->block();
        $category = new Category(id: null, parentId: null, name: 'Hats', slug: 'hats');
        $category->setHeaderBlock((string) $block);
        app(CategoryRepository::class)->save($category);

        $this->assertSame($block, $this->headerOf((string) $category->id()));
        $loaded = app(CategoryRepository::class)->findById((string) $category->id());
        $this->assertSame((string) $block, $loaded->headerBlockId());

        // any other save of a loaded category keeps it (the API, a rename elsewhere): it is part of what was loaded
        $loaded->rename('Caps');
        app(CategoryRepository::class)->save($loaded);
        $this->assertSame($block, $this->headerOf((string) $category->id()));

        $loaded->removeHeaderBlock();
        app(CategoryRepository::class)->save($loaded);
        $this->assertNull($this->headerOf((string) $category->id()));

        $this->expectException(\InvalidArgumentException::class);
        $loaded->setHeaderBlock('');
    }
}
