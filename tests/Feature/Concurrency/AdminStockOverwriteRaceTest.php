<?php

namespace Tests\Feature\Concurrency;

use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Filament\Resources\ProductResource\Pages\EditVariableProduct;
use EasyCo\Catalog\AttributeDefinition;
use EasyCo\Catalog\AttributeValue;
use EasyCo\Catalog\Contracts\AttributeDefinitionRepository;
use EasyCo\Catalog\Contracts\AttributeValueRepository;
use EasyCo\Catalog\Contracts\ProductRepository;
use EasyCo\Catalog\Enums\AttributeType;
use EasyCo\Catalog\Product;
use EasyCo\Catalog\VariationAxis;
use EasyCo\Inventory\Contracts\StockLevelRepository;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\GivesProductsAShippingClass;
use Tests\Concerns\RacesTwoSessions;
use Tests\TestCase;

/**
 * VAL-1 point 1 (VAL-0 #2): the admin's product form loaded the stock at 10; a checkout in ANOTHER session sells 3 and commits; the admin
 * then saves. The form must never write its stale 10 over the real 7:
 *  - the stock field left as it was loaded writes nothing (stock stays 7);
 *  - a stock field the admin changed is a compare-and-swap against the loaded 10, which fails: nothing is saved, the admin is told the
 *    current quantity, and the form keeps what was typed.
 */
class AdminStockOverwriteRaceTest extends TestCase
{
    use GivesProductsAShippingClass;
    use RacesTwoSessions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRace();
        $this->giveProductsAShippingClass();
        $this->actingAsAdministrator();
    }

    protected function tearDown(): void
    {
        $this->tearDownRace();
        parent::tearDown();
        $this->assertRaceLeftDatabaseClean();
    }

    /** @return array{0: string, 1: string} product id, universal variation id */
    private function simpleProductWithStock(int $quantity): array
    {
        $suffix = bin2hex(random_bytes(3));
        $product = Product::createSimple('Race Shirt '.$suffix, 'RACE-'.$suffix, 'race-shirt-'.$suffix, createdAt: now()->toDateTimeImmutable());
        app(ProductRepository::class)->save($product);
        $variationId = (string) $product->universalVariation()->priceableId();
        app(StockLevelRepository::class)->increase($variationId, $quantity);

        return [(string) $product->id(), $variationId];
    }

    /** @return array{0: string, 1: string} product id, its one variation id */
    private function variableProductWithStock(int $quantity): array
    {
        $suffix = bin2hex(random_bytes(3));
        $definition = new AttributeDefinition(id: null, code: 'race_color_'.$suffix, name: 'Color '.$suffix, type: AttributeType::SELECT);
        app(AttributeDefinitionRepository::class)->save($definition);
        $black = new AttributeValue(id: null, attributeDefinitionId: $definition->id(), value: 'Black');
        app(AttributeValueRepository::class)->save($black);

        $product = Product::createVariable('Race Variable '.$suffix, 'RACEV-'.$suffix, 'race-variable-'.$suffix, createdAt: now()->toDateTimeImmutable());
        $product->declareVariationAxes([new VariationAxis($definition, [$black])]);
        $variation = $product->addStandardVariation([$definition->id() => $black->id()], 'RACEV-'.$suffix.'-BLACK');
        app(ProductRepository::class)->save($product);
        app(StockLevelRepository::class)->increase((string) $variation->id(), $quantity);

        return [(string) $product->id(), (string) $variation->id()];
    }

    /** Session B: a checkout sells $amount units and commits. */
    private function checkoutSellsOnB(string $variationId, int $amount): void
    {
        $this->committedOnB(fn () => app(StockLevelRepository::class)->decrease($variationId, $amount));
    }

    private function stock(string $variationId): int
    {
        return (int) DB::table('stock_levels')->where('variation_id', $variationId)->value('quantity');
    }

    public function test_simple_product_saved_with_the_stock_field_unchanged_keeps_the_stock_the_checkout_left(): void
    {
        [$productId, $variationId] = $this->simpleProductWithStock(10);

        $form = Livewire::test(EditProduct::class, ['record' => $productId])->assertFormSet(['stock_quantity' => 10]);
        $this->checkoutSellsOnB($variationId, 3);

        $form->fillForm(['name' => 'Race Shirt renamed'])->call('save')->assertHasNoFormErrors();

        $this->assertSame(7, $this->stock($variationId), 'the stale 10 the form loaded was written over the 7 the checkout left');
        $this->assertSame('Race Shirt renamed', DB::table('catalog_products')->where('id', $productId)->value('name'));
    }

    public function test_simple_product_saved_with_a_changed_stock_after_a_sale_is_refused_and_keeps_what_was_typed(): void
    {
        [$productId, $variationId] = $this->simpleProductWithStock(10);

        $form = Livewire::test(EditProduct::class, ['record' => $productId]);
        $this->checkoutSellsOnB($variationId, 3);

        $form->fillForm(['stock_quantity' => 15, 'name' => 'Race Shirt renamed'])->call('save');

        $this->assertSame(7, $this->stock($variationId), 'a changed stock field must be a compare-and-swap against the loaded 10');
        $this->assertNotSame('Race Shirt renamed', DB::table('catalog_products')->where('id', $productId)->value('name'), 'nothing is saved when the stock moved');
        $sku = (string) DB::table('catalog_variations')->where('id', $variationId)->value('sku');
        $form->assertNotified(__('products.stock.changed', ['variation' => $sku, 'current' => 7]));
        $form->assertFormSet(['stock_quantity' => 15, 'name' => 'Race Shirt renamed']);

        // «Провери и запази отново»: the admin saw 7 and saves 15 again — now it is a swap against 7, and it holds
        $form->call('save')->assertHasNoFormErrors();
        $this->assertSame(15, $this->stock($variationId));
    }

    public function test_variable_product_saved_with_the_stock_field_unchanged_keeps_the_stock_the_checkout_left(): void
    {
        [$productId, $variationId] = $this->variableProductWithStock(10);

        $form = Livewire::test(EditVariableProduct::class, ['record' => $productId]);
        $this->checkoutSellsOnB($variationId, 3);

        $form->call('save')->assertHasNoFormErrors();

        $this->assertSame(7, $this->stock($variationId), 'the stale 10 the form loaded was written over the 7 the checkout left');
    }

    public function test_variable_product_saved_with_a_changed_stock_after_a_sale_is_refused(): void
    {
        [$productId, $variationId] = $this->variableProductWithStock(10);

        $form = Livewire::test(EditVariableProduct::class, ['record' => $productId]);
        $rowKey = array_key_first($form->get('data.existing_variations'));
        $this->checkoutSellsOnB($variationId, 3);

        $form->set("data.existing_variations.{$rowKey}.stock_quantity", 15)->call('save');

        $this->assertSame(7, $this->stock($variationId));
        $sku = (string) DB::table('catalog_variations')->where('id', $variationId)->value('sku');
        $form->assertNotified(__('products.stock.changed', ['variation' => $sku, 'current' => 7]));
        $this->assertEquals(15, $form->get("data.existing_variations.{$rowKey}.stock_quantity"), 'the form keeps what was typed');
    }
}
