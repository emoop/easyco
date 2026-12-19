<?php

namespace App\Filament\Resources\ProductResource\Pages;

use App\Filament\Resources\ProductResource;
use App\Media\SyncsProductPhotos;
use App\Services\ActivityLogger;
use App\Services\ProductStatusChanger;
use App\Services\ProductPricingAndStock;
use App\Services\StockAdjuster;
use App\Services\VariationWeightWriter;
use EasyCo\Catalog\Contracts\ProductCategoryRepository;
use EasyCo\Catalog\Contracts\ProductRepository;
use EasyCo\Catalog\Contracts\ProductTagRepository;
use EasyCo\Catalog\Enums\CatalogVisibility;
use EasyCo\Catalog\Enums\ProductStatus;
use EasyCo\Catalog\Persistence\Eloquent\CategoryModel;
use EasyCo\Catalog\Persistence\Eloquent\ProductModel;
use EasyCo\Catalog\Persistence\Eloquent\TagModel;
use EasyCo\Catalog\ProductCategory;
use EasyCo\Catalog\ProductTag;
use EasyCo\Extensibility\Hook;
use EasyCo\Media\Contracts\ProductMediaRepository;
use EasyCo\Media\Enums\MediaType;
use EasyCo\Media\Exceptions\MediaLimitExceededException;
use EasyCo\Media\Persistence\Eloquent\MediaAssetModel;
use EasyCo\Media\ProductMedia;
use EasyCo\Media\ProductMediaCountGuard;
use EasyCo\Media\VideoCountGuard;
use EasyCo\Staff\Enums\Permission;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use RuntimeException;

/**
 * Write-interception per admin-panel-design.md §5, same fail-loud
 * "reload the real domain object or throw" pattern every prior EditX
 * page uses. Every mutator is only called if the value actually
 * changed; categories/tags/descriptive-attributes/media all use a
 * diff-then-save()/remove() approach against the current persisted
 * state, never a blind full replace.
 *
 * WRAPPED IN ITS OWN DB::transaction() — see CreateProduct's identical
 * wrap for why: Filament's own Halt-triggered rollback is a real no-op
 * in this Panel (databaseTransactions() was never enabled), so a
 * media-limit rejection during an edit needs this class's own explicit
 * transaction to actually undo whatever was already written this
 * request, not just stop early.
 */
class EditProduct extends EditRecord
{
    use SyncsProductCollections;
    use SyncsProductPhotos;

    /** «Виж в магазина» beside the title (ML-3 §4): the saved product's storefront page in a new tab. */
    /** VAL-4a.3: a hidden product says so under the title, with its storefront link. */
    public function getSubheading(): string|\Illuminate\Contracts\Support\Htmlable|null
    {
        return ProductResource::hiddenLinkHint($this->getRecord());
    }

    protected function getHeaderActions(): array
    {
        return [ProductResource::viewInStoreAction()];
    }

    protected static string $resource = ProductResource::class;

    /**
     * VAL-1: the stock quantity this form LOADED (server-side; #[Locked], so the browser cannot rewrite it). On save an unchanged stock
     * field writes nothing, and a changed one is a compare-and-swap against THIS number (StockAdjuster::setIfUnchanged()), so a sale
     * made while the page was open is never overwritten. Moved to what was written after a save, and to the quantity found after a
     * refused one (the admin has been told it and saves again knowingly).
     */
    #[Locked]
    public ?int $loadedStockQuantity = null;

    /** The quantity a save wrote, applied to $loadedStockQuantity only once that save's transaction has committed. */
    private ?int $stockWrittenThisSave = null;

    /**
     * Seeds categories/tags/descriptive_attributes_picker/main_photo/
     * gallery_photos/video/video_autoplay with their real current state
     * — mirrors EditBrand::mutateFormDataBeforeFill()'s "FileUpload's
     * own state is always a disk path" reasoning, extended to an array
     * of paths for the gallery field. descriptive_attributes_picker's
     * own Repeater rows are built by
     * ProductResource::seedDescriptiveAttributesPickerRows() — the
     * shared read-side counterpart of syncDescriptiveAttributesFromPickerRows()
     * below.
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $productId = (string) $this->record->id;

        $data['categories'] = array_map(
            fn ($c) => (string) $c->categoryId(),
            app(ProductCategoryRepository::class)->findByProductId($productId)
        );

        // P4b: the texts of the «Информация» tab (section key => html): ONE query, and none when no section takes a product text
        $data = array_merge($data, \App\Storefront\Sections\SectionTexts::switchKeys() === [] ? ['section_texts' => [], 'section_shown' => []] : \App\Storefront\Sections\SectionTexts::forForm((int) $productId));

        $data['tags'] = array_map(
            fn ($t) => (string) $t->tagId(),
            app(ProductTagRepository::class)->findByProductId($productId)
        );

        // P6e-1: the product's collections (only while the switch is ON: no query otherwise)
        $data = $this->fillProductCollections($data, $productId);

        // findByIdWithVariations(), not findById(): universalVariation()
        // below needs the real $variations array loaded — findById()
        // alone always leaves it empty, which would make
        // universalVariation() return null unconditionally (not just
        // for a non-SIMPLE product) and crash the very seeding this
        // method exists to do.
        $product = app(ProductRepository::class)->findByIdWithVariations($productId);

        $data['descriptive_attributes_picker'] = ProductResource::seedDescriptiveAttributesPickerRows($product);

        // MEAS-4: the template and the numbers of the «Размери» tab
        $data = array_merge($data, app(\App\Filament\Resources\ProductResource\Measurements\ProductMeasurementsPanel::class)->load($this, $productId));

        // findByProductId() returns every attached pivot regardless of
        // the underlying MediaAsset's type, ordered by sort_order asc.
        // ProductMedia's own class docblock: "NO is_primary field...
        // the item at sortOrder = 0 is implicitly the primary photo" —
        // so the FIRST image pivot encountered here (the lowest
        // sort_order) is main_photo, every image pivot after it is
        // gallery_photos. Only one video pivot is ever expected (this
        // task's own single-video-per-product scope); its own
        // autoplay() is seeded alongside it.
        // ML-3: the photos are media IDS (the picker's state), see SyncsProductPhotos
        $data = $this->fillProductPhotos($productId, $data);
        // the video (media id + autoplay) is filled by fillProductPhotos() too

        // barcode/is_purchasable live on the universal Variation, not
        // ProductModel — without this, every Edit form open silently
        // fell back to the field's own ->default() regardless of the
        // real saved value (the real bug this fixes).
        $universal = $product->universalVariation();
        $data['is_purchasable'] = $universal->isPurchasable();
        $data['barcode'] = $universal->barcode();
        $data['weight_grams'] = $universal->weightGrams();

        // Phase 2 — Price + Stock: regular_price/sale_price/cost read as
        // display decimal strings (null when unset — a missing
        // PriceListItem/ProductCost is a real, legitimate "not priced
        // yet" state, not zero). stockQuantity() never returns null
        // (StockLevelRepository::findByVariationId()'s own contract).
        $pricingAndStock = app(ProductPricingAndStock::class);
        $priceableId = $universal->priceableId();
        $data['regular_price'] = $pricingAndStock->regularPriceDisplay($priceableId);
        $data['sale_price'] = $pricingAndStock->salePriceDisplay($priceableId);
        $data['cost'] = $pricingAndStock->costDisplay($priceableId);
        $data['stock_quantity'] = $this->loadedStockQuantity = $pricingAndStock->stockQuantity($priceableId);

        // The optional shipping class of the single variation, as the class id the select holds.
        $data['shipping_class'] = ProductResource::shippingClassIdForCode($universal->shippingClass());

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $storedCode = app(ProductRepository::class)->findByIdWithVariations((string) $record->id)?->universalVariation()?->shippingClass();

        $this->stockWrittenThisSave = null;

        try {
            $saved = DB::transaction(function () use ($record, $data): Model {
                $saved = $this->updateProduct($record, $data);
                // P4b: the texts of the «Информация» tab, saved with the product (the same transaction)
                \App\Storefront\Sections\SectionTexts::save((int) $record->getKey(), is_array($data['section_texts'] ?? null) ? $data['section_texts'] : [], \App\Storefront\Sections\SectionTexts::formKeys(), is_array($data['section_shown'] ?? null) ? $data['section_shown'] : [], \App\Storefront\Sections\SectionTexts::switchKeys());

                return $saved;
            });
        } catch (\EasyCo\Pricing\Exceptions\RestrictedPriceExceedsRegularException) {
            // VAL-1: the write-time guard refused a sale price not below its regular one (the form's own rules stop this first; this
            // is a submission that got past them). The transaction above has rolled back: nothing is saved.
            Notification::make()->title(__('products.price.not_saved'))->danger()->send();

            throw new Halt;
        }

        // VAL-1: committed — the stock this form now stands on is the one it wrote
        $this->stockWrittenThisSave === null || $this->loadedStockQuantity = $this->stockWrittenThisSave;

        // After the commit: ShippingClassAssigner is its own write (one audit entry, hook after commit).
        ProductResource::applyShippingClass('product', (string) $record->id, $data['shipping_class'] ?? null, $storedCode);

        // MEAS-4: after the product's own save succeeded: the template and the numbers of the «Размери» tab (a refusal is a red notice; the product stays saved)
        $state = app(\App\Filament\Resources\ProductResource\Measurements\ProductMeasurementsPanel::class)->saveFromPage($this, (string) $record->getKey(), true, $data);
        $state === null || $this->data = array_merge($this->data ?? [], $state);

        return $saved;
    }

    private function updateProduct(Model $record, array $data): Model
    {
        $product = app(ProductRepository::class)->findByIdWithVariations((string) $record->id);

        if ($product === null) {
            throw new RuntimeException("Product \"{$record->id}\" could not be reloaded from the domain layer.");
        }

        $logger = app(ActivityLogger::class);
        $statusChanger = app(ProductStatusChanger::class);

        if ($product->name() !== $data['name']) {
            $logger->logFieldChanged('product', $product->id(), 'name', $product->name(), $data['name']);
            $product->rename($data['name']);
        }

        // Blank slug/base_sku on submit triggers real auto-generation,
        // exactly like Create already does — ->required() no longer
        // blocks a blank submission here (see ProductResource::
        // generalTabComponents()'s own field definitions).
        //
        // slug's own real 'catalog.product.slug' Hook listener
        // (confirmed against its installed source,
        // CatalogSlugGeneratorServiceProvider) runs cleanup()+
        // deduplicate() even on NON-blank input — unlike base_sku's own
        // listener, which returns non-empty input completely unchanged.
        // Calling it unconditionally on every edit (matching base_sku's
        // own call shape) would be a REAL, CONFIRMED REGRESSION found
        // while testing this — verified directly via tinker before
        // writing this guard, not assumed: resubmitting an unchanged,
        // already-valid slug makes deduplicate() find THIS SAME
        // product's own existing row and silently append "-1" to it, a
        // false "collision" against itself. Only invoked when the
        // submission is genuinely blank; a non-blank submitted slug is
        // used verbatim, same as before this fix.
        $newSlug = filled($data['slug'] ?? null)
            ? $data['slug']
            : Hook::apply('catalog.product.slug', '', $data['name']);

        if ($product->slug() !== $newSlug) {
            $logger->logFieldChanged('product', $product->id(), 'slug', $product->slug(), $newSlug);
            $product->changeSlug($newSlug);
        }

        // base_sku's own real Hook listener returns non-empty input
        // completely unchanged (confirmed against its installed
        // source) — safe to call unconditionally, unlike slug's above.
        $newBaseSku = Hook::apply('catalog.product.base_sku', $data['base_sku'] ?? '');

        if ($product->baseSku() !== $newBaseSku) {
            $logger->logFieldChanged('product', $product->id(), 'base_sku', $product->baseSku(), $newBaseSku);
            $product->changeBaseSku($newBaseSku);
        }

        $newDescription = filled($data['description'] ?? null) ? $data['description'] : null;
        if ($product->description() !== $newDescription) {
            $logger->logFieldChanged('product', $product->id(), 'description', $product->description(), $newDescription);
            $product->changeDescription($newDescription);
        }

        // ONE PLACE DECIDES WHAT A STATUS CHANGE MEANS
        // (App\Services\ProductStatusChanger): this page keeps its own WRITE —
        // every field of the product is mutated here and saved ONCE, and the
        // archived-media cleanup is deliberately deferred to after syncMedia()
        // below — so it hands over only the status half: the log entry and the
        // domain's own transition. The products list's bulk archive/publish
        // actions run the very same code through that service's own
        // whole-operation entry points, so the two surfaces cannot drift.
        //
        // A submitted value outside the enum keeps this page's own long-standing
        // fallback (draft) rather than introducing a new failure mode for a
        // crafted request: the field's own options are the only values a real
        // submission can carry.
        $newStatus = ProductStatus::tryFrom((string) ($data['status'] ?? ProductStatus::DRAFT->value)) ?? ProductStatus::DRAFT;
        $oldStatus = $product->status();
        // Detected here (the two statuses genuinely differ when true; re-saving an
        // already-archived product never re-enters this block at all,
        // so this is naturally a one-time, no-op-on-repeat condition
        // without any extra guard needed) — but NOT ACTED ON until
        // after syncMedia() runs, near the end of this method. Acting
        // on it here, immediately, would be a real ordering bug: the
        // submitted $data['main_photo']/gallery_photos/video values
        // seeded by mutateFormDataBeforeFill() still reflect the OLD,
        // pre-cleanup media state (the admin didn't touch those fields
        // this request), so syncMedia() running AFTER an early cleanup
        // would see its own freshly-deleted pivots as "missing" and the
        // stale submitted paths as "new uploads" — re-creating
        // MediaAsset rows that point at files cleanup just deleted from
        // disk. See ArchiveProductMediaCleaner's own docblock for what
        // "cleanup" really does — real deletion, not detach-only,
        // confirmed by the domain owner.
        $shouldCleanArchivedMedia = $statusChanger->requiresArchivedMediaCleanup($oldStatus, $newStatus);

        $statusChanger->applyStatus($product, $newStatus);

        $newVisibility = CatalogVisibility::from($data['catalog_visibility'] ?? CatalogVisibility::HIDDEN->value);
        if ($product->catalogVisibility() !== $newVisibility) {
            $logger->logFieldChanged('product', $product->id(), 'catalog_visibility', $product->catalogVisibility()->value, $newVisibility->value);
            $product->setCatalogVisibility($newVisibility);
        }

        $newFeatured = (bool) ($data['is_featured'] ?? false);
        if ($product->isFeatured() !== $newFeatured) {
            $logger->logFieldChanged('product', $product->id(), 'is_featured', $product->isFeatured() ? '1' : '0', $newFeatured ? '1' : '0');
            $product->setFeatured($newFeatured);
        }

        $newBrandId = $data['brand_id'] ?? null;
        if ($product->brandId() !== $newBrandId) {
            $logger->logFieldChanged('product', $product->id(), 'brand_id', $product->brandId(), $newBrandId);
            $product->assignBrand($newBrandId);
        }

        $newSeasonId = $data['season_id'] ?? null;
        if ($product->seasonId() !== $newSeasonId) {
            $logger->logFieldChanged('product', $product->id(), 'season_id', $product->seasonId(), $newSeasonId);
            $product->assignSeason($newSeasonId);
        }

        $newProductGroupId = $data['product_group_id'] ?? null;
        if ($product->productGroupId() !== $newProductGroupId) {
            $logger->logFieldChanged('product', $product->id(), 'product_group_id', $product->productGroupId(), $newProductGroupId);
            $product->assignProductGroup($newProductGroupId);
        }

        $universal = $product->universalVariation();

        $newBarcode = filled($data['barcode'] ?? null) ? $data['barcode'] : null;
        if ($universal->barcode() !== $newBarcode) {
            $logger->logFieldChanged('product', $product->id(), 'barcode', $universal->barcode(), $newBarcode);
            $barcode = Hook::apply('catalog.variation.barcode', $newBarcode ?? '', $universal);
            $universal->setBarcode($barcode !== '' ? $barcode : null);
        }

        $newIsPurchasable = (bool) ($data['is_purchasable'] ?? true);
        if ($universal->isPurchasable() !== $newIsPurchasable) {
            $logger->logFieldChanged('product', $product->id(), 'is_purchasable', $universal->isPurchasable() ? '1' : '0', $newIsPurchasable ? '1' : '0');
            $universal->setPurchasable($newIsPurchasable);
        }

        // MEAS-1: the weight in whole grams (a disabled field - no PRODUCT_MANAGE - is not submitted: no key = no change)
        if (array_key_exists('weight_grams', $data)) {
            app(VariationWeightWriter::class)->apply($universal, $data['weight_grams'], $logger, $product->id(), 'weight_grams');
        }

        ProductResource::syncDescriptiveAttributesFromPickerRows($product, $data['descriptive_attributes_picker'] ?? [], $logger);

        app(ProductRepository::class)->save($product);

        $this->syncCategories($product->id(), $data['categories'] ?? []);
        $this->syncTags($product->id(), $data['tags'] ?? []);
        $this->syncProductCollections($product->id(), $data);

        // main_photo always sort_order 0, gallery_photos fill in after
        // — see mutateFormDataBeforeFill()'s own comment for why (no
        // separate "is primary" concept; these are still ONE ordered
        // MediaType::IMAGE collection underneath the two Filament
        // fields).
        $this->syncProductPhotos($product->id(), $data);

        // ONLY after the normal media sync above has already reconciled
        // the submitted (unchanged) media fields against the DB — see
        // $shouldCleanArchivedMedia's own comment for why running this
        // any earlier would be a real ordering bug.
        if ($shouldCleanArchivedMedia) {
            $statusChanger->cleanArchivedMedia((string) $product->id());
        }

        $this->updatePricingAndStock($universal->priceableId(), $data, $logger, $product->id(), (string) $universal->sku());

        return ProductModel::find($product->id());
    }

    /**
     * Diff-then-write, matching every other field in this class's own
     * established pattern — but gated FIRST by PRICE_MANAGE/COST_MANAGE,
     * independent of whatever the submitted $data actually contains: a
     * REAL, CONFIRMED GAP found while building this (see
     * ProductResource::priceStockTabComponents()'s own docblock) means a
     * merely-disabled field's value still dehydrates into $data on
     * submit — so a value present in $data from a non-PRICE_MANAGE/
     * COST_MANAGE staff member (the field was disabled, never hidden)
     * must never be trusted, let alone diffed and written. Checking the
     * permission BEFORE even reading $data['regular_price'] etc. is
     * what actually enforces this, not the diff itself.
     *
     * Stock has no dedicated inventory permission (PRODUCT_MANAGE is
     * the closest fit — see priceStockTabComponents()'s own docblock);
     * PRODUCT_MANAGE is already this whole page's base edit permission,
     * so in practice this branch is always taken whenever this method
     * runs at all — checked explicitly anyway, not assumed.
     */
    private function updatePricingAndStock(string $priceableId, array $data, ActivityLogger $logger, string $productId, string $sku): void
    {
        $pricingAndStock = app(ProductPricingAndStock::class);

        // VAL-1: the stock FIRST — a refused swap stops the whole save before anything else of the variation is written.
        if (ProductResource::staffHasPermission(Permission::PRODUCT_MANAGE) && array_key_exists('stock_quantity', $data)) {
            $this->writeStockIfUnchanged($priceableId, (int) $data['stock_quantity'], $logger, $productId, $sku);
        }

        if (ProductResource::staffHasPermission(Permission::PRICE_MANAGE)) {
            $currentRegularPrice = $pricingAndStock->regularPriceDisplay($priceableId);
            // normalizeDecimalDisplay(), not a raw (string) cast — a
            // REAL, CONFIRMED GAP found while testing: TextInput::
            // numeric() registers a NumberStateCast on the field
            // (installed v5.8.1 source), which reformats a submitted
            // "80.00" down to "80" before it ever reaches $data —
            // comparing that raw value directly against
            // regularPriceDisplay()'s own fixed "80.00" format would
            // treat an UNCHANGED price as changed. See
            // ProductPricingAndStock::normalizeDecimalDisplay()'s own
            // docblock.
            $newRegularPrice = $pricingAndStock->normalizeDecimalDisplay($data['regular_price'] ?? null);
            if ($currentRegularPrice !== $newRegularPrice) {
                $logger->logFieldChanged('product', $productId, 'regular_price', $currentRegularPrice, $newRegularPrice);
                $pricingAndStock->writeRegularPrice($priceableId, $newRegularPrice);
            }

            $currentSalePrice = $pricingAndStock->salePriceDisplay($priceableId);
            $newSalePrice = $pricingAndStock->normalizeDecimalDisplay($data['sale_price'] ?? null);
            if ($currentSalePrice !== $newSalePrice) {
                $logger->logFieldChanged('product', $productId, 'sale_price', $currentSalePrice, $newSalePrice);
                $pricingAndStock->writeSalePrice($priceableId, $newSalePrice);
            }
        }

        if (ProductResource::staffHasPermission(Permission::COST_MANAGE)) {
            $currentCost = $pricingAndStock->costDisplay($priceableId);
            $newCost = $pricingAndStock->normalizeDecimalDisplay($data['cost'] ?? null);

            // writeCost() itself is a no-op on a blank value (see
            // ProductPricingAndStock's own docblock — ProductCostRepository
            // has no removal path), so the diff-guard here only needs to
            // cover the "genuinely different, non-blank" case.
            if ($newCost !== null && $currentCost !== $newCost) {
                $logger->logFieldChanged('product', $productId, 'cost', $currentCost, $newCost);
                $pricingAndStock->writeCost($priceableId, $newCost);
            }
        }
    }

    /**
     * VAL-1 (VAL-0 #2): the field as LOADED writes nothing; a changed field is a compare-and-swap against the loaded quantity. When the
     * stock moved meanwhile (a checkout, the API, another admin), NOTHING of this save is kept: the transaction is rolled back (Halt),
     * the admin is told the quantity it is now, and the form keeps everything that was typed — a second save is a swap against that
     * quantity. (The required rule makes a blank field a form error before this runs; ProductResource::priceStockTabComponents().)
     */
    private function writeStockIfUnchanged(string $priceableId, int $newStock, ActivityLogger $logger, string $productId, string $sku): void
    {
        $loaded = $this->loadedStockQuantity ?? app(ProductPricingAndStock::class)->stockQuantity($priceableId);

        if ($newStock === $loaded) {
            return;
        }

        $swap = app(StockAdjuster::class)->setIfUnchanged($priceableId, $loaded, $newStock);

        if (! $swap->swapped) {
            $this->loadedStockQuantity = $swap->current;

            Notification::make()
                ->title(__('products.stock.changed', ['variation' => $sku, 'current' => $swap->current]))
                ->warning()
                ->persistent()
                ->send();

            throw (new Halt)->rollBackDatabaseTransaction();
        }

        $logger->logFieldChanged('product', $productId, 'stock_quantity', (string) $loaded, (string) $newStock);
        $this->stockWrittenThisSave = $newStock;
    }

    protected function syncCategories(string $productId, array $submittedCategoryIds): void
    {
        $repository = app(ProductCategoryRepository::class);
        $current = $repository->findByProductId($productId);

        $submitted = array_map('strval', $submittedCategoryIds);
        $currentByCategoryId = [];
        foreach ($current as $pivot) {
            $currentByCategoryId[$pivot->categoryId()] = $pivot;
        }

        foreach ($submitted as $categoryId) {
            if (! isset($currentByCategoryId[$categoryId])) {
                $repository->save(new ProductCategory(id: null, productId: $productId, categoryId: $categoryId));

                $categoryName = CategoryModel::find($categoryId)?->name;
                app(ActivityLogger::class)->logFieldChanged('product', $productId, 'categories', null, $categoryName);
            }
        }

        foreach ($currentByCategoryId as $categoryId => $pivot) {
            // A REAL, PRE-EXISTING BUG FOUND WHILE ADDING THIS TASK'S OWN
            // LOGGING (not introduced by it — this diffing logic itself
            // is otherwise unchanged): PHP always silently casts a
            // numeric-string array key (categoryId() returns e.g. '1')
            // to an int — this happens at the array itself, so casting
            // the value BEFORE using it as a key (further up) cannot
            // prevent it. $categoryId here therefore comes back as an
            // INT, and the strict in_array($categoryId, $submitted, true)
            // below — $submitted is always strings, via
            // array_map('strval', ...) above — never matched, so an
            // already-attached category was silently detached on every
            // edit that also added a DIFFERENT one. Casting back to
            // string HERE, on read, is the actual fix.
            $categoryId = (string) $categoryId;

            if (! in_array($categoryId, $submitted, true)) {
                $repository->remove($pivot->id());

                $categoryName = CategoryModel::find($categoryId)?->name;
                app(ActivityLogger::class)->logFieldChanged('product', $productId, 'categories', $categoryName, null);
            }
        }
    }

    protected function syncTags(string $productId, array $submittedTagIds): void
    {
        $repository = app(ProductTagRepository::class);
        $current = $repository->findByProductId($productId);

        $submitted = array_map('strval', $submittedTagIds);
        $currentByTagId = [];
        foreach ($current as $pivot) {
            $currentByTagId[$pivot->tagId()] = $pivot;
        }

        foreach ($submitted as $tagId) {
            if (! isset($currentByTagId[$tagId])) {
                $repository->save(new ProductTag(id: null, productId: $productId, tagId: $tagId));

                $tagName = TagModel::find($tagId)?->name;
                app(ActivityLogger::class)->logFieldChanged('product', $productId, 'tags', null, $tagName);
            }
        }

        foreach ($currentByTagId as $tagId => $pivot) {
            // Same real, pre-existing bug as syncCategories() above, same
            // fix — see that method's own inline note for the full
            // explanation.
            $tagId = (string) $tagId;

            if (! in_array($tagId, $submitted, true)) {
                $repository->remove($pivot->id());

                $tagName = TagModel::find($tagId)?->name;
                app(ActivityLogger::class)->logFieldChanged('product', $productId, 'tags', $tagName, null);
            }
        }
    }
}
