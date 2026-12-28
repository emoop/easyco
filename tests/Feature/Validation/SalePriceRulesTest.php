<?php

namespace Tests\Feature\Validation;

use App\Filament\Resources\ProductResource\Pages\CreateProduct;
use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Filament\Resources\ProductResource\Pages\EditVariableProduct;
use App\Services\CheckoutLinePricer;
use App\Services\ProductPricingAndStock;
use EasyCo\Catalog\AttributeDefinition;
use EasyCo\Catalog\AttributeValue;
use EasyCo\Catalog\Contracts\AttributeDefinitionRepository;
use EasyCo\Catalog\Contracts\AttributeValueRepository;
use EasyCo\Catalog\Contracts\ProductRepository;
use EasyCo\Catalog\Enums\AttributeType;
use EasyCo\Catalog\Enums\CatalogVisibility;
use EasyCo\Catalog\Enums\ProductStatus;
use EasyCo\Catalog\Product;
use EasyCo\Catalog\VariationAxis;
use EasyCo\Pricing\Contracts\PriceListItemRepository;
use EasyCo\Pricing\Contracts\PriceListRepository;
use EasyCo\Pricing\Contracts\PriceQuote;
use EasyCo\Pricing\DefaultCurrency;
use EasyCo\Pricing\Enums\PriceListItemTargetType;
use EasyCo\Pricing\Exceptions\RestrictedPriceExceedsRegularException;
use EasyCo\Pricing\Money;
use EasyCo\Pricing\Price;
use EasyCo\Pricing\PriceListItem;
use EasyCo\Pricing\Seeders\PricingSystemListsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\Concerns\GivesProductsAShippingClass;
use Tests\TestCase;

/**
 * VAL-1 point 4 (VAL-0 #6, #17): the regular and the manual sale price.
 *  - a manual sale price must be LOWER than the regular price (the form says so on the field; the write itself is refused by
 *    RestrictedPriceWriteGuard, now wired into ProductPricingAndStock);
 *  - a regular or sale price is at least 0.01 (owner decision: a free item is a promo code or a campaign, never a 0 price);
 *  - «on sale» has ONE definition — the final unit price is lower than the regular one — for checkout and the order editor alike.
 */
class SalePriceRulesTest extends TestCase
{
    use GivesProductsAShippingClass;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->giveProductsAShippingClass();
        app(PricingSystemListsSeeder::class)->run(app(PriceListRepository::class));
        $this->actingAsAdministrator();
    }

    /** @return array{0: string, 1: string} */
    private function simpleProduct(?string $regular = null, ?string $sale = null): array
    {
        $product = Product::createSimple('Priced Shirt', 'SKU-PRICED', 'priced-shirt', createdAt: now()->toDateTimeImmutable());
        app(ProductRepository::class)->save($product);
        $variationId = (string) $product->universalVariation()->priceableId();
        $regular === null || app(ProductPricingAndStock::class)->writeRegularPrice($variationId, $regular);
        $sale === null || app(ProductPricingAndStock::class)->writeSalePrice($variationId, $sale);

        return [(string) $product->id(), $variationId];
    }

    /** @return array{0: string, 1: string} */
    private function variableProduct(): array
    {
        $definition = new AttributeDefinition(id: null, code: 'color', name: 'Color', type: AttributeType::SELECT);
        app(AttributeDefinitionRepository::class)->save($definition);
        $black = new AttributeValue(id: null, attributeDefinitionId: $definition->id(), value: 'Black');
        app(AttributeValueRepository::class)->save($black);

        $product = Product::createVariable('Variable Shirt', 'SKU-VAR', 'variable-shirt', createdAt: now()->toDateTimeImmutable());
        $product->declareVariationAxes([new VariationAxis($definition, [$black])]);
        $variation = $product->addStandardVariation([$definition->id() => $black->id()], 'SKU-VAR-BLACK');
        app(ProductRepository::class)->save($product);

        return [(string) $product->id(), (string) $variation->id()];
    }

    // ---- the forms ----------------------------------------------------------------------------------------------------------

    public function test_the_simple_edit_form_refuses_a_sale_price_that_is_not_below_the_regular_one(): void
    {
        [$productId, $variationId] = $this->simpleProduct('50.00');

        foreach (['50.00', '60.00'] as $sale) {
            Livewire::test(EditProduct::class, ['record' => $productId])
                ->fillForm(['sale_price' => $sale])
                ->call('save')
                ->assertHasFormErrors(['sale_price' => [__('products.price.sale_not_below_regular')]]);
        }

        $this->assertNull(app(ProductPricingAndStock::class)->salePriceDisplay($variationId));

        Livewire::test(EditProduct::class, ['record' => $productId])->fillForm(['sale_price' => '49.99'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('49.99', app(ProductPricingAndStock::class)->salePriceDisplay($variationId));
    }

    public function test_the_simple_edit_form_refuses_lowering_the_regular_price_to_the_sale_price(): void
    {
        [$productId] = $this->simpleProduct('50.00', '40.00');

        Livewire::test(EditProduct::class, ['record' => $productId])
            ->fillForm(['regular_price' => '40.00'])
            ->call('save')
            ->assertHasFormErrors(['sale_price' => [__('products.price.sale_not_below_regular')]]);
    }

    public function test_a_zero_regular_or_sale_price_is_a_field_error(): void
    {
        [$productId] = $this->simpleProduct('50.00');

        Livewire::test(EditProduct::class, ['record' => $productId])->fillForm(['regular_price' => '0'])->call('save')
            ->assertHasFormErrors(['regular_price' => [__('products.price.min')]]);
        Livewire::test(EditProduct::class, ['record' => $productId])->fillForm(['sale_price' => '0.00'])->call('save')
            ->assertHasFormErrors(['sale_price' => [__('products.price.min')]]);
        Livewire::test(EditProduct::class, ['record' => $productId])->fillForm(['regular_price' => '0.01'])->call('save')
            ->assertHasNoFormErrors();
    }

    public function test_the_create_form_has_the_same_rules(): void
    {
        $base = ['name' => 'New', 'slug' => 'new', 'base_sku' => 'SKU-NEW', 'status' => ProductStatus::DRAFT->value, 'catalog_visibility' => CatalogVisibility::HIDDEN->value];

        Livewire::test(CreateProduct::class)->fillForm($base + ['regular_price' => '10', 'sale_price' => '10'])->call('create')
            ->assertHasFormErrors(['sale_price' => [__('products.price.sale_not_below_regular')]]);
        Livewire::test(CreateProduct::class)->fillForm($base + ['regular_price' => '0'])->call('create')
            ->assertHasFormErrors(['regular_price' => [__('products.price.min')]]);
    }

    public function test_a_variation_row_sale_price_must_be_below_the_regular_it_falls_back_to(): void
    {
        [$productId, $variationId] = $this->variableProduct();
        app(ProductPricingAndStock::class)->writeRegularPriceForProduct($productId, '30.00');

        $form = Livewire::test(EditVariableProduct::class, ['record' => $productId]);
        $rowKey = array_key_first($form->get('data.existing_variations'));

        // the row has no regular of its own: it is the product's 30.00
        $form->set("data.existing_variations.{$rowKey}.sale_price", '30.00')->call('save')
            ->assertHasFormErrors(["existing_variations.{$rowKey}.sale_price" => [__('products.price.sale_not_below_regular')]]);
        $this->assertNull(app(ProductPricingAndStock::class)->salePriceDisplay($variationId));

        // a row regular of its own is the one that counts
        $form->set("data.existing_variations.{$rowKey}.regular_price", '40.00')->call('save')->assertHasNoFormErrors();
        $this->assertSame('30.00', app(ProductPricingAndStock::class)->salePriceDisplay($variationId));
    }

    public function test_the_product_level_sale_price_must_be_below_the_product_level_regular(): void
    {
        [$productId] = $this->variableProduct();
        app(ProductPricingAndStock::class)->writeRegularPriceForProduct($productId, '30.00');

        Livewire::test(EditVariableProduct::class, ['record' => $productId])
            ->set('data.edit_all', true)
            ->set('data.product_sale_price', '35.00')
            ->call('save')
            ->assertHasFormErrors(['product_sale_price' => [__('products.price.sale_not_below_regular')]]);

        $this->assertNull(app(ProductPricingAndStock::class)->salePriceDisplayForProduct($productId));
    }

    // ---- the write itself (RestrictedPriceWriteGuard) -------------------------------------------------------------------

    public function test_the_write_refuses_a_sale_price_not_below_the_regular_one_whatever_the_caller(): void
    {
        [, $variationId] = $this->simpleProduct('50.00');

        foreach (['50.00', '50.01'] as $sale) {
            try {
                app(ProductPricingAndStock::class)->writeSalePrice($variationId, $sale);
                $this->fail("a manual sale price of {$sale} over a regular 50.00 was written");
            } catch (RestrictedPriceExceedsRegularException) {
            }
        }

        $this->assertNull(app(ProductPricingAndStock::class)->salePriceDisplay($variationId));
    }

    public function test_the_write_checks_a_variation_sale_against_the_product_level_regular_it_falls_back_to(): void
    {
        [$productId, $variationId] = $this->variableProduct();
        app(ProductPricingAndStock::class)->writeRegularPriceForProduct($productId, '30.00');

        $this->expectException(RestrictedPriceExceedsRegularException::class);
        app(ProductPricingAndStock::class)->writeSalePrice($variationId, '31.00');
    }

    public function test_the_write_refuses_a_zero_price(): void
    {
        [, $variationId] = $this->simpleProduct();

        $this->expectException(InvalidArgumentException::class);
        app(ProductPricingAndStock::class)->writeRegularPrice($variationId, '0.00');
    }

    // ---- «on sale» -----------------------------------------------------------------------------------------------------

    public function test_on_sale_means_the_final_price_is_below_the_regular_one(): void
    {
        $eur = DefaultCurrency::get();
        $quote = static fn (int $regular, int $final): PriceQuote => new PriceQuote(Price::inclusiveOfTax(Money::fromMinorUnits($regular, $eur), 0), Price::inclusiveOfTax(Money::fromMinorUnits($final, $eur), 0));

        $this->assertTrue($quote(10000, 8000)->isDiscounted());
        $this->assertFalse($quote(10000, 10000)->isDiscounted());
        $this->assertFalse($quote(10000, 12000)->isDiscounted(), 'a final price ABOVE the regular one is not a sale');

        $this->assertTrue(PriceQuote::isOnSale(Money::fromMinorUnits(10000, $eur), Money::fromMinorUnits(8000, $eur)));
        $this->assertFalse(PriceQuote::isOnSale(Money::fromMinorUnits(10000, $eur), Money::fromMinorUnits(12000, $eur)));
    }

    public function test_checkout_does_not_treat_a_stored_sale_price_above_the_regular_one_as_on_sale(): void
    {
        [, $variationId] = $this->simpleProduct('50.00');

        // a legacy row, written before the guard was wired in: manual sale 60.00 over a regular 50.00
        $manual = app(PriceListRepository::class)->findSystemListByName('Manual Sale');
        app(PriceListItemRepository::class)->save(new PriceListItem(id: null, priceListId: $manual->id(), targetType: PriceListItemTargetType::VARIATION, targetId: $variationId, price: Price::inclusiveOfTax(Money::fromDecimal('60.00', DefaultCurrency::get()), 0)));

        $priced = app(CheckoutLinePricer::class)->priceLine($variationId, 1, DefaultCurrency::get()->code());

        $this->assertFalse($priced->isDiscounted(), 'checkout and the order editor must agree: final above regular is not on sale');
    }
}
