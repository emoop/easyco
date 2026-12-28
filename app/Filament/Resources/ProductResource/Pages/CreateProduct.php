<?php

namespace App\Filament\Resources\ProductResource\Pages;

use App\Filament\Resources\ProductResource;
use App\Media\SyncsProductPhotos;
use App\Services\ActivityLogger;
use App\Services\ProductPricingAndStock;
use App\Services\VariationWeightWriter;
use EasyCo\Catalog\Contracts\ProductCategoryRepository;
use EasyCo\Catalog\Contracts\ProductRepository;
use EasyCo\Catalog\Contracts\ProductTagRepository;
use EasyCo\Catalog\Enums\CatalogVisibility;
use EasyCo\Catalog\Enums\ProductStatus;
use EasyCo\Catalog\Persistence\Eloquent\ProductModel;
use EasyCo\Catalog\Product;
use EasyCo\Catalog\ProductCategory;
use EasyCo\Catalog\ProductTag;
use EasyCo\Extensibility\Hook;
use EasyCo\Media\Contracts\ProductMediaRepository;
use EasyCo\Media\Enums\MediaType;
use EasyCo\Media\Exceptions\MediaLimitExceededException;
use EasyCo\Media\ProductMedia;
use EasyCo\Media\ProductMediaCountGuard;
use EasyCo\Media\VideoCountGuard;
use EasyCo\Staff\Enums\Permission;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Write-interception per admin-panel-design.md §5 — every write goes
 * through the real domain Product + ProductRepository, never a raw
 * Eloquent ::create(). Mirrors ProductController::store()'s own
 * base_sku/slug/barcode Hook sequence exactly.
 *
 * SINGLE save(), not the two-save sequence a first read of the task
 * might suggest: setDescriptiveAttribute() is purely in-memory (no
 * product id involved — keyed by attribute_definition_id), and
 * EloquentProductRepository::save() itself persists the Product row,
 * the universal Variation, AND descriptive attributes together inside
 * one DB::transaction() (confirmed by reading save()'s real body).
 * Building the whole aggregate in memory first, then calling save()
 * exactly once, is both simpler and more correct than saving twice.
 * Categories/tags/media genuinely do need the real post-save product
 * id (they reference it by a real foreign key), so those three steps
 * come after the single save() call, not before.
 *
 * WRAPPED IN ITS OWN DB::transaction() — a real, confirmed gap found
 * while testing the media-limit rejection: Filament's own
 * beginDatabaseTransaction()/rollBackDatabaseTransaction() (which a
 * thrown Halt normally triggers) are real no-ops here, because
 * Panel::hasDatabaseTransactions() defaults to false and
 * AdminPanelProvider never opts in. Without this explicit wrap, a
 * media-limit rejection on photo N+1 left the Product and its first N
 * photos fully committed — exactly the half-created state this method
 * is supposed to prevent. Scoped to this Resource only, not a
 * panel-wide ->databaseTransactions(true) change, which would alter
 * every other write-interception page's behavior well outside this
 * task's scope.
 */
class CreateProduct extends CreateRecord
{
    use SyncsProductCollections;
    use SyncsProductPhotos;

    protected static string $resource = ProductResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        try {
            $created = DB::transaction(function () use ($data): Model {
                $created = $this->createProduct($data);
                // P4b: the texts of the «Информация» tab, saved with the product (the same transaction)
                \App\Storefront\Sections\SectionTexts::save((int) $created->getKey(), is_array($data['section_texts'] ?? null) ? $data['section_texts'] : [], \App\Storefront\Sections\SectionTexts::formKeys(), is_array($data['section_shown'] ?? null) ? $data['section_shown'] : [], \App\Storefront\Sections\SectionTexts::switchKeys());

                return $created;
            });
        } catch (\EasyCo\Pricing\Exceptions\RestrictedPriceExceedsRegularException) {
            // VAL-1: the write-time guard refused a sale price not below its regular one (the form's own rules stop this first; this
            // is a submission that got past them). The transaction above has rolled back: nothing is saved.
            Notification::make()->title(__('products.price.not_saved'))->danger()->send();

            throw new Halt;
        }

        // After the commit: ShippingClassAssigner is its own write (one audit entry, hook after commit).
        ProductResource::applyShippingClass('product', (string) $created->id, $data['shipping_class'] ?? null, null);

        return $created;
    }

    private function createProduct(array $data): Model
    {
        $baseSku = Hook::apply('catalog.product.base_sku', $data['base_sku'] ?? '');
        $slug = Hook::apply('catalog.product.slug', $data['slug'] ?? '', $data['name']);

        $product = Product::createSimple($data['name'], $baseSku, $slug, now()->toDateTimeImmutable());

        if (filled($data['description'] ?? null)) {
            $product->changeDescription($data['description']);
        }

        match ($data['status'] ?? ProductStatus::DRAFT->value) {
            ProductStatus::ACTIVE->value => $product->publish(),
            ProductStatus::ARCHIVED->value => $product->archive(),
            default => $product->markAsDraft(),
        };

        $product->setCatalogVisibility(CatalogVisibility::from($data['catalog_visibility'] ?? CatalogVisibility::HIDDEN->value));
        $product->setFeatured((bool) ($data['is_featured'] ?? false));
        $product->assignBrand($data['brand_id'] ?? null);
        $product->assignSeason($data['season_id'] ?? null);
        $product->assignProductGroup($data['product_group_id'] ?? null);

        $universal = $product->universalVariation();

        $barcode = Hook::apply('catalog.variation.barcode', $data['barcode'] ?? '', $universal);
        if ($barcode !== '') {
            $universal->setBarcode($barcode);
        }

        $universal->setPurchasable((bool) ($data['is_purchasable'] ?? true));

        // MEAS-1: the weight in whole grams, empty = unknown (no log row on create: logCreated() below covers the new product)
        if (array_key_exists('weight_grams', $data)) {
            $universal->setDimensions(VariationWeightWriter::normalize($data['weight_grams']), null, null, null);
        }

        // Must run BEFORE save() below — setDescriptiveAttribute() is
        // purely in-memory (see this class's own "single save()" docblock).
        // $product->id() is still null here; ProductResource::
        // syncDescriptiveAttributesFromPickerRows() itself skips its own
        // logFieldChanged() calls in that case (a real TypeError found
        // and fixed while testing this — see that method's own
        // docblock), which also correctly preserves this page's
        // original behavior: no per-field descriptive-attribute log
        // entries on creation, only logCreated() below.
        ProductResource::syncDescriptiveAttributesFromPickerRows($product, $data['descriptive_attributes_picker'] ?? [], app(ActivityLogger::class));

        app(ProductRepository::class)->save($product);

        $productId = $product->id();

        foreach ($data['categories'] ?? [] as $categoryId) {
            app(ProductCategoryRepository::class)->save(
                new ProductCategory(id: null, productId: $productId, categoryId: (string) $categoryId)
            );
        }

        $this->syncProductCollections((string) $productId, $data, true);

        foreach ($data['tags'] ?? [] as $tagId) {
            app(ProductTagRepository::class)->save(
                new ProductTag(id: null, productId: $productId, tagId: (string) $tagId)
            );
        }

        // ML-3: the photos are media IDS from the picker (main_photo_id is always sort_order 0, gallery_photo_ids follow — still ONE ordered
        // image collection underneath, ProductMedia's "no is_primary field" decision), attached through ProductPhotoSync with the count guard.
        $this->syncProductPhotos($productId, $data);

        // Phase 2 — Price + Stock, keyed by the universal Variation's
        // own priceableId(), which only exists now that save() above
        // has run. Presence-based, not diff-based (there is no "current
        // value" to diff against on a brand-new product) — mirrors how
        // descriptive attributes are handled above: submit-if-present.
        // PRICE_MANAGE/COST_MANAGE re-checked here explicitly, not
        // trusted from the form's own ->disabled() state alone — see
        // ProductResource::priceStockTabComponents()'s own docblock for
        // the real, confirmed reason a merely-disabled Filament field
        // still dehydrates its submitted value.
        $priceableId = $universal->priceableId();
        $pricingAndStock = app(ProductPricingAndStock::class);

        if (ProductResource::staffHasPermission(Permission::PRICE_MANAGE)) {
            $pricingAndStock->writeRegularPrice($priceableId, $data['regular_price'] ?? null);
            $pricingAndStock->writeSalePrice($priceableId, $data['sale_price'] ?? null);
        }

        if (ProductResource::staffHasPermission(Permission::COST_MANAGE)) {
            $pricingAndStock->writeCost($priceableId, $data['cost'] ?? null);
        }

        // VAL-1: through StockAdjuster, the one place a stock quantity is set; a brand-new variation has no stock to race
        if (filled($data['stock_quantity'] ?? null)) {
            app(\App\Services\StockAdjuster::class)->set($priceableId, (int) $data['stock_quantity']);
        }

        app(ActivityLogger::class)->logCreated('product', $productId);

        return ProductModel::find($productId);
    }
}
