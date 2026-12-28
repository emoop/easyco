<?php

namespace Tests\Feature\Validation;

use App\Filament\Resources\ProductResource\Pages\CreateProduct;
use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Filament\Resources\ProductResource\Pages\EditVariableProduct;
use EasyCo\Catalog\AttributeDefinition;
use EasyCo\Catalog\AttributeValue;
use EasyCo\Catalog\Contracts\AttributeDefinitionRepository;
use EasyCo\Catalog\Contracts\AttributeValueRepository;
use EasyCo\Catalog\Contracts\ProductRepository;
use EasyCo\Catalog\Enums\AttributeType;
use EasyCo\Catalog\Enums\CatalogVisibility;
use EasyCo\Catalog\Enums\ProductStatus;
use EasyCo\Catalog\Persistence\Eloquent\ProductModel;
use EasyCo\Catalog\Product;
use EasyCo\Catalog\VariationAxis;
use EasyCo\Inventory\Contracts\StockLevelRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\GivesProductsAShippingClass;
use Tests\TestCase;

/**
 * VAL-1 point 1 (VAL-0 #2): the stock fields of the product forms and the stock API.
 *  - a blank stock field on EDIT is a field error («Въведи наличност»), never a silent 0;
 *  - every stock input stops at the column's width (unsigned INT, 4294967295) with a field error, never a database error;
 *  - PUT /api/variations/{id}/stock keeps its absolute set, and with `expected_quantity` it is a compare-and-swap: 409 + the current
 *    quantity when the stock is no longer what the caller expected.
 */
class StockFieldsAndApiTest extends TestCase
{
    use GivesProductsAShippingClass;
    use RefreshDatabase;

    private const COLUMN_MAX = 4294967295;

    protected function setUp(): void
    {
        parent::setUp();
        $this->giveProductsAShippingClass();
        $this->actingAsAdministrator();
    }

    /** @return array{0: string, 1: string} */
    private function simpleProductWithStock(int $quantity): array
    {
        $product = Product::createSimple('Plain Shirt', 'SKU-PLAIN', 'plain-shirt', createdAt: now()->toDateTimeImmutable());
        app(ProductRepository::class)->save($product);
        $variationId = (string) $product->universalVariation()->priceableId();
        $quantity > 0 && app(StockLevelRepository::class)->increase($variationId, $quantity);

        return [(string) $product->id(), $variationId];
    }

    /** @return array{0: string, 1: string} */
    private function variableProductWithStock(int $quantity): array
    {
        $definition = new AttributeDefinition(id: null, code: 'color', name: 'Color', type: AttributeType::SELECT);
        app(AttributeDefinitionRepository::class)->save($definition);
        $black = new AttributeValue(id: null, attributeDefinitionId: $definition->id(), value: 'Black');
        app(AttributeValueRepository::class)->save($black);

        $product = Product::createVariable('Variable Shirt', 'SKU-VAR', 'variable-shirt', createdAt: now()->toDateTimeImmutable());
        $product->declareVariationAxes([new VariationAxis($definition, [$black])]);
        $variation = $product->addStandardVariation([$definition->id() => $black->id()], 'SKU-VAR-BLACK');
        app(ProductRepository::class)->save($product);
        app(StockLevelRepository::class)->increase((string) $variation->id(), $quantity);

        return [(string) $product->id(), (string) $variation->id()];
    }

    private function stock(string $variationId): int
    {
        return (int) DB::table('stock_levels')->where('variation_id', $variationId)->value('quantity');
    }

    // ---- the blank field --------------------------------------------------------------------------------------------------------

    public function test_a_blank_stock_field_on_the_simple_edit_page_is_a_field_error_not_zero(): void
    {
        [$productId, $variationId] = $this->simpleProductWithStock(8);

        Livewire::test(EditProduct::class, ['record' => $productId])
            ->fillForm(['stock_quantity' => ''])
            ->call('save')
            ->assertHasFormErrors(['stock_quantity' => [__('products.stock.required')]]);

        $this->assertSame(8, $this->stock($variationId));
    }

    public function test_a_blank_stock_field_on_a_variation_row_is_a_field_error_not_zero(): void
    {
        [$productId, $variationId] = $this->variableProductWithStock(8);

        $form = Livewire::test(EditVariableProduct::class, ['record' => $productId]);
        $rowKey = array_key_first($form->get('data.existing_variations'));

        $form->set("data.existing_variations.{$rowKey}.stock_quantity", '')
            ->call('save')
            ->assertHasFormErrors(["existing_variations.{$rowKey}.stock_quantity" => [__('products.stock.required')]]);

        $this->assertSame(8, $this->stock($variationId));
    }

    public function test_a_blank_stock_field_on_create_still_means_no_stock_yet(): void
    {
        Livewire::test(CreateProduct::class)
            ->fillForm([
                'name' => 'New Shirt', 'slug' => 'new-shirt', 'base_sku' => 'SKU-NEW',
                'status' => ProductStatus::DRAFT->value, 'catalog_visibility' => CatalogVisibility::HIDDEN->value,
                'stock_quantity' => '',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $variationId = (string) ProductModel::where('slug', 'new-shirt')->firstOrFail()->variations()->value('id');
        $this->assertSame(0, $this->stock($variationId));
    }

    // ---- the maximum ------------------------------------------------------------------------------------------------------------

    public function test_the_simple_stock_field_accepts_the_column_maximum_and_refuses_one_more(): void
    {
        [$productId, $variationId] = $this->simpleProductWithStock(0);

        Livewire::test(EditProduct::class, ['record' => $productId])
            ->fillForm(['stock_quantity' => self::COLUMN_MAX + 1])
            ->call('save')
            ->assertHasFormErrors(['stock_quantity' => 'max']);
        $this->assertSame(0, $this->stock($variationId));

        Livewire::test(EditProduct::class, ['record' => $productId])
            ->fillForm(['stock_quantity' => self::COLUMN_MAX])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame(self::COLUMN_MAX, $this->stock($variationId));
    }

    public function test_the_create_stock_field_refuses_more_than_the_column_holds(): void
    {
        Livewire::test(CreateProduct::class)
            ->fillForm([
                'name' => 'Huge Shirt', 'slug' => 'huge-shirt', 'base_sku' => 'SKU-HUGE',
                'status' => ProductStatus::DRAFT->value, 'catalog_visibility' => CatalogVisibility::HIDDEN->value,
                'stock_quantity' => self::COLUMN_MAX + 1,
            ])
            ->call('create')
            ->assertHasFormErrors(['stock_quantity' => 'max']);
    }

    public function test_the_variation_row_and_bulk_stock_fields_refuse_more_than_the_column_holds(): void
    {
        [$productId, $variationId] = $this->variableProductWithStock(8);

        $form = Livewire::test(EditVariableProduct::class, ['record' => $productId]);
        $rowKey = array_key_first($form->get('data.existing_variations'));

        $form->set("data.existing_variations.{$rowKey}.stock_quantity", self::COLUMN_MAX + 1)
            ->call('save')
            ->assertHasFormErrors(["existing_variations.{$rowKey}.stock_quantity" => 'max']);
        $this->assertSame(8, $this->stock($variationId));

        $form->set('data.edit_all', true)
            ->set('data.bulk_stock_quantity', self::COLUMN_MAX + 1)
            ->call('save')
            ->assertHasFormErrors(['bulk_stock_quantity' => 'max']);
        $this->assertSame(8, $this->stock($variationId));
    }

    // ---- the API ----------------------------------------------------------------------------------------------------------------

    public function test_api_without_expected_quantity_keeps_the_absolute_set(): void
    {
        [, $variationId] = $this->simpleProductWithStock(8);

        $this->putJson("/api/variations/{$variationId}/stock", ['quantity' => 30])
            ->assertOk()
            ->assertJson(['variation_id' => $variationId, 'quantity' => 30]);

        $this->assertSame(30, $this->stock($variationId));
    }

    public function test_api_with_the_expected_quantity_matching_sets_the_stock(): void
    {
        [, $variationId] = $this->simpleProductWithStock(8);

        $this->putJson("/api/variations/{$variationId}/stock", ['quantity' => 30, 'expected_quantity' => 8])
            ->assertOk()
            ->assertJson(['variation_id' => $variationId, 'quantity' => 30]);

        $this->assertSame(30, $this->stock($variationId));
    }

    public function test_api_with_a_stale_expected_quantity_is_409_with_the_current_quantity_and_changes_nothing(): void
    {
        [, $variationId] = $this->simpleProductWithStock(8);
        app(StockLevelRepository::class)->decrease($variationId, 3);

        $this->putJson("/api/variations/{$variationId}/stock", ['quantity' => 30, 'expected_quantity' => 8])
            ->assertStatus(409)
            ->assertJson(['variation_id' => $variationId, 'current_quantity' => 5]);

        $this->assertSame(5, $this->stock($variationId));
    }

    public function test_api_expected_quantity_zero_matches_a_variation_with_no_stock_row_yet(): void
    {
        [, $variationId] = $this->simpleProductWithStock(0);

        $this->putJson("/api/variations/{$variationId}/stock", ['quantity' => 4, 'expected_quantity' => 0])->assertOk();

        $this->assertSame(4, $this->stock($variationId));
    }

    public function test_api_expected_quantity_must_be_a_whole_number_in_the_column_range(): void
    {
        [, $variationId] = $this->simpleProductWithStock(8);

        foreach ([-1, 'x', self::COLUMN_MAX + 1, 1.5] as $bad) {
            $this->putJson("/api/variations/{$variationId}/stock", ['quantity' => 30, 'expected_quantity' => $bad])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['expected_quantity']);
        }

        $this->assertSame(8, $this->stock($variationId));
    }
}
