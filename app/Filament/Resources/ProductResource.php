<?php

namespace App\Filament\Resources;

use App\Filament\Concerns\AuthorizesViaStaffPermission;
use App\Filament\Forms\Components\MediaPicker;
use App\Filament\NavigationGroup;
use App\Filament\Resources\ProductResource\Pages\CreateProduct;
use App\Filament\Resources\ProductResource\Pages\CreateVariableProduct;
use App\Filament\Resources\ProductResource\Pages\EditProduct;
use App\Filament\Resources\ProductResource\Pages\EditVariableProduct;
use App\Filament\Resources\ProductResource\Pages\ListProducts;
use App\Filament\Resources\ProductResource\Pages\ProductActivityLog;
use App\Filament\Resources\ProductResource\Pages\ViewProduct;
use App\Services\ActivityLogger;
use App\Services\CatalogDeletion;
use App\Services\DuplicateProduct;
use App\Services\PriceDisplayFormatter;
use App\Services\ProductDeletionImpact;
use App\Services\ProductDeletionRefusalMessage;
use App\Services\ProductPriceDisplay;
use App\Services\ProductPricingAndStock;
use App\Services\ProductPriceRangeProvider;
use App\Services\ProductStatusChanger;
use App\Services\ProductTimelinePromoter;
use DateTimeImmutable;
use App\Settings\Contracts\SiteSettingsRepository;
use BackedEnum;
use EasyCo\Catalog\AttributeDefinition;
use EasyCo\Catalog\AttributeValue;
use EasyCo\Catalog\Contracts\AttributeDefinitionRepository;
use EasyCo\Catalog\Contracts\AttributeValueRepository;
use EasyCo\Catalog\Enums\AttributeType;
use EasyCo\Catalog\Enums\CatalogVisibility;
use EasyCo\Catalog\Enums\ProductStatus;
use EasyCo\Catalog\Enums\ProductType;
use EasyCo\Catalog\Persistence\Eloquent\AttributeDefinitionModel;
use EasyCo\Catalog\Persistence\Eloquent\AttributeValueModel;
use EasyCo\Catalog\Persistence\Eloquent\BrandModel;
use EasyCo\Catalog\Persistence\Eloquent\CollectionModel;
use EasyCo\Catalog\Persistence\Eloquent\ProductGroupModel;
use EasyCo\Catalog\Persistence\Eloquent\ProductModel;
use EasyCo\Catalog\Persistence\Eloquent\SeasonModel;
use EasyCo\Catalog\Persistence\Eloquent\TagModel;
use EasyCo\Catalog\Exceptions\CannotPublishEmptyVariableProductException;
use EasyCo\Catalog\Exceptions\ProductNotDeletableException;
use EasyCo\Catalog\Product;
use EasyCo\Catalog\Variation;
use EasyCo\Catalog\VariationAxis;
use EasyCo\Extensibility\Hook;
use EasyCo\Media\Contracts\MediaAssetRepository;
use EasyCo\Media\Contracts\MediaStorageAdapter;
use EasyCo\Media\Storage\MediaUpload;
use EasyCo\Media\Enums\MediaType;
use EasyCo\Media\Jobs\ProcessMediaAssetJob;
use EasyCo\Media\MediaAsset;
use EasyCo\Media\Persistence\Eloquent\ProductMediaModel;
use EasyCo\Pricing\PriceRange;
use EasyCo\Staff\Enums\Permission;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use App\Filament\Design\InfoHint;
use App\Services\VariationWeightWriter;
use App\Services\MassEdit\MassEditRefused;
use App\Services\MassEdit\MassEditResult;
use App\Services\MassEdit\MassEditSelection;
use App\Services\MassEdit\ProductMassEditor;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\BaseFileUpload;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use App\Filament\Support\HelpLink;
use App\Services\Exceptions\ShippingClassInvalidException;
use App\Services\Exceptions\ShippingClassNotFoundException;
use App\Services\ShippingClassAssigner;
use EasyCo\Shipping\Contracts\ShippingClassRepository;
use Illuminate\Support\HtmlString;
use WeakMap;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Closure;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\IconPosition;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * SIMPLE-product management — admin-panel-design.md §10 Part 5. VARIABLE
 * product creation (the multi-step axis/combination wizard) and
 * pricing/stock are explicitly separate, later phases — not built here.
 *
 * Gated by PRODUCT_VIEW/PRODUCT_MANAGE (routes/api.php's own existing
 * decision, reused here, NOT TAXONOMY_MANAGE) — this is the entire
 * reason Permission::PRODUCT_MANAGE and the Product Entry role exist
 * (§4.1).
 *
 * THE ONE DESTRUCTIVE ACTION HERE IS DELETION, AND IT IS A NARROW ONE:
 * `deleteProductAction()` (catalog-domain-design.md §3.19.8 B) destroys an
 * ARCHIVED product, gated by its own dedicated `PRODUCT_DELETE` permission
 * (§3.19.9) and never by PRODUCT_MANAGE — the two differ in kind, not in
 * degree, because a hard delete frees a base SKU and slug that may already be
 * printed on a physical label and cannot be undone. Everything else on this
 * Resource remains reversible: `archive()` is the real "remove from active
 * use" operation, mirroring Staff::deactivate() rather than deletion.
 */
class ProductResource extends Resource
{
    use AuthorizesViaStaffPermission;

    /**
     * The Variations tab's stable id on EditVariableProduct — the one
     * place this string is written, because TWO different classes depend
     * on them agreeing: EditVariableProduct's own Tab::make(...)->id()
     * (what Tabs::getActiveTab() matches the query string against) and
     * CreateVariableProduct::getRedirectUrl() (which lands the merchant
     * there straight after creation). A typo or a rename in only one of
     * them would silently open the wrong tab, so neither re-writes it.
     */
    public const VARIATIONS_TAB_ID = 'variations';

    /**
     * The products list's own thumbnail height — 36px, and HEIGHT ONLY:
     * no width is ever written (see the column's own note in table()).
     *
     * WHY NOT A SQUARE: Filament's ImageColumn writes BOTH dimensions into
     * the <img>'s inline style the moment it is ->square() — and a fixed
     * height/width pair crops a photo that is not square into its square
     * box (the theme's own `object-cover`), instead of letting it keep its
     * real shape. ->imageHeight() ALONE renders `style="height: 36px;"`
     * with no width, so every row's photo is the same 36px tall whatever
     * its aspect ratio.
     *
     * Named here rather than repeated as a bare 36 in table(), the same
     * way OrderResource names its own LINE_THUMBNAIL_HEIGHT_PX.
     */
    private const THUMBNAIL_HEIGHT_PX = 36;

    protected static ?string $model = ProductModel::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-cube';

    public static function getModelLabel(): string
    {
        return __('products.label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('products.plural_label');
    }

    public static function getNavigationGroup(): NavigationGroup
    {
        return NavigationGroup::CATALOG;
    }

    public static function getNavigationSort(): ?int
    {
        return 10;
    }

    protected static function viewAnyPermission(): ?Permission
    {
        return Permission::PRODUCT_VIEW;
    }

    protected static function viewPermission(): ?Permission
    {
        return static::viewAnyPermission();
    }

    protected static function createPermission(): ?Permission
    {
        return Permission::PRODUCT_MANAGE;
    }

    protected static function editPermission(): ?Permission
    {
        return Permission::PRODUCT_MANAGE;
    }

    /**
     * A real, public wrapper around AuthorizesViaStaffPermission's own
     * private staffCanForAction() — needed because Create/EditProduct
     * (separate classes, neither `use`s that trait itself) must
     * server-side-recheck PRICE_MANAGE/COST_MANAGE before writing
     * price/cost, independent of the form's own ->disabled() state —
     * see priceStockTabComponents()'s own docblock for why ->disabled()
     * alone is not the real enforcement. staffCanForAction() itself
     * stays private on the trait (unrelated call sites should keep
     * using the five named canX() methods); this is the one, deliberate,
     * arbitrary-permission escape hatch for this Resource's own writer
     * pages.
     */
    public static function staffHasPermission(Permission $permission): bool
    {
        return static::staffCanForAction($permission);
    }

    /** The rich-text editor's toolbar of a product description, shared by every product text (P4b: the section texts use the SAME editor). */
    public const RICH_TEXT_TOOLBAR = [
        ['bold', 'italic', 'underline', 'strike', 'link'],
        ['h2', 'h3'],
        ['bulletList', 'orderedList'],
        ['textColor'],
        ['undo', 'redo'],
    ];

    /**
     * P4b: the «Информация» tab: one rich-text field per section of the PUBLISHED «Секции на продукта» whose source takes a product text (`product` | `product_or_global`), in the sections' order, labelled with the
     * section's title. Hidden when no section needs one. The values are the form's `section_texts` (section key => html); the pages load them (SectionTexts::forProduct) and save them from the product's own save.
     */
    public static function sectionTextsTab(): Tab
    {
        // P4c: EVERY published section is here: its switch «Показвай на този продукт» (ON by default) and, for a source that takes a product text, the rich-text field below it
        $sections = \App\Storefront\Sections\SectionStore::values()['sections'];

        return Tab::make(__('products.tabs.information'))
            ->visible($sections !== [])
            ->schema(array_map(static function (array $section): Fieldset {
                $fields = [
                    Toggle::make('section_shown.'.$section['key'])
                        ->label(__('products.sections.shown'))
                        ->hintIcon('heroicon-m-information-circle', tooltip: __('products.sections.shown_hint'))
                        ->default(true),
                ];

                \App\Storefront\Sections\SectionSet::usesProductText($section['source']) && $fields[] = RichEditor::make('section_texts.'.$section['key'])
                    ->label(__('products.sections.text'))
                    ->toolbarButtons(static::RICH_TEXT_TOOLBAR);

                return Fieldset::make($section['title'])->columns(1)->schema($fields);
            }, $sections));
    }

    /**
     * Two columns, per admin-panel-design.md's own "the user scrolls a
     * lot" complaint about the old single-column, three-tab layout:
     * Media/Categories/Tags/Season sat in an otherwise-empty Media tab
     * or buried at the bottom of General, both well below the fold.
     * Main column (2/3): the same Tabs as before, minus the Media tab
     * (General/Attributes only — General itself also lost
     * categories/tags/season_id, now in the sidebar). Sidebar (1/3):
     * Media/Categories/Tags/Season as their own Sections, always
     * visible without a tab click or a scroll — the real fix for the
     * "empty space, lots of scrolling" complaint.
     *
     * ->columns(1) ON THE ROOT $schema ITSELF — real, confirmed cause of
     * a second bug found while checking this in a real browser: Filament
     * EditRecord/CreateRecord's own EditRecord::defaultForm() calls
     * $schema->columns(2) automatically whenever hasCustomColumns() is
     * still false (vendor/filament/filament/src/Resources/Pages/
     * EditRecord.php), i.e. whenever nothing has called ->columns() on
     * the ROOT schema. That silently wrapped this whole Grid(3) —
     * despite Grid(3) itself being correct — inside ONE half of an
     * outer, framework-imposed 2-column grid, leaving the other half
     * empty (confirmed in real rendered HTML: an extra "fi-grid
     * lg:fi-grid-cols" ancestor with --cols-lg: repeat(2, minmax(0,
     * 1fr)) sitting above Grid(3)'s own). Declaring ->columns(1) here
     * makes hasCustomColumns() true and suppresses that default, so
     * Grid(3) is the outermost column split and gets the full page
     * width.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Grid::make(3)
                ->schema([
                    Group::make()
                        ->columnSpan(2)
                        ->schema([
                            Tabs::make('Product')
                                ->tabs([
                                    Tab::make(__('products.tabs.general'))
                                        ->schema(static::generalTabComponents()),
                                    Tab::make(__('products.tabs.attributes'))
                                        ->schema(static::attributesTabComponents()),
                                    Tab::make(__('products.tabs.price_stock'))
                                        ->schema(static::priceStockTabComponents()),
                                    // P4b: the texts of the product for the sections of «Дизайн» → «Секции на продукта» (hidden when no section takes a product text)
                                    static::sectionTextsTab(),
                                    // MEAS-4: «Размери» (edit page only; a simple product is offered the «Общи размери» templates)
                                    \App\Filament\Resources\ProductResource\Measurements\MeasurementsTab::make(true),
                                ]),
                        ]),
                    Group::make()
                        ->columnSpan(1)
                        ->schema(static::sidebarComponents()),
                ]),
        ]);
    }

    /**
     * Catalog settings' four field-visibility toggles (admin-panel-design.md
     * §13.4's own follow-up) — whether Season/Brand/Tags/Product group are
     * offered at all when creating/editing a product, independent of
     * product_group_id's existing catalog.product_group_required
     * (still "shown, but is it mandatory" — this new set is "shown at
     * all"). Read fresh on each render, same reasoning as
     * product_group_id's own ->required() closure just below — never
     * cached at class-load time.
     *
     * PUBLIC (not protected): CreateVariableProduct/EditVariableProduct
     * both author their own brand_id/product_group_id fields fresh
     * (documented precedent — see EditVariableProduct::generalTabComponents()'s
     * own docblock for why they don't call ProductResource's methods
     * directly), so those two classes call these four helpers directly
     * to stay in sync with SIMPLE's own gating, exactly like
     * staffHasPermission() is already reused the same way.
     *
     * Default TRUE (missing key, or any value other than the literal
     * '0', counts as enabled) — an upgraded installation that never
     * visited CatalogSettings keeps today's exact behavior (every field
     * shown) rather than silently hiding anything.
     */
    /**
     * P6e-1: the Catalog switches of this screen are read together, with ONE `getMany` (the settings repository memoises every key it fetched): whichever helper is asked first pays the one query, the others
     * none — adding the collections key to the four that were read one by one costs the products list nothing (it saves three queries).
     *
     * @return array<string, ?string>
     */
    private static function catalogSwitches(): array
    {
        return app(SiteSettingsRepository::class)->getMany([
            'catalog.brand_field_enabled', 'catalog.season_field_enabled', 'catalog.tags_field_enabled', 'catalog.product_group_field_enabled', 'catalog.collections_enabled',
        ]);
    }

    public static function seasonFieldEnabled(): bool
    {
        return static::catalogSwitches()['catalog.season_field_enabled'] !== '0';
    }

    public static function brandFieldEnabled(): bool
    {
        return static::catalogSwitches()['catalog.brand_field_enabled'] !== '0';
    }

    public static function tagsFieldEnabled(): bool
    {
        return static::catalogSwitches()['catalog.tags_field_enabled'] !== '0';
    }

    public static function productGroupFieldEnabled(): bool
    {
        return static::catalogSwitches()['catalog.product_group_field_enabled'] !== '0';
    }

    /**
     * P6e-1: «Колекции» are ON only when the key is the literal '1' — the OPPOSITE default of the season / tags switches (a missing key = OFF: a shop that never visited «Каталог» sees no collection anywhere).
     * OFF hides the navigation item, the product field, the view entry, the list filter and the mass actions; the stored data stays.
     */
    public static function collectionsEnabled(): bool
    {
        return static::catalogSwitches()['catalog.collections_enabled'] === '1';
    }

    /**
     * «Препоръчан» — ONE definition for the three product forms (SIMPLE
     * create/edit here, the variable wizard in CreateVariableProduct, the
     * variable edit in EditVariableProduct). PRODUCT level only: it is a
     * flag of the parent product and is never offered on a variation
     * (no variation repeater, row or table has this field). The name
     * `is_featured` and the save path (the Create and Edit pages call
     * setFeatured()) are the same in all three forms.
     */
    public static function featuredToggle(): Toggle
    {
        return Toggle::make('is_featured')
            ->label(__('products.fields.is_featured'))
            ->afterLabel(\App\Filament\Design\InfoHint::make((string) __('products.fields.is_featured_help'), 'is_featured'))
            ->default(false)
            // Not growable: inside the top row a switch takes its own width,
            // so the row's switches end at the right edge instead of each
            // stretching to half of it (Flex grows its children by default).
            ->grow(false);
    }

    /**
     * Laid out in PAIRS rather than one full-width field per row — the
     * same compaction EditVariableProduct::generalTabComponents() already
     * applies to this same set (the "empty space, lots of scrolling"
     * review, whose form() docblock above records the root-schema
     * ->columns(1) half of it): ten stacked rows became six, with no
     * field removed and no field's own label/visibility/required
     * behaviour changed. Only WHERE each field renders moved, plus two
     * fields' own helper TEXT, which moved from a helperText line to the
     * always-present hint icon + tooltip that costs a paired row no
     * vertical space at all: status's archive warning (the same treatment
     * EditVariableProduct already renders for it) and base_sku's own
     * help/change warning. No text was added or removed — both strings
     * still reach the page, which is why the test guarding status's,
     * ProductResourceTest::test_the_status_fields_help_text_
     * mentions_the_real_archive_consequence(), passes unchanged. Every
     * field's own name, validation and write path
     * (CreateProduct/EditProduct's own mutateFormDataBeforeCreate()/
     * mutateFormDataBeforeFill()+updateProduct()) are untouched.
     *
     * @return array<int, Component>
     */
    protected static function generalTabComponents(): array
    {
        return [
            // The two switches sit in their OWN row ABOVE the name, aligned
            // to the right: «Препоръчан» (product-level only, see
            // featuredToggle()) then the purchasable switch. From the md
            // breakpoint (768px) they share one row; below it Flex stacks
            // them one above the other. The name stays full width below.
            Flex::make([
                static::featuredToggle(),
                Toggle::make('is_purchasable')
                    ->label(__('products.fields.is_purchasable'))
                    ->default(true)
                    ->grow(false),
            ])
                ->alignment('end')
                ->from('md'),
            TextInput::make('name')
                ->label(__('products.fields.name'))
                ->required(),
            TextInput::make('slug')
                ->label(__('products.fields.slug'))
                ->helperText(__('products.fields.slug_help')),
            // The two identifiers, read together off the same physical
            // label — a merchant holding one and needing the other.
            Grid::make(2)
                ->schema([
                    TextInput::make('base_sku')
                        ->label(__('products.fields.base_sku'))
                        // Hint icon + tooltip rather than a helperText line:
                        // the text is IDENTICAL (the same operation-aware
                        // closure, moved from ->helperText() to hintIcon()'s
                        // tooltip argument), but a helper-text line under one
                        // of these two paired fields is exactly the vertical
                        // space this Grid::make(2) exists to reclaim.
                        ->hintIcon('heroicon-o-information-circle', tooltip: fn (string $operation): string => $operation === 'edit'
                            ? __('products.base_sku_change_warning')
                            : __('products.fields.base_sku_help')),
                    TextInput::make('barcode')
                        ->label(__('products.fields.barcode')),
                ]),
            // Native RichEditor (Filament v5.8.1), no third-party
            // package — confirmed sufficient by the domain owner over
            // a plain Textarea (headings for size, bold, no px-level
            // font-size control needed). h1 deliberately excluded: a
            // product description shouldn't contain a page-level
            // heading; h2/h3 already give real size differentiation.
            // Output is a plain HTML string, not JSON — confirmed
            // against RichEditorStateCast::get(): it returns
            // getHtml() unless ->json() is called or the field is
            // bound to a Model implementing HasRichContent (neither
            // applies here), and description is already a nullable
            // TEXT column (catalog-domain-design.md §3.14), wide
            // enough for real HTML content.
            RichEditor::make('description')
                ->label(__('products.fields.description'))
                ->toolbarButtons(static::RICH_TEXT_TOOLBAR),
            // Status/visibility/brand/group as one 2x2 block — exactly the
            // shape EditVariableProduct::generalTabComponents() already
            // gives these same four fields, so a SIMPLE and a VARIABLE
            // product read identically on their General tab. A hidden
            // field (brand_id/product_group_id, when Catalog settings
            // turns it off) keeps its own fi-hidden wrapper and consumes
            // no grid cell, so a disabled field leaves no empty half-row.
            Grid::make(2)
                ->schema([
                    Select::make('status')
                        ->label(__('products.fields.status'))
                        ->options([
                            ProductStatus::DRAFT->value => __('products.status_options.draft'),
                            ProductStatus::ACTIVE->value => __('products.status_options.active'),
                            ProductStatus::ARCHIVED->value => __('products.status_options.archived'),
                        ])
                        ->default(ProductStatus::DRAFT->value)
                        // An amber hint ICON + tooltip, never a plain helperText
                        // line under the select — exactly what
                        // EditVariableProduct's own status field renders, so a
                        // SIMPLE and a VARIABLE product read identically. The
                        // warning itself is real and permanent
                        // (App\Services\ArchiveProductMediaCleaner, wired into
                        // EditProduct's own status-change block), so it stays
                        // ALWAYS visible beside the label rather than becoming a
                        // reactive/conditional hint gated behind ->live(): the
                        // domain owner's requirement is that the merchant SEES
                        // it before deciding, and three helper-text lines under
                        // a field that now shares its half-row with
                        // catalog_visibility would undo the 2x2 block this
                        // grouping exists for.
                        ->hintIcon('heroicon-o-exclamation-triangle', tooltip: __('products.fields.status_archive_warning'))
                        ->hintColor('warning')
                        ->required(),
                    Select::make('catalog_visibility')
                        ->label(__('products.fields.catalog_visibility'))
                        ->options([
                            CatalogVisibility::VISIBLE->value => __('products.visibility_options.visible'),
                            CatalogVisibility::HIDDEN->value => __('products.visibility_options.hidden'),
                        ])
                        ->default(CatalogVisibility::HIDDEN->value)
                        ->required(),
                    Select::make('brand_id')
                        ->label(__('products.fields.brand_id'))
                        ->options(fn (): array => BrandModel::pluck('name', 'id')->all())
                        ->searchable()
                        ->visible(fn (): bool => static::brandFieldEnabled()),
                    Select::make('product_group_id')
                        ->label(__('products.fields.product_group_id'))
                        ->options(fn (): array => ProductGroupModel::pluck('name', 'id')->all())
                        ->searchable()
                        ->visible(fn (): bool => static::productGroupFieldEnabled())
                        // Read fresh on each render, not cached at class-load
                        // time — mirrors why getModelLabel() etc. are methods,
                        // not static properties (admin-panel-design.md §13.4).
                        ->required(fn (): bool => (bool) (app(SiteSettingsRepository::class)->get('catalog.product_group_required') ?? false)),
                ]),
        ];
    }

    /**
     * The sidebar column — see form()'s own docblock. Order (Categories,
     * Tags, Season, Main Photo, Gallery Photos, Video) is this task's
     * own explicit requirement. Each taxonomy field keeps its own real
     * name (categories/tags/season_id) exactly as before; only where it
     * renders moved, not the underlying form data shape
     * CreateProduct/EditProduct already read.
     *
     * PUBLIC (not protected): widened for EditVariableProduct, which
     * reuses this exact PRODUCT-level media/taxonomy section as-is (no
     * VARIABLE-specific branching needed here) — a pure visibility
     * change, same body, zero behavior change for the existing SIMPLE
     * flow. Duplicating ~150 lines of already-tested FileUpload/guard
     * logic across two classes was judged the worse tradeoff.
     *
     * @return array<int, Component>
     */
    public static function sidebarComponents(): array
    {
        return [
            Section::make(__('products.fields.categories'))
                ->schema([
                    Select::make('categories')
                        ->hiddenLabel()
                        ->multiple()
                        // Tree order/indentation, not a flat pluck() —
                        // reuses CategoryResource's own
                        // hierarchicalOptions() rather than duplicating
                        // the tree walk here.
                        ->options(fn (): array => CategoryResource::hierarchicalOptions())
                        ->searchable(),
                ]),
            Section::make(__('products.fields.tags'))
                ->visible(fn (): bool => static::tagsFieldEnabled())
                ->schema([
                    Select::make('tags')
                        ->hiddenLabel()
                        ->multiple()
                        ->options(fn (): array => TagModel::pluck('name', 'id')->all())
                        ->searchable(),
                ]),
            Section::make(__('products.fields.collections'))
                ->visible(fn (): bool => static::collectionsEnabled())
                ->schema([
                    Select::make('collections')
                        ->hiddenLabel()
                        ->multiple()
                        ->options(fn (): array => CollectionModel::pluck('name', 'id')->all())
                        ->searchable(),
                ]),
            Section::make(__('products.fields.season_id'))
                ->visible(fn (): bool => static::seasonFieldEnabled())
                ->schema([
                    Select::make('season_id')
                        ->hiddenLabel()
                        ->options(fn (): array => SeasonModel::pluck('name', 'id')->all())
                        ->searchable(),
                ]),
            Section::make(__('products.fields.main_photo'))
                ->schema(static::mainPhotoComponents()),
            Section::make(__('products.fields.gallery_photos'))
                ->schema(static::galleryPhotoComponents()),
            Section::make(__('products.fields.video'))
                ->schema(static::videoComponents()),
        ];
    }

    /**
     * The dynamic descriptive-attributes form (admin-panel-design.md
     * §7) — a Repeater-based picker: the merchant chooses WHICH
     * AttributeDefinitions apply to this product, one Select+value pair
     * per row, mirroring CreateVariableProduct's own Axes step
     * Select→dependent-value pattern exactly (attribute_definition_id
     * ->live()->afterStateUpdated() clearing all three stale value
     * fields, a value field's own ->visible()/->options() scoped via
     * Get() to the picked definition — same proven mechanism, not a new
     * one). Delegates to descriptiveAttributesPickerComponents() below,
     * with no exclusions — SIMPLE and a brand-new Create never have
     * declared variation axes to guard against (only a VARIABLE
     * product, mid-edit, can have any).
     *
     * PUBLIC (not protected): kept public — EditVariableProduct does
     * NOT call this method (it needs its own axis exclusions, which
     * this method's own empty-exclusions call can never provide; see
     * that page's own attributesTabComponents() instead), but
     * CreateProduct/EditProduct still reach the picker only through
     * this SIMPLE-appropriate entry point, and nothing prevents calling
     * it directly if ever needed elsewhere.
     *
     * @return array<int, Component>
     */
    public static function attributesTabComponents(): array
    {
        return static::descriptiveAttributesPickerComponents();
    }

    /**
     * The real, shared picker schema — one Repeater, 'descriptive_
     * attributes_picker'. $excludedDefinitionIds is how EditVariableProduct
     * keeps this product's own declared variation axis definitions out
     * of the pickable options: Product::setDescriptiveAttribute() throws
     * InvalidArgumentException if $definition is currently one of this
     * Product's declared axes (§4.3's own "descriptive OR axis, never
     * both" schema comment) — offering an axis definition as a pickable
     * descriptive-attribute option would make that real, live exception
     * newly reachable from this form.
     *
     * The type filter is inlined directly (type != MULTISELECT) rather
     * than querying descriptiveAttributeDefinitions() a second time and
     * pluck()ing its ids for a whereIn() — simpler, one query, and does
     * not depend on Eloquent's Arrayable-coercion behavior for
     * whereIn() against a Collection (confirmed that DOES work against
     * the installed Laravel version's real Builder::whereIn() source,
     * but there was no reason to rely on it when a single inline
     * condition does the same job more plainly).
     *
     * Cross-row "exclude an attribute already picked in another row"
     * is DELIBERATELY NOT implemented — same discretionary call the
     * Axes step already made for its own attribute_definition_id
     * options (CreateVariableProduct's own docblock explains why: no
     * confirmed, tested-in-this-codebase Get() syntax for reaching a
     * SIBLING repeater item's own state, only a sibling field within
     * the SAME item). The real backend backstop here is even stronger
     * than the Axes step's: catalog_product_attributes has a genuine
     * UNIQUE(product_id, attribute_definition_id) database constraint
     * (catalog-domain-design.md §7), so a merchant who does pick the
     * same definition twice hits a real, if unfriendly, DB error on
     * save — not a silently-accepted duplicate.
     *
     * @return array<int, Component>
     */
    public static function descriptiveAttributesPickerComponents(array $excludedDefinitionIds = []): array
    {
        return [
            Repeater::make('descriptive_attributes_picker')
                ->hiddenLabel()
                // Filament's own Repeater::setUp() defaults to
                // ->defaultItems(1) — a real, three-times-now-confirmed
                // regression in this codebase (CreateVariableProduct's
                // own Axes and Variations Repeaters hit the identical
                // bug): a phantom, empty row appears on every fresh
                // mount, tripping this row's own attribute_definition_id
                // ->required() on submit even when the merchant never
                // touched this Repeater at all. Confirmed here again by
                // running the full pre-existing suite against this
                // change — every SIMPLE-flow Create/Edit test failed on
                // exactly this until ->defaultItems(0) was added.
                ->defaultItems(0)
                ->addActionLabel(__('products.attributes_picker.add_attribute'))
                ->schema([
                    Select::make('attribute_definition_id')
                        ->label(__('products.attributes_picker.attribute_label'))
                        ->options(fn (): array => AttributeDefinitionModel::where('type', '!=', AttributeType::MULTISELECT->value)
                            ->whereNotIn('id', $excludedDefinitionIds)
                            ->pluck('name', 'id')
                            ->all())
                        ->searchable()
                        ->required()
                        ->live()
                        // Same "stale value from the previous definition"
                        // correctness requirement CreateVariableProduct's
                        // own Axes step already established for its
                        // value_ids field — all three value fields
                        // cleared, not just whichever one happened to be
                        // visible before the switch.
                        ->afterStateUpdated(function (Set $set): void {
                            $set('text_value', null);
                            $set('boolean_value', false);
                            $set('select_value', null);
                        }),
                    TextInput::make('text_value')
                        ->label(__('products.attributes_picker.value_label'))
                        ->visible(fn (Get $get): bool => static::descriptiveAttributeValueFieldType($get('attribute_definition_id')) === 'text'),
                    Toggle::make('boolean_value')
                        ->label(__('products.attributes_picker.value_label'))
                        ->visible(fn (Get $get): bool => static::descriptiveAttributeValueFieldType($get('attribute_definition_id')) === 'boolean'),
                    Select::make('select_value')
                        ->label(__('products.attributes_picker.value_label'))
                        ->searchable()
                        ->options(fn (Get $get): array => AttributeValueModel::where('attribute_definition_id', $get('attribute_definition_id'))
                            ->pluck('value', 'id')
                            ->all())
                        ->visible(fn (Get $get): bool => static::descriptiveAttributeValueFieldType($get('attribute_definition_id')) === 'select'),
                ]),
        ];
    }

    /**
     * Shared by the three value fields above — avoids repeating the
     * AttributeDefinitionModel::find() lookup four times. Returns null
     * for "no definition picked yet" (a brand-new, still-empty row) —
     * every visible() closure above then correctly hides all three
     * value fields until a definition is actually chosen.
     */
    private static function descriptiveAttributeValueFieldType(mixed $definitionId): ?string
    {
        if (blank($definitionId)) {
            return null;
        }

        $definitionModel = AttributeDefinitionModel::find($definitionId);

        if ($definitionModel === null) {
            return null;
        }

        return match (AttributeType::from($definitionModel->type)) {
            AttributeType::TEXT, AttributeType::NUMBER => 'text',
            AttributeType::BOOLEAN => 'boolean',
            AttributeType::SELECT => 'select',
            AttributeType::MULTISELECT => null,
        };
    }

    /**
     * Builds 'descriptive_attributes_picker' Repeater rows from a real
     * Product's current descriptiveAttributes() — the read-side
     * counterpart of syncDescriptiveAttributesFromPickerRows() below,
     * shared by EditProduct/EditVariableProduct's own
     * mutateFormDataBeforeFill() (CreateProduct has no read side at
     * all — a brand-new product starts with zero descriptive
     * attributes, so an empty Repeater is already correct with no
     * seeding call needed).
     *
     * A definitionId with no matching AttributeDefinitionModel any more
     * is skipped silently, not thrown — a genuinely stale, defensive
     * case (the definition was deleted after this value was set), not
     * expected in normal use; surfacing a real Filament error over a
     * data-integrity edge case this far removed from the merchant's own
     * action would be worse than simply omitting that one row.
     *
     * @return array<int, array{attribute_definition_id: string, text_value: ?string, boolean_value: bool, select_value: ?string}>
     */
    public static function seedDescriptiveAttributesPickerRows(Product $product): array
    {
        $rows = [];

        foreach ($product->descriptiveAttributes() as $definitionId => $value) {
            $definitionModel = AttributeDefinitionModel::find($definitionId);

            if ($definitionModel === null) {
                continue;
            }

            $type = AttributeType::from($definitionModel->type);

            $textValue = null;
            $booleanValue = false;
            $selectValue = null;

            if ($type === AttributeType::TEXT || $type === AttributeType::NUMBER) {
                $textValue = (string) $value;
            } elseif ($type === AttributeType::BOOLEAN) {
                $booleanValue = $value === '1';
            } elseif ($type === AttributeType::SELECT && $value instanceof AttributeValue) {
                $selectValue = (string) $value->id();
            }

            $rows[] = [
                'attribute_definition_id' => (string) $definitionId,
                'text_value' => $textValue,
                'boolean_value' => $booleanValue,
                'select_value' => $selectValue,
            ];
        }

        return $rows;
    }

    /**
     * The write-side counterpart, shared by all three of Create/Edit/
     * EditVariableProduct's own write paths. For each submitted row:
     * resolves the real definition, extracts the type-appropriate raw
     * value, diffs via normalizeSubmittedDescriptiveValue()/
     * normalizeCurrentDescriptiveValue() exactly as the old per-
     * definition loops already did, applies via applyDescriptiveAttribute()
     * (unchanged) when different, logs via the same
     * ActivityLogger::logFieldChanged() pattern every other field in
     * these pages already uses (field name = $definitionModel->code,
     * unchanged).
     *
     * THEN — the real, new-with-this-redesign requirement: any
     * definitionId currently in $product->descriptiveAttributes() that
     * is NOT present in ANY submitted row at all is removed via
     * removeDescriptiveAttribute(). A deleted Repeater row means "this
     * attribute no longer applies to this product," not "leave it
     * untouched" — the old per-definition-field design had no
     * equivalent case (every definition always had its own field,
     * always submitted, never simply absent).
     *
     * A row with no resolvable attribute_definition_id (blank, or a
     * definition since deleted) is skipped silently, same defensive
     * posture as seedDescriptiveAttributesPickerRows() above — but
     * importantly is NOT counted as "submitted" for the removal pass
     * below, so it cannot accidentally protect some OTHER, unrelated
     * definitionId from removal.
     *
     * ON CreateProduct SPECIFICALLY — A REAL BUG FOUND WHILE TESTING
     * THIS METHOD, NOT ANTICIPATED IN ADVANCE: CreateProduct's own
     * "single save()" design (see that class's own docblock) requires
     * every descriptiveAttributes() mutation to happen entirely
     * in-memory BEFORE the one real save() call — $product->id() is
     * still null at that point (Product::assignId() only runs inside
     * EloquentProductRepository::save()). Calling logFieldChanged()
     * unconditionally there threw a real TypeError
     * (logFieldChanged()'s own $entityId parameter is a non-nullable
     * string) — caught by running the full pre-existing suite against
     * this change, not assumed safe. Every logFieldChanged() call below
     * is therefore skipped when $product->id() is null, which has a
     * second, correct consequence: it exactly PRESERVES CreateProduct's
     * own original behavior (that old per-definition loop never logged
     * descriptive attributes at all — only logCreated('product', ...)
     * at the very end), rather than introducing new log entries on
     * creation as an unplanned side effect of sharing one method across
     * all three pages. EditProduct/EditVariableProduct are unaffected —
     * their own $product is always already-persisted, with a real id,
     * by the time this method runs.
     */
    public static function syncDescriptiveAttributesFromPickerRows(Product $product, array $rows, ActivityLogger $logger): void
    {
        $submittedDefinitionIds = [];

        foreach ($rows as $row) {
            $definitionId = (string) ($row['attribute_definition_id'] ?? '');

            if ($definitionId === '') {
                continue;
            }

            $definitionModel = AttributeDefinitionModel::find($definitionId);

            if ($definitionModel === null) {
                continue;
            }

            $submittedDefinitionIds[] = $definitionId;

            $type = AttributeType::from($definitionModel->type);

            $rawValue = match (true) {
                $type === AttributeType::TEXT || $type === AttributeType::NUMBER => $row['text_value'] ?? null,
                $type === AttributeType::BOOLEAN => $row['boolean_value'] ?? false,
                $type === AttributeType::SELECT => $row['select_value'] ?? null,
                default => null,
            };

            $currentRaw = $product->descriptiveAttributes()[$definitionId] ?? null;
            $currentNormalized = static::normalizeCurrentDescriptiveValue($currentRaw);
            $submittedNormalized = static::normalizeSubmittedDescriptiveValue($definitionModel, $rawValue);

            if ($submittedNormalized === $currentNormalized) {
                continue;
            }

            if ($product->id() !== null) {
                $logger->logFieldChanged('product', $product->id(), $definitionModel->code, $currentNormalized, $submittedNormalized);
            }

            $definition = static::toDomainAttributeDefinition($definitionModel);

            if ($submittedNormalized === null) {
                $product->removeDescriptiveAttribute($definition);

                continue;
            }

            static::applyDescriptiveAttribute($product, $definitionModel, $rawValue);
        }

        foreach (array_keys($product->descriptiveAttributes()) as $definitionId) {
            $definitionId = (string) $definitionId;

            if (in_array($definitionId, $submittedDefinitionIds, true)) {
                continue;
            }

            $definitionModel = AttributeDefinitionModel::find($definitionId);

            if ($definitionModel === null) {
                continue;
            }

            if ($product->id() !== null) {
                $currentNormalized = static::normalizeCurrentDescriptiveValue($product->descriptiveAttributes()[$definitionId] ?? null);
                $logger->logFieldChanged('product', $product->id(), $definitionModel->code, $currentNormalized, null);
            }

            $product->removeDescriptiveAttribute(static::toDomainAttributeDefinition($definitionModel));
        }
    }

    /**
     * @return Collection<int, AttributeDefinitionModel>
     */
    public static function descriptiveAttributeDefinitions(): Collection
    {
        return AttributeDefinitionModel::where('type', '!=', AttributeType::MULTISELECT->value)->get();
    }

    /**
     * Phase 2 — Price + Stock for SIMPLE products (this task). Values
     * are read/written entirely through App\Services\
     * ProductPricingAndStock (CreateProduct/EditProduct/infolist all
     * share it) — this method only builds the form fields themselves.
     *
     * PERMISSION GATING, CONFIRMED PER-FIELD (the domain owner's own
     * explicit split): Regular/Sale Price are ordinary catalog info any
     * PRODUCT_VIEW holder should SEE (visible, just not editable
     * without PRICE_MANAGE) — ->disabled() only, never ->visible().
     * Cost is hidden ENTIRELY without COST_VIEW (->visible()), editable
     * only with COST_MANAGE (->disabled()) — two separate gates on the
     * same field, not one. Stock has no dedicated inventory permission
     * in Permission's enum (confirmed against its full case list) —
     * PRODUCT_MANAGE is the closest real fit, already this whole page's
     * own base edit permission.
     *
     * static::staffCanForAction() — AuthorizesViaStaffPermission's own
     * private trait method — is still callable here: a trait's private
     * methods become genuinely private members OF the consuming class
     * once `use`d (confirmed against real PHP trait semantics, not
     * merely inherited-and-restricted), so ProductResource's own
     * methods (this one included) can call it directly, exactly as
     * that trait's own docblock already establishes for canAccess()
     * overrides elsewhere in this codebase.
     *
     * ->disabled() ALONE IS NOT THE REAL ENFORCEMENT — a REAL, CONFIRMED
     * GAP found while building this: Filament's own isDehydrated()
     * (Components\Concerns\HasState, installed v5.8.1 source) checks
     * hidden-state, never isDisabled() — a merely-disabled field's
     * value DOES still dehydrate into getState() on submit, unlike a
     * genuinely hidden one (already-confirmed precedent elsewhere in
     * this codebase, which does NOT extend to "disabled"). EditProduct's
     * own updateProduct() therefore re-checks PRICE_MANAGE/COST_MANAGE
     * again, server-side, before ever writing — this form-level
     * ->disabled() is a real UX aid (a staff member literally cannot
     * type into the field), not the security boundary.
     *
     * LAYOUT — two PAIRS, not four stacked full-width rows: regular/
     * sale price together, then cost/stock_quantity, the same compaction
     * generalTabComponents() above already applies. Only WHERE each
     * field renders moved — every label, ->numeric()/->integer()/
     * ->minValue()/->step()/->default() and both permission gates are
     * untouched. Cost is ->visible()-gated on COST_VIEW (above):
     * Filament gives a hidden component's own grid-column wrapper its
     * `fi-hidden` class precisely "so that they don't consume grid
     * space" (vendor/filament/schemas/src/Components/Component.php), so
     * a staff member without COST_VIEW sees stock_quantity lead the row
     * rather than an empty half sitting next to it.
     *
     * @return array<int, Component>
     */
    protected static function priceStockTabComponents(): array
    {
        return [
            // Regular/Sale price pair, then Cost/Stock pair — see this
            // method's own LAYOUT docblock above (incl. the COST_VIEW-
            // hidden case).
            Grid::make(2)
                ->schema([
                    // VAL-1: at least 0.01 (a free item is a promo code or a campaign), and a sale price below the regular one —
                    // ProductPricingAndStock refuses both again at the write (RestrictedPriceWriteGuard)
                    TextInput::make('regular_price')
                        ->label(__('products.fields.regular_price'))
                        ->numeric()
                        ->minValue(static::MIN_PRICE)
                        ->validationMessages(['min' => __('products.price.min')])
                        ->step(0.01)
                        ->disabled(fn (): bool => ! static::staffCanForAction(Permission::PRICE_MANAGE)),
                    TextInput::make('sale_price')
                        ->label(__('products.fields.sale_price'))
                        ->numeric()
                        ->minValue(static::MIN_PRICE)
                        ->validationMessages(['min' => __('products.price.min')])
                        ->rule(static::saleBelowRegularRule(static fn (Get $get): mixed => $get('regular_price')))
                        ->step(0.01)
                        ->disabled(fn (): bool => ! static::staffCanForAction(Permission::PRICE_MANAGE)),
                ]),
            Grid::make(2)
                ->schema([
                    TextInput::make('cost')
                        ->label(__('products.fields.cost'))
                        ->numeric()
                        ->minValue(0)
                        ->step(0.01)
                        ->visible(fn (): bool => static::staffCanForAction(Permission::COST_VIEW))
                        ->disabled(fn (): bool => ! static::staffCanForAction(Permission::COST_MANAGE)),
                    // VAL-1: blank on EDIT is a field error, never a silent 0 (the edit page writes it as a compare-and-swap against
                    // what it loaded — StockAdjuster); blank on create still means "no stock yet". The ceiling is the column's width.
                    TextInput::make('stock_quantity')
                        ->label(__('products.fields.stock_quantity'))
                        ->numeric()
                        ->integer()
                        ->minValue(0)
                        ->maxValue(\App\Services\StockAdjuster::MAX_QUANTITY)
                        ->default(0)
                        ->required(fn (string $operation): bool => $operation === 'edit')
                        ->validationMessages(['required' => __('products.stock.required')])
                        ->disabled(fn (): bool => ! static::staffCanForAction(Permission::PRODUCT_MANAGE)),
                ]),
            // The optional shipping class (shipping stage 5b): stored on the single universal variation and written
            // by ShippingClassAssigner after the product is saved — see shippingClassSelect().
            static::shippingClassSelect('create'),
            static::weightGramsInput(),
            Text::make(__('shipping.classes.assignment.required_fact'))->color('gray')->size('sm'),
            HelpLink::group(['class_assignment', 'class_required'], 'shipping'),
        ];
    }

    /** VAL-1 (owner decision): the lowest regular or sale price; a free item is a promo code or a campaign, never a 0 price. */
    public const MIN_PRICE = 0.01;

    /**
     * VAL-1 (VAL-0 #6): a sale price field's rule — lower than the regular price it stands over, which $regularOf reads from the form
     * (null or blank = no regular to compare with). Amounts are read by MoneyInput, as the write reads them.
     *
     * @param  Closure(Get): mixed  $regularOf
     */
    public static function saleBelowRegularRule(Closure $regularOf): Closure
    {
        return static fn (Get $get): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($get, $regularOf): void {
            if (! self::isBelow($value, $regularOf($get))) {
                $fail(__('products.price.sale_not_below_regular'));
            }
        };
    }

    /**
     * VAL-1: a regular price field's rule — higher than the sale price that falls back onto it, which $saleOf reads from the form (null
     * or blank = no such sale price). For a variation row whose own sale field is empty (the product's sale price applies to it).
     *
     * @param  Closure(Get): mixed  $saleOf
     */
    public static function regularAboveSaleRule(Closure $saleOf): Closure
    {
        return static fn (Get $get): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($get, $saleOf): void {
            if (! self::isBelow($saleOf($get), $value)) {
                $fail(__('products.price.regular_not_above_sale'));
            }
        };
    }

    /** Is $lower strictly below $upper? True when either is blank or not an amount (nothing to compare; the field's own rules speak). */
    private static function isBelow(mixed $lower, mixed $upper): bool
    {
        $currency = \EasyCo\Pricing\DefaultCurrency::get();
        $low = is_scalar($lower) && trim((string) $lower) !== '' ? \App\Services\MoneyInput::parse((string) $lower, $currency) : null;
        $high = is_scalar($upper) && trim((string) $upper) !== '' ? \App\Services\MoneyInput::parse((string) $upper, $currency) : null;

        return $low === null || $high === null || $low->minorValue() < $high->minorValue();
    }

    /**
     * MEAS-1: the variation weight in WHOLE GRAMS (empty = unknown, never 0), the ONE field of the SIMPLE product form and of every variation row of
     * a VARIABLE product. Never shown on the storefront - it is for the courier waybills. The write is VariationWeightWriter's (it goes through
     * Variation::setDimensions()); a disabled field (no PRODUCT_MANAGE) is not submitted, so a missing key is "no change".
     */
    public static function weightGramsInput(string $name = 'weight_grams'): TextInput
    {
        return TextInput::make($name)
            ->label(__('products.fields.weight_grams'))
            ->afterLabel(InfoHint::make((string) __('products.fields.weight_grams_help'), $name))
            ->numeric()
            ->integer()
            ->minValue(VariationWeightWriter::MIN)
            ->maxValue(VariationWeightWriter::MAX)
            ->step(1)
            ->inputMode('numeric')
            ->disabled(fn (): bool => ! static::staffCanForAction(Permission::PRODUCT_MANAGE));
    }

    /**
     * The ONE "Shipping class" select of the SIMPLE product form and of every variation row of a VARIABLE product
     * (shipping stages 5b/5e): the options are every class by name (the value is the class id).
     *
     * THE CLASS IS REQUIRED HERE — in the admin forms only (stage 5e). The domain, the quote, importers and the API stay
     * permissive: a variation with no class still quotes (a blank class means "no class") and is not blocked anywhere
     * else; the requirement is this form rule, plus the overview's health line and the assign-missing command that
     * gives existing data a class. A refusal is a translated field error on the select. The assigner itself has no
     * such rule (a system caller may still clear a class).
     *
     * $prefill says when the store's DEFAULT class is pre-selected: 'never' (an existing row — a legacy blank or
     * free-text value shows as empty and must be chosen), 'create' (the SIMPLE form while creating) or 'always' (a
     * brand-new variation row). When the store has no class at all the field carries a fact line with a link to the
     * classes page (the form's state is not kept there). The write is NOT this field's: the pages call
     * applyShippingClass() after the product itself is saved.
     *
     * @param  'never'|'create'|'always'  $prefill
     */
    public static function shippingClassSelect(string $prefill = 'never'): Select
    {
        return Select::make('shipping_class')
            ->label(__('shipping.classes.assignment.label'))
            ->placeholder(__('shipping.classes.assignment.choose'))
            ->options(fn ($livewire): array => static::shippingClassFacts($livewire)['options'])
            ->required()
            ->validationMessages(['required' => __('shipping.classes.errors.class_required')])
            ->default(fn ($livewire, ?string $operation = null): ?string => $prefill === 'always' || ($prefill === 'create' && $operation === 'create')
                ? static::shippingClassDefaultId($livewire)
                : null)
            ->helperText(fn ($livewire): ?HtmlString => static::shippingClassFacts($livewire)['options'] === []
                ? new HtmlString(e(__('shipping.classes.assignment.none_exist')).' <a href="'.e(ShippingClassResource::getUrl('index')).'" style="text-decoration: underline;">'.e(__('shipping.classes.assignment.go_to_classes')).'</a> '.e(__('shipping.classes.assignment.state_not_kept')))
                : null)
            ->disabled(fn (): bool => ! static::staffCanForAction(Permission::PRODUCT_MANAGE));
    }

    /**
     * The class options, read ONCE per Livewire component however many rows ask.
     *
     * @return array{options: array<string, string>}
     */
    private static function shippingClassFacts($livewire): array
    {
        static $memo = null;
        $memo ??= new WeakMap();

        return $memo[$livewire] ??= (function (): array {
            $options = [];

            foreach (app(ShippingClassRepository::class)->all() as $class) {
                $options[(string) $class->id()] = $class->name().' ('.$class->code().')';
            }

            return ['options' => $options];
        })();
    }

    /** The store's default class id — read only when a field asks to pre-select it (once per component), else never. */
    private static function shippingClassDefaultId($livewire): ?string
    {
        static $memo = null;
        $memo ??= new WeakMap();

        if (! isset($memo[$livewire])) {
            $default = static::shippingClassFacts($livewire)['options'] === [] ? null : app(ShippingClassRepository::class)->findDefault()?->id();
            $memo[$livewire] = ['id' => $default === null ? null : (string) $default];
        }

        return $memo[$livewire]['id'];
    }

    /**
     * The class id the stored class CODE stands for, or null (no class — or a legacy free-text value that names no
     * class, which the select shows as empty).
     */
    public static function shippingClassIdForCode(?string $code): ?string
    {
        if ($code === null || trim($code) === '') {
            return null;
        }

        foreach (app(ShippingClassRepository::class)->all() as $class) {
            if ($class->code() === $code) {
                return (string) $class->id();
            }
        }

        return null;
    }

    /**
     * Writes the submitted shipping class through ShippingClassAssigner — called by the product pages AFTER their own
     * save has committed (the assigner's hook must fire after a commit). Only a CHANGE is written: the submitted id is
     * compared with the id the stored code stands for, so an untouched select never clears a legacy free-text value.
     * A refusal (the class was deleted meanwhile, ...) is told to the merchant; the product itself is already saved.
     *
     * @param  string  $target  product (a SIMPLE product's single variation) | variation
     */
    public static function applyShippingClass(string $target, string $id, mixed $submitted, ?string $storedCode): void
    {
        // a select of numeric ids hands the value back as an int
        $submittedId = is_scalar($submitted) && (string) $submitted !== '' ? (string) $submitted : null;

        if ($submittedId === static::shippingClassIdForCode($storedCode)) {
            return;
        }

        try {
            $assigner = app(ShippingClassAssigner::class);
            $target === 'product' ? $assigner->setForProduct($id, $submittedId) : $assigner->setForVariation($id, $submittedId);
        } catch (ShippingClassInvalidException|ShippingClassNotFoundException $exception) {
            Notification::make()
                ->title(__('shipping.classes.assignment.not_saved', ['reason' => $exception->getMessage()]))
                ->warning()
                ->send();
        }
    }

    /**
     * The single featured/representative photo — a media picker (ML-3: «Избери от медията» OR «Качи нова»; the state is a MEDIA ID, never a disk path). NOT a separate underlying
     * concept: ProductMedia's own class docblock records a deliberate "NO is_primary field — the item at sortOrder = 0 is implicitly the primary photo" decision. This field is edited
     * independently for a cleaner admin UI, but is merged with galleryPhotoComponents()'s own list into ONE ordered image collection before ever reaching
     * ProductPhotoSync (CreateProduct / EditProduct / EditVariableProduct) — this field's value always becomes sort_order 0, never a second, competing "is primary" concept.
     * Removing the photo only detaches it; the asset stays in «Медия».
     *
     * @return array<int, Component>
     */
    protected static function mainPhotoComponents(): array
    {
        return [
            static::photoPicker('main_photo_id'),
        ];
    }

    /**
     * The rest of the product's photos — a picker with a list (ML-3): thumbnails in order, ← → to reorder, × to detach. At most `max_photos_per_product` − 1 (the main photo is one of the
     * product's photos). That is only the FIELD'S limit: ProductMediaCountGuard (which counts every pivot of the product, the video too) stays the one real enforcement point on save,
     * with its own message, matching the API.
     *
     * @return array<int, Component>
     */
    protected static function galleryPhotoComponents(): array
    {
        return [
            static::photoPicker('gallery_photo_ids', max(1, (int) config('services.media.max_photos_per_product', 10) - 1))
                ->rules([
                    fn (Get $get): \Closure => function (string $attribute, mixed $value, \Closure $fail) use ($get): void {
                        $main = $get('main_photo_id');

                        if (filled($main) && in_array((int) $main, array_map('intval', (array) $value), true)) {
                            $fail(__('products.fields.gallery_has_main'));
                        }
                    },
                ]),
        ];
    }

    /** A product photo picker: images only, at least the configured minimum size, the photos the product already has are never re-checked against it. */
    protected static function photoPicker(string $name, ?int $max = null): MediaPicker
    {
        $picker = MediaPicker::make($name)
            ->hiddenLabel()
            ->plainImagesOnly()
            ->minDimensions()
            ->exemptFromMinimum(fn (?\Illuminate\Database\Eloquent\Model $record): array => $record === null ? [] : ProductMediaModel::query()->where('product_id', $record->getKey())->pluck('media_id')->all());

        return $max === null ? $picker : $picker->multiple($max);
    }
    /**
     * media-domain-design.md §4/§8: VIDEO is a real, supported
     * MediaAsset type — stored exactly as uploaded, no processing
     * pipeline (§4, a deliberate v1 scope decision, not a gap). Shares
     * the SAME catalog_product_media pivot as photos (§2.1/§8 — the
     * pivot isn't photo-specific), only ever created as
     * MediaType::VIDEO — see EditProduct::syncMedia()/
     * CreateProduct::attachMedia(). Single video per product (this
     * task's own explicit scope, matching real usage — see this
     * class's docblock/media-domain-design.md §4's "video is used
     * sparingly" note) — video_autoplay below applies to this one
     * attachment, stored on ITS OWN ProductMedia pivot row (§2.1: the
     * per-attachment record, not MediaAsset itself — see that class's
     * own docblock).
     *
     * @return array<int, Component>
     */
    protected static function videoComponents(): array
    {
        return [
            // ML-3: a media picker in video mode (single). The state is a media id; the autoplay toggle below belongs to the pivot of this one video.
            MediaPicker::make('video_id')
                ->hiddenLabel()
                ->videos(),
            Toggle::make('video_autoplay')
                ->label(__('products.fields.video_autoplay'))
                ->default(false),
        ];
    }

    /**
     * "Drag & Drop your files or Browse (max N MB)" — Filament's own
     * FileUpload ->placeholder() maps directly to FilePond's own
     * labelIdle option (confirmed against the installed JS source,
     * vendor/filament/forms/resources/js/components/file-upload.js),
     * the text shown ABOVE the drag/drop button only while the field is
     * empty — exactly this task's own request, and FilePond's default
     * labelIdle already embeds the "Browse" action as this same
     * `filepond--label-action`-classed span, replicated here so
     * providing a custom placeholder doesn't silently lose that
     * click-to-browse behavior.
     *
     * public (not protected): EditVariableProduct's own per-variation
     * photo field (variation_photos, existingVariationsComponents())
     * reuses this SAME real config-driven text verbatim rather than
     * duplicating the logic — that class is a Page, not a subclass of
     * this Resource, so `protected` would be unreachable from it.
     */
    public static function mediaUploadPlaceholder(string $configKey, int $defaultKb): string
    {
        $maxMb = round(config($configKey, $defaultKb) / 1024, 1);

        // number_format(), not a bare (string) cast, before trimming
        // trailing zeros — a real, confirmed bug caught in a live
        // browser check: rtrim(..., '0') on a plain "10"/"100" string
        // (no decimal point at all, since PHP casts a whole float like
        // 10.0 to "10") strips a trailing zero from the INTEGER part
        // itself, silently turning 10 MB / 100 MB into "1". Forcing one
        // decimal place first (number_format($maxMb, 1, '.', '')
        // -> "10.0"/"100.0") gives rtrim() an actual fractional zero to
        // trim, protecting the integer digits.
        $formatted = rtrim(rtrim(number_format($maxMb, 1, '.', ''), '0'), '.');

        return __('products.fields.media_upload_hint', ['max' => $formatted]);
    }

    /**
     * The four status views the products list's toolbar buttons offer, in D1's
     * own order: Active · Draft · Archived · All.
     *
     * THE VALUES ARE THE COLUMN VALUES for the first three and the literal 'all'
     * for the fourth — which is why {@see statusViewFrom()} can hand the view
     * straight to a `where('status', …)` without a lookup table to drift out of
     * sync, while 'all' (the one view that adds no constraint) is spelled out.
     */
    public const STATUS_VIEWS = [
        ProductStatus::ACTIVE->value,
        ProductStatus::DRAFT->value,
        ProductStatus::ARCHIVED->value,
        'all',
    ];

    /** The default view (D1): the products actually on sale. */
    public const STATUS_VIEW_DEFAULT = ProductStatus::ACTIVE->value;

    /**
     * The status view the given Livewire component is showing — the ONE reader of
     * the page's own `statusView` property, whitelisted against
     * {@see STATUS_VIEWS} so a crafted or stale `?status=…` can never reach a
     * query.
     *
     * WHY THE PAGE HOLDS IT: the choice has to live in the URL query string so a
     * reload and a back-navigation return to the same view (D1), which is
     * Livewire's own `#[Url]` property on ListProducts. This method is how the
     * Resource's table closures read it, defensively: a Livewire component
     * without that property (or with a value none of the four views matches)
     * gets the default rather than an error.
     */
    public static function statusViewFrom(mixed $livewire): string
    {
        $livewireHasTheProperty = is_object($livewire) && property_exists($livewire, 'statusView');

        $view = $livewireHasTheProperty ? (string) $livewire->statusView : '';
        $normalized = in_array($view, self::STATUS_VIEWS, true) ? $view : self::STATUS_VIEW_DEFAULT;

        // SELF-HEALING, and deliberately here rather than in a validator: this is
        // the ONE place that knows the whitelist, so it is also the only place a
        // crafted or stale `?status=…` can be normalised ON THE PAGE ITSELF — the
        // toolbar then highlights exactly one button, and the #[Url] attribute
        // stops echoing the unknown value back into the URL on the next request.
        if ($livewireHasTheProperty && $normalized !== $view) {
            $livewire->statusView = $normalized;
        }

        return $normalized;
    }

    /**
     * WHERE a product row's own name and photo link to — the ONE
     * definition of that destination, shared by the `name` and
     * `thumbnail_path` columns in the table below, so the two can never
     * drift apart.
     *
     * THE DESTINATION ITSELF IS UNCHANGED from the row-wide
     * `recordUrl()` this list used to carry: a staff member without edit
     * rights goes to View, a SIMPLE product goes to Edit, anything else
     * (a VARIABLE product) goes to `EditVariableProduct` — the same three
     * branches, checked in the same order, that `recordUrl()` resolved.
     * Every destination the list had is therefore still reachable,
     * exactly once.
     *
     * WHAT CHANGED IS WHERE IT IS APPLIED: the ROW is no longer a link
     * (the row-wide `recordUrl()` is gone — see its own replacement
     * comment inside table()), so every cell's text is selectable by
     * dragging again, and the link lives on the two cells a staff member
     * actually clicks: the name and the photo. The three-dot action group
     * is untouched.
     *
     * WHY IT IS A SHARED METHOD RATHER THAN ONE INLINE MATCH PER COLUMN:
     * two copies of a three-branch match is exactly how a link quietly
     * starts disagreeing with its twin. One definition, two readers.
     *
     * WHY EACH COLUMN'S OWN ->url() CLOSURE ALSO DECLARES AN UNUSED
     * `$state` PARAMETER — not a mistake, and deliberately not this
     * method's business: Filament v5.8.1 only evaluates a table column's
     * url() for a CELL when the closure has a parameter NAMED `state`
     * (CanOpenUrl::hasStateBasedUrls(), consulted by getUrl($state),
     * which is what the cell renderers of both TextColumn and ImageColumn
     * call — confirmed by reading the installed source, not assumed: the
     * `$formatState` closures in TextColumn.php and ImageColumn.php both
     * pass a single state argument). A closure taking only `($record)`
     * evaluates to null at render time, and the cell silently stops being
     * a link. The destination is still decided here, from the record
     * alone — the state parameter is only what makes Filament ask.
     */
    public static function recordLinkUrl(ProductModel $record): string
    {
        return match (true) {
            ! static::canEdit($record) => static::getUrl('view', ['record' => $record]),
            $record->type === ProductType::SIMPLE->value => static::getUrl('edit', ['record' => $record]),
            default => static::getUrl('edit-variable', ['record' => $record]),
        };
    }

    public static function table(Table $table): Table
    {
        return $table
            // DEFAULT SORT: the product timeline (D5) — newest/most-
            // recently-promoted first. Deliberately NOT added inside
            // modifyQueryUsing() above/below (that closure only ever
            // handles the archived-only filter's own query
            // pre-conditioning, never ordering) — ->defaultSort() is
            // Filament's own real mechanism for this, confirmed against
            // the installed v5.8.1 source
            // (Filament\Tables\Concerns\CanSortRecords::
            // applySortingToTableQuery()): a user's own column sort is
            // applied FIRST (line ~96, "$column->applySort($query,
            // $sortDirection)"), and this default sort is then always
            // ALSO applied (line ~112, guarded only by
            // "$defaultSort !== $tableSortColumn") — so clicking a
            // sortable column becomes the PRIMARY sort key, with
            // timeline_at reduced to a secondary tie-break, never
            // silently overridden or suppressed. The stable `id desc`
            // tie-break is NOT added manually here: Filament's own
            // Table::$hasDefaultKeySort defaults to true (confirmed:
            // Filament\Tables\Table\Concerns\CanSortRecords::
            // hasDefaultKeySort()), which the SAME method (lines
            // ~119-140) uses to automatically append
            // "ORDER BY catalog_products.id DESC" whenever the query
            // doesn't already sort by the key column — matching the
            // active sort direction, exactly the (timeline_at, id)
            // pair the new composite index backs.
            ->defaultSort('timeline_at', 'desc')
            // Single subquery-select, not a formal Eloquent relation on
            // Catalog's own ProductModel: EasyCo\Catalog has no
            // composer/package dependency on EasyCo\Media anywhere
            // (confirmed — grep found zero existing cross-references),
            // and a HasOne relation to EasyCo\Media\Persistence\Eloquent\
            // ProductMediaModel would be the first one, a genuine new
            // package-boundary coupling CLAUDE.md rule 9 warns against
            // ("cross-domain references are always by id/string
            // contract, never a direct package dependency"). This raw,
            // correlated subquery lives entirely in the app/ layer
            // (already a legitimate composition point spanning both
            // packages) and resolves every row's thumbnail in the
            // table's one query, avoiding N+1 without the coupling.
            //
            // BOTH SIMPLE and VARIABLE products are shown here by
            // default — this Resource's list is no longer SIMPLE-only
            // by scope. EditAction::make()->url() and recordUrl() below
            // route each type to its own real edit page (EditProduct /
            // EditVariableProduct) — a VARIABLE row is no longer routed
            // away from editing entirely, now that
            // EditVariableProduct's own parent-fields-only scaffold
            // exists (per-variation price/cost/stock/barcode/
            // is_purchasable and adding new variations are still
            // separate, later steps — see that page's own docblock).
            //
            // THE STATUS VIEW IS THE ONLY STATUS FILTER ON THIS LIST (D1/D2).
            // The "archived only" Filter and the unconditional ARCHIVED exclusion
            // that had to detect it are both gone: modifyQueryUsing() runs BEFORE
            // filters in Filament's own query pipeline
            // (HasRecords::getFilteredTableQuery()), so the old closure had to ask
            // a FILTER whether it was active before it could decide to exclude
            // anything — a query constraint sharing its decision with a filter was
            // exactly the coupling D2 removes. The view now comes from ONE place
            // (the page's own `statusView` property, read through
            // statusViewFrom()), and 'all' is the only view that adds no
            // constraint.
            //
            // $livewire is injected BY NAME, not type — a real, confirmed
            // mechanism (Table::resolveDefaultClosureDependencyForEvaluationByName()
            // resolves the 'livewire' parameter name specifically, checked directly
            // against the installed v5.8.1 source).
            ->modifyQueryUsing(function (Builder $query, $livewire): Builder {
                $statusView = static::statusViewFrom($livewire);

                if ($statusView !== 'all') {
                    $query->where('status', $statusView);
                }

                return $query
                    ->addSelect([
                        'thumbnail_path' => DB::table('catalog_product_media')
                            ->join('catalog_media', 'catalog_media.id', '=', 'catalog_product_media.media_id')
                            ->whereColumn('catalog_product_media.product_id', 'catalog_products.id')
                            ->orderBy('catalog_product_media.sort_order')
                            ->limit(1)
                            ->select('catalog_media.path'),
                    ]);
            })
            ->columns([
                ImageColumn::make('thumbnail_path')
                    ->label(__('products.fields.thumbnail'))
                    ->disk(config('services.media.default_disk', 'public'))
                    // HEIGHT ONLY — see THUMBNAIL_HEIGHT_PX's own
                    // docblock: NOT ->imageSize() and NOT ->square(),
                    // because either one writes a WIDTH beside the height,
                    // and that height/width pair is what made these
                    // thumbnails look wrong (a non-square photo is cropped
                    // into a square box instead of keeping its own shape).
                    ->imageHeight(self::THUMBNAIL_HEIGHT_PX)
                    // THE PHOTO IS THE SECOND OF THE TWO LINKS (the name
                    // is the other). Both resolve through the ONE
                    // recordLinkUrl() above, so they cannot disagree
                    // about the destination. The declared-but-unused
                    // `$state` is what makes Filament render the link at
                    // all — see that method's own docblock.
                    ->url(fn (mixed $state, ProductModel $record): string => static::recordLinkUrl($record)),
                TextColumn::make('name')
                    // The translated field label, matching the form and
                    // the infolist. WITHOUT it Filament falls back to the
                    // raw attribute name ("Name") — untranslated English
                    // inside an otherwise Bulgarian panel, which is
                    // exactly how this column read. Every other column of
                    // this table already carries a translated label (all
                    // eight are asserted in ProductResourceTest).
                    ->label(__('products.fields.name'))
                    ->searchable()
                    ->sortable()
                    // THE NAME IS THE FIRST OF THE TWO LINKS — the same
                    // recordLinkUrl() the photo uses, and the same
                    // destination the row-wide recordUrl() used to
                    // produce. See recordLinkUrl()'s docblock for why the
                    // unused `$state` parameter is required.
                    ->url(fn (mixed $state, ProductModel $record): string => static::recordLinkUrl($record)),
                TextColumn::make('price_display')
                    ->label(__('products.fields.price_display'))
                    ->html()
                    // NOT sortable — a PriceRange has no single scalar
                    // column to ORDER BY (its "lowest final" is computed
                    // per-page, in memory, from a batched resolve — see
                    // priceRangeHtml()'s own docblock); sorting by price
                    // would need a real, indexed price-range column this
                    // Resource does not maintain, a separate future task
                    // if ever needed.
                    ->getStateUsing(fn (ProductModel $record, $livewire): string => static::priceRangeHtml(
                        static::priceRangeForRecord($record, $livewire)
                    )),
                TextColumn::make('base_sku')
                    ->label(__('products.fields.base_sku'))
                    ->searchable()
                    // COPYABLE (D-products-list-links): the SKU is the
                    // value a staff member pastes elsewhere, so clicking
                    // the value — or the small copy icon after it, below —
                    // puts it on the clipboard and tooltips Filament's own
                    // translated message
                    // (filament::components/copyable.messages.copied —
                    // "Копирано" in the Bulgarian panel, 'Copied' in
                    // English), not a string of ours to keep in sync.
                    //
                    // IT CANNOT NAVIGATE: Filament's copy handler is
                    // `x-on:click.prevent.stop`, and this column carries no
                    // ->url() of its own — the row-wide link is gone (see
                    // the end of table()).
                    ->copyable()
                    // The icon is what makes the affordance visible at all:
                    // ->copyable() alone only sets a pointer cursor and
                    // the click handler (confirmed in the installed theme:
                    // `.fi-ta-text-item > .fi-copyable { cursor: pointer;
                    // … }` carries no glyph). IconPosition::After puts it
                    // after the value, and the closure keeps it off a blank
                    // cell. It sits INSIDE the copyable span, so the icon
                    // is part of the click target, not a second one.
                    ->icon(fn (?string $state): ?string => filled($state) ? 'heroicon-o-clipboard' : null)
                    ->iconPosition(IconPosition::After)
                    ->iconColor('gray'),
                TextColumn::make('status')
                    ->label(__('products.fields.status'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => __("products.status_options.{$state}"))
                    ->color(fn (string $state): string => match (ProductStatus::from($state)) {
                        ProductStatus::ACTIVE => 'success',
                        ProductStatus::DRAFT => 'gray',
                        ProductStatus::ARCHIVED => 'danger',
                    }),
                TextColumn::make('catalog_visibility')
                    // Shorter, table-only label — the full
                    // "products.fields.catalog_visibility" label stays as
                    // it is everywhere else (form, infolist, the
                    // TernaryFilter below); this column alone is tight on
                    // horizontal space next to the new price column, and
                    // the badge's own color already makes the visible/
                    // hidden meaning clear without the longer wording.
                    ->label(__('products.fields.catalog_visibility_column'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => __("products.visibility_options.{$state}"))
                    ->color(fn (string $state): string => $state === CatalogVisibility::VISIBLE->value ? 'success' : 'gray'),
                TextColumn::make('brand.name')
                    ->label(__('products.fields.brand_id'))
                    ->visible(fn (): bool => static::brandFieldEnabled()),
                // ProductModel::categories() — a real, read-only
                // BelongsToMany added specifically so Filament's table
                // columns/filters have something to query against (see
                // that relation's own docblock); the domain layer's own
                // category writes still go exclusively through
                // ProductCategoryRepository.
                TextColumn::make('categories.name')
                    ->label(__('products.fields.categories'))
                    ->bulleted()
                    ->limitList(3),
            ])
            ->filters([
                TernaryFilter::make('catalog_visibility')
                    ->label(__('products.fields.catalog_visibility'))
                    ->queries(
                        true: fn ($query) => $query->where('catalog_visibility', CatalogVisibility::VISIBLE->value),
                        false: fn ($query) => $query->where('catalog_visibility', CatalogVisibility::HIDDEN->value),
                    ),
                // is_purchasable lives on the universal Variation, not on
                // Product itself at the DB level — confirmed via
                // ProductModel::variations() (HasMany). Filtered via that
                // real relationship, not a nonexistent Product column.
                TernaryFilter::make('is_purchasable')
                    ->label(__('products.fields.is_purchasable'))
                    ->queries(
                        true: fn ($query) => $query->whereHas('variations', fn ($q) => $q->where('is_purchasable', true)),
                        false: fn ($query) => $query->whereHas('variations', fn ($q) => $q->where('is_purchasable', false)),
                    ),
                SelectFilter::make('brand_id')
                    ->label(__('products.fields.brand_id'))
                    ->options(fn (): array => BrandModel::pluck('name', 'id')->all())
                    ->visible(fn (): bool => static::brandFieldEnabled()),
                SelectFilter::make('season_id')
                    ->label(__('products.fields.season_id'))
                    ->options(fn (): array => SeasonModel::pluck('name', 'id')->all())
                    ->visible(fn (): bool => static::seasonFieldEnabled()),
                SelectFilter::make('product_group_id')
                    ->label(__('products.fields.product_group_id'))
                    ->options(fn (): array => ProductGroupModel::pluck('name', 'id')->all())
                    ->visible(fn (): bool => static::productGroupFieldEnabled()),
                // NOT ->relationship(): a real, confirmed gap found in
                // a live check — SelectFilter::relationship() builds its
                // OWN options from the relationship internally and
                // silently ignores any ->options() also set (confirmed
                // against the installed v5.8.1 source,
                // SelectFilter::getFormField()'s query-vs-plain branch),
                // and without ->preload() that relationship-driven
                // Select shows NOTHING until the user types a search
                // term — exactly the "empty dropdown" this replaces. A
                // plain ->options() (this task's own real, tree-ordered
                // hierarchicalOptions(), eagerly evaluated, no
                // preload/search-typing gap) plus a manual ->query()
                // whereHas() against the same read-only
                // ProductModel::categories() the column above displays.
                SelectFilter::make('categories')
                    ->label(__('products.fields.categories'))
                    ->options(fn (): array => CategoryResource::hierarchicalOptions())
                    ->searchable()
                    ->query(function (Builder $query, array $data): Builder {
                        if (blank($data['value'] ?? null)) {
                            return $query;
                        }

                        return $query->whereHas(
                            'categories',
                            fn (Builder $categoriesQuery): Builder => $categoriesQuery->where('catalog_categories.id', $data['value'])
                        );
                    }),
                // Mirrors the 'categories' filter above exactly, against
                // the same kind of read-only many-to-many
                // (ProductModel::tags(), catalog_product_tags) — and, like
                // 'brand_id'/'season_id'/'product_group_id'/'categories',
                // it is also the deep-link target of TagResource's
                // products_count column (?filters[tags][value]=<id>), so
                // it is a real, visible, manually-usable filter rather
                // than a hidden-fields-only one like 'attribute_usage'.
                SelectFilter::make('tags')
                    ->label(__('products.fields.tags'))
                    ->options(fn (): array => TagModel::pluck('name', 'id')->all())
                    ->searchable()
                    ->visible(fn (): bool => static::tagsFieldEnabled())
                    ->query(function (Builder $query, array $data): Builder {
                        if (blank($data['value'] ?? null)) {
                            return $query;
                        }

                        return $query->whereHas(
                            'tags',
                            fn (Builder $tagsQuery): Builder => $tagsQuery->where('catalog_tags.id', $data['value'])
                        );
                    }),
                // P6e-1: the same many-to-many filter for «Колекции» (ProductModel::collections()); also the deep-link target of CollectionResource's products_count column. Only while the switch is ON.
                SelectFilter::make('collections')
                    ->label(__('products.fields.collection'))
                    // LAZY options: the list is read only when the filter is searched or has a chosen value, so the products list renders with the SAME number of queries with the switch ON and OFF
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search): array => CollectionModel::where('name', 'like', '%'.$search.'%')->orderBy('name')->limit(50)->pluck('name', 'id')->all())
                    ->getOptionLabelUsing(fn ($value): ?string => CollectionModel::find($value)?->name)
                    ->visible(fn (): bool => static::collectionsEnabled())
                    ->query(function (Builder $query, array $data): Builder {
                        if (blank($data['value'] ?? null)) {
                            return $query;
                        }

                        return $query->whereHas(
                            'collections',
                            fn (Builder $collectionsQuery): Builder => $collectionsQuery->where('catalog_collections.id', $data['value'])
                        );
                    }),
                // Deep-link-only, driven entirely by AttributeDefinition
                // Resource/AttributeValueResource's own descriptive_count
                // column ->url() callbacks via Filament's real
                // ListRecords::$tableFilters URL binding (#[Url(as:
                // 'filters')], confirmed against the installed v5.8.1
                // source — vendor/filament/filament/src/Resources/Pages/
                // ListRecords.php).
                //
                // DELIBERATELY NOT ->hidden() — a real, confirmed gap
                // found while testing: Table\Concerns\HasFilters::
                // getFilters() defaults to $withHidden = false, and
                // Livewire\Concerns\HasFilters::applyFiltersToTableQuery()
                // calls that SAME no-args getFilters() for BOTH building
                // the Filters panel AND applying every filter's ->query()
                // to the table's query — so ->hidden() would have
                // silently excluded this filter from ever actually
                // running, not just from the UI (this was tried first;
                // a real test confirmed it filtered nothing). This
                // Filter therefore stays registered normally — it DOES
                // appear in the FiltersAction panel, but with no visible
                // controls (->schema() is Hidden fields only, and
                // ->label('') suppresses its heading), so the practical
                // footprint is minimal. Flagged as a known, minor,
                // accepted UI quirk rather than silently worked around.
                //
                // Replaces RelatedProductsDescriptive on BOTH resources
                // ONLY — the two DESCRIPTIVE drill-down pages, not the
                // two AXIS ones. RelatedProductsAxis stays untouched: it
                // is currently the ONLY place in this admin panel a
                // VARIABLE product's row is viewable at all (this
                // Resource's own query below is hard-scoped to
                // type=SIMPLE, and axis usage — confirmed against
                // Product::setVariationAxes(), which throws for any
                // non-VARIABLE product — can only ever exist on a
                // VARIABLE product). Redirecting axis_count here would
                // make that link always show zero results. See this
                // task's own report for the flagged follow-up: axis
                // usage gets its own proper redirect once a real
                // VARIABLE-product admin view exists.
                //
                // Query mirrors the two retired pages' own real,
                // proven subqueries EXACTLY, not re-derived: when
                // attribute_value_id is set (AttributeValueResource's
                // own link), filter by attribute_value_id alone — no
                // explicit is_variation_axis check, because that column
                // is only ever populated on a descriptive
                // (is_variation_axis=false) row in the first place (see
                // catalog_product_attributes' own migration comment).
                // When only attribute_definition_id is set
                // (AttributeDefinitionResource's own link), filter by
                // attribute_definition_id AND is_variation_axis=false
                // explicitly, since a definition can have BOTH
                // descriptive and axis rows across different products.
                Filter::make('attribute_usage')
                    ->label('')
                    ->schema([
                        Hidden::make('attribute_definition_id'),
                        Hidden::make('attribute_value_id'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $definitionId = $data['attribute_definition_id'] ?? null;
                        $valueId = $data['attribute_value_id'] ?? null;

                        if (blank($definitionId) && blank($valueId)) {
                            return $query;
                        }

                        return $query->whereIn('id', function ($subQuery) use ($definitionId, $valueId): void {
                            $subQuery->select('product_id')->from('catalog_product_attributes');

                            if (filled($valueId)) {
                                $subQuery->where('attribute_value_id', $valueId);

                                return;
                            }

                            $subQuery->where('attribute_definition_id', $definitionId)
                                ->where('is_variation_axis', false);
                        });
                    }),
            ])
            ->recordActions([
                ActionGroup::make([
                    ViewAction::make(),
                    EditAction::make()
                        // Both types visible now — EditVariableProduct
                        // exists, so the type guard this ->visible()
                        // used to need (excluding VARIABLE entirely,
                        // back when only EditProduct/SIMPLE existed) is
                        // gone. ->url() below is what actually routes
                        // each type correctly; Filament's own default
                        // action URL (Page::getDefaultActionUrl())
                        // always resolves an EditAction to the 'edit'
                        // page unconditionally, so leaving ->url()
                        // unset here would send a VARIABLE row to
                        // EditProduct and crash it — confirmed against
                        // that real source, not assumed.
                        ->visible(fn (ProductModel $record): bool => static::canEdit($record))
                        ->url(fn (ProductModel $record): string => $record->type === ProductType::SIMPLE->value
                            ? static::getUrl('edit', ['record' => $record])
                            : static::getUrl('edit-variable', ['record' => $record])),
                    static::promoteAction(),
                    static::unpromoteAction(),
                    static::duplicateAction(),
                    // §3.19.8 B's "mirrored as a list row action" — the SAME
                    // factory ViewProduct's header mounts, so the row and the
                    // header cannot drift. It is invisible for every product
                    // that is not ARCHIVED (which is also why it is only ever
                    // reachable through this list's Archived status view), and
                    // without PRODUCT_DELETE.
                    static::deleteProductAction(),
                ]),
            ])
            // THE TOOLBAR: the four status views at the LEFT, and the three bulk
            // actions beside them (D1/D3).
            //
            // WHY THE LEFT IS GUARANTEED, quoting the installed v5.8.1 source
            // rather than assuming: vendor/filament/tables/resources/views/
            // index.blade.php puts the toolbar's actions container FIRST inside
            // the toolbar row —
            //   <div class="fi-ta-header-toolbar">
            //     <div class="fi-ta-actions fi-align-start fi-wrapped">
            //       … @foreach ($toolbarActions as $action) {{ $action }} …
            //     </div>
            //     <div>          ← the search field, the filter trigger, the column manager
            // — and vendor/filament/tables/resources/css/container.css styles it as
            //   & .fi-ta-header-toolbar { @apply flex flex-wrap items-center justify-between …;
            //       & > :nth-child(1) { @apply shrink-0; }
            //       & > :nth-child(2) { @apply ms-auto; } }
            // i.e. the first child (the actions) sits at the start and the second
            // (search + filters) is pushed to the right with `ms-auto`. So
            // toolbarActions() IS the left of the row that carries the search box
            // and the filter button — no fallback to tabs is needed.
            //
            // COEXISTENCE WITH BULK ACTIONS: in v5.8.1 they are the SAME
            // mechanism. HasBulkActions::bulkActions() is deprecated in favour of
            // toolbarActions(), and BulkActionGroup::make() is pushed into the
            // same $toolbarActions array; a BulkAction's own getExtraAttributes()
            // adds x-cloak + x-show="getSelectedRecordsCount()", so the group
            // appears only once rows are selected, while the status buttons (plain
            // Actions — the "non-bulk toolbar action" the same Blade file tests
            // with $hasNonBulkToolbarAction) keep the row itself permanently
            // visible. Selection is enabled automatically: HasBulkActions::
            // isSelectionEnabled() returns true as soon as any flat bulk action is
            // visible, which is why the Archived view (Delete only) still gets
            // checkboxes.
            ->toolbarActions([
                static::statusViewButtons(),
                BulkActionGroup::make([
                    static::bulkArchiveAction(),
                    static::bulkPublishAction(),
                    static::bulkDeleteAction(),
                ]),
                static::massActionsGroup(),
            ])
            // NO ROW LINK ANY MORE — and ->recordUrl(null) is NOT the same
            // as deleting this call, which is why it is written out
            // explicitly rather than removed. Filament v5.8.1's ListRecords
            // installs its OWN default row URL whenever the table carries no
            // CUSTOM one (vendor/filament/filament/src/Resources/Pages/
            // ListRecords.php:161 — `if (! $table->hasCustomRecordUrl())`),
            // resolving it to the first visible 'view'/'edit' action's URL,
            // which on this list is ViewProduct's page. Deleting the call
            // would therefore leave every row — and with it every cell,
            // through the cell wrapper at tables/resources/views/
            // index.blade.php:2337 — a link to View. ->recordUrl(null) sets
            // that flag and resolves to no URL, so no anchor is rendered at
            // all: confirmed against the installed source and by running
            // the list (with the call merely deleted, getRecordUrl()
            // returned /admin/products/{id}; with ->recordUrl(null) it is
            // null, and the cells' own text is selectable again).
            //
            // WHY THE ROW IS NO LONGER A LINK: it made every cell
            // unselectable by dragging — including the SKU and the price,
            // the two values a staff member lifts out of this list. The link
            // now lives on the two cells a click is actually aimed at — the
            // name and the photo — through the ONE recordLinkUrl() above,
            // with the same three destinations (Edit; View for a staff
            // member without edit rights; 'edit-variable' for a VARIABLE
            // product) and the same canEdit() test EditAction's own
            // ->visible() uses, so neither link ever routes a click
            // somewhere the three-dot action group itself would refuse. The
            // action group is unchanged.
            //
            // This supersedes the row-click rule admin-panel-design.md §13.5
            // recorded for this list; §13.5's own justification — Edit is
            // the action a click on a product row overwhelmingly wants — is
            // preserved by pointing the name and the photo straight at it.
            ->recordUrl(null);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('name')
                ->label(__('products.fields.name')),
            TextEntry::make('slug')
                ->label(__('products.fields.slug')),
            TextEntry::make('base_sku')
                ->label(__('products.fields.base_sku')),
            TextEntry::make('status')
                ->label(__('products.fields.status'))
                ->formatStateUsing(fn (string $state): string => __("products.status_options.{$state}")),
            TextEntry::make('catalog_visibility')
                ->label(__('products.fields.catalog_visibility'))
                ->formatStateUsing(fn (string $state): string => __("products.visibility_options.{$state}")),
            TextEntry::make('brand.name')
                ->label(__('products.fields.brand_id')),
            TextEntry::make('season.name')
                ->label(__('products.fields.season_id')),
            // P6e-1: the product's collections (many), only while the switch is ON
            TextEntry::make('collections.name')
                ->label(__('products.fields.collections'))
                ->badge()
                ->visible(fn (): bool => static::collectionsEnabled()),
            TextEntry::make('productGroup.name')
                ->label(__('products.fields.product_group_id')),
            // regular_price/sale_price are now TWO DIMENSIONS OF THE
            // SAME PriceRange, NOT a combined "struck-through +
            // sale" rendering the way the list column's price_display
            // is (see priceRangeHtml()'s own docblock for that
            // distinction) — each reads its own PriceRange accessor and
            // is prefixed independently.
            //
            // regular_price -> lowestRegularPrice(): the minimum regular
            // (pre-discount) dimension across this product's priced,
            // non-archived variations, prefixed with
            // __('products.price_from').' ' whenever
            // hasUniformRegularPrice() is false (i.e. the variations'
            // regular prices genuinely differ). Blank when the product
            // has no priced variation at all.
            //
            // sale_price -> lowestDiscountedFinalQuote()?->final: the
            // minimum FINAL price among quotes that are currently
            // discounted, prefixed the same way when
            // hasUniformDiscountedFinalPrice() is false. BLANK WHEN
            // NOTHING IS DISCOUNTED — this is what keeps the SIMPLE
            // no-sale case identical to today apart from the symbol.
            //
            // ACCEPTED CONSEQUENCE, deliberate, not a bug: this field
            // now shows the effective discounted price, which may come
            // from a percentage-off campaign (PERCENTAGE_OFF_REGULAR)
            // rather than specifically the "Manual Sale" system list —
            // the same "show what the customer actually pays" principle
            // already governing the list column's own price_display, no
            // second, alternative definition kept in parallel.
            //
            // Same COST_VIEW visibility gate as the form's own cost
            // field — confirmed explicitly by the domain owner as a
            // both-surfaces requirement, not form-only.
            TextEntry::make('regular_price')
                ->label(__('products.fields.regular_price'))
                ->getStateUsing(function (ProductModel $record): ?string {
                    $priceRange = app(ProductPriceRangeProvider::class)->forProduct((string) $record->id);
                    $lowestRegular = $priceRange->lowestRegularPrice();

                    if ($lowestRegular === null) {
                        return null;
                    }

                    $formatted = app(PriceDisplayFormatter::class)->format(
                        $lowestRegular->gross()->decimalValue(),
                        $lowestRegular->gross()->currency()
                    );

                    return $priceRange->hasUniformRegularPrice() ? $formatted : __('products.price_from').' '.$formatted;
                }),
            TextEntry::make('sale_price')
                ->label(__('products.fields.sale_price'))
                ->getStateUsing(function (ProductModel $record): ?string {
                    $priceRange = app(ProductPriceRangeProvider::class)->forProduct((string) $record->id);
                    $lowestDiscountedFinal = $priceRange->lowestDiscountedFinalQuote();

                    if ($lowestDiscountedFinal === null) {
                        return null;
                    }

                    $formatted = app(PriceDisplayFormatter::class)->format(
                        $lowestDiscountedFinal->final->gross()->decimalValue(),
                        $lowestDiscountedFinal->final->gross()->currency()
                    );

                    return $priceRange->hasUniformDiscountedFinalPrice() ? $formatted : __('products.price_from').' '.$formatted;
                }),
            TextEntry::make('cost')
                ->label(__('products.fields.cost'))
                ->visible(fn (): bool => static::staffCanForAction(Permission::COST_VIEW))
                ->getStateUsing(fn (ProductModel $record): ?string => app(ProductPricingAndStock::class)->costDisplay(static::universalVariationId($record))),
            TextEntry::make('stock_quantity')
                ->label(__('products.fields.stock_quantity'))
                ->getStateUsing(fn (ProductModel $record): int => app(ProductPricingAndStock::class)->stockQuantity(static::universalVariationId($record))),
            TextEntry::make('created_at')
                ->dateTime(),
        ]);
    }

    /**
     * Shared by infolist()'s four price/stock entries above — the
     * SIMPLE product's one universal Variation, by its own priceableId()
     * (== id(), per that accessor's own docblock). A single, named
     * lookup rather than repeating `$record->variations()->value('id')`
     * four times inline.
     */
    protected static function universalVariationId(ProductModel $record): string
    {
        return (string) $record->variations()->value('id');
    }

    /**
     * Resolves one record's PriceRange for the 'price_display' column,
     * BATCHING THE WHOLE CURRENT PAGE, ONCE, NOT ONE CALL PER ROW when
     * $livewire is a real table-bearing component — two real, confirmed
     * Filament internals make this safe (installed v5.8.1 source):
     * 1. Filament\Tables\Columns\Column::
     *    resolveDefaultClosureDependencyForEvaluationByName():
     *    "'livewire' => [$this->getLivewire()]" — a column closure's
     *    $livewire parameter is injected BY NAME, giving this method the
     *    live table/page component itself, not a per-column value.
     * 2. Filament\Tables\Concerns\HasRecords::getTableRecords():
     *    "if ($this->cachedTableRecords) { return $this->cachedTableRecords; }"
     *    — the page's own records are memoized on FIRST call and simply
     *    returned again on every subsequent one, so calling it here on
     *    every row of the SAME render never re-runs the table's own
     *    query.
     * Combined with ProductPriceRangeProvider's own per-instance
     * memoization (a scoped() binding), the FIRST row to reach this
     * method triggers one real batched resolve for the whole page;
     * every later row on that same page is a pure in-memory cache hit.
     *
     * FALLS BACK TO A SINGLE-PRODUCT RESOLVE when $livewire is not
     * table-bearing (no getTableRecords() method) — keeps this method
     * correct if the column is ever reused OUTSIDE ListProducts (a
     * relation manager, an export) where $livewire would not carry this
     * column's own page. Extracted as its own testable method rather
     * than inlined in the column closure specifically so this fallback
     * branch has a real, direct test independent of Filament's table
     * rendering pipeline.
     */
    public static function priceRangeForRecord(ProductModel $record, mixed $livewire): ?PriceRange
    {
        $isTableBearing = $livewire instanceof HasTable
            || method_exists($livewire, 'getTableRecords');

        if (! $isTableBearing) {
            return app(ProductPriceRangeProvider::class)->forProduct((string) $record->id);
        }

        $productIds = $livewire->getTableRecords()
            ->pluck('id')
            ->map(static fn ($id): string => (string) $id)
            ->all();

        return app(ProductPriceRangeProvider::class)->forProducts($productIds)[(string) $record->id] ?? null;
    }

    /**
     * The table's own price-range display — a thin delegate, since
     * Prompt D's D6, to App\Services\ProductPriceDisplay::rangeHtml(),
     * which is now where the rule itself lives (the admin table and the
     * sandbox storefront must render a price through ONE implementation,
     * not two that have to be kept in sync by hand).
     *
     * KEPT AS A PUBLIC STATIC METHOD rather than switching every call
     * site to the service directly: the 'price_display' column's own
     * ->getStateUsing() closure below and the pre-existing admin tests
     * that call ProductResource::priceRangeHtml($range) directly
     * (tests/Feature/ProductResourcePriceColumnTest.php — deliberately
     * left untouched by D6, as the requirement states) both go through
     * here, so the extraction is provably behaviour-preserving.
     *
     * The rule itself, unchanged and documented in full on the service:
     * backed by EasyCo\Pricing\PriceRange, resolved for the whole page in
     * one batch via App\Services\ProductPriceRangeProvider (see the
     * 'price_display' column's own ->getStateUsing() closure) — the same
     * resolver-backed range both a VARIABLE and a SIMPLE product render
     * through identically, no special-cased column.
     *
     * DISPLAY RULES (D1), exact — still exactly these, no more:
     * - an empty range (nothing resolvable) → '—';
     * - otherwise render $priceRange->lowestFinalQuote(): the plain
     *   amount, or struck-through regular + final when that same quote
     *   isDiscounted();
     * - prefixed with __('products.price_from').' ' whenever
     *   hasUniformFinalPrice() is false — i.e. this product's
     *   variations do NOT all currently resolve to the same final
     *   price, so the rendered amount is only a "starting from" figure,
     *   not necessarily what every variation costs.
     * - no min-max range, no "Sale!" badge, no extra colouring — all
     *   explicitly deferred (see admin-panel-design.md's own §13.x
     *   entry for this pass).
     *
     * Every amount is escaped (e()) inside the service, exactly like the
     * old priceDisplayHtml() did — ->html() on the column means this
     * string is rendered unescaped by Filament, so anything interpolated
     * into it must already be safe.
     */
    public static function priceRangeHtml(?PriceRange $priceRange): string
    {
        return app(ProductPriceDisplay::class)->rangeHtml($priceRange);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProducts::route('/'),
            'create' => CreateProduct::route('/create'),
            // Positioned before 'view' for the same reason 'create'
            // already is: 'view' is registered as the wildcard
            // '/{record}', and Laravel's router matches routes in
            // registration order — a static '/create-variable' segment
            // registered AFTER '/{record}' would never be reached
            // (it would match '/{record}' first, with record =
            // "create-variable").
            'create-variable' => CreateVariableProduct::route('/create-variable'),
            'view' => ViewProduct::route('/{record}'),
            'edit' => EditProduct::route('/{record}/edit'),
            // Registered AFTER the 'view' wildcard, unlike
            // 'create-variable' above — safe here (and for 'edit'/
            // 'activity-log' too) because Laravel's router matches on
            // full segment count, not just registration order: '/
            // {record}' only matches a ONE-segment path, so it can
            // never swallow a TWO-segment path like
            // '/{record}/edit-variable' regardless of which is
            // registered first. Only a route that is itself a bare,
            // single dynamic/static segment (like '/create-variable')
            // risks being shadowed by '/{record}'.
            'edit-variable' => EditVariableProduct::route('/{record}/edit-variable'),
            'activity-log' => ProductActivityLog::route('/{record}/activity-log'),
        ];
    }

    /**
     * "Duplicate" — admin-panel-design.md §13.2, extended to VARIABLE
     * per product-duplication-and-templates-note.md (DuplicateProduct's
     * own docblock has the full reasoning: a VARIABLE duplicate always
     * gets zero declared axes/variations, by permanent domain-owner
     * decision, not a temporary limitation). Gated by createPermission(),
     * not editPermission() — duplicating is really "creating with
     * prefilled values," the same permission a plain Create already
     * requires. On success, redirects straight into the new product's
     * real Edit page (§13.2: "not a prefilled Create form awaiting a
     * first save") — a VARIABLE duplicate lands on EditVariableProduct's
     * own first ("General") tab, exactly like landing on this page any
     * other way: no ?tab= query param is passed, since Tabs::getActiveTab()
     * already falls back to the first declared tab when the query string
     * carries none (confirmed against the installed source). $livewire is
     * a real, named-parameter-injectable closure argument on
     * Filament\Actions\Action (confirmed against the installed source),
     * giving access to Livewire's own redirect().
     */
    public static function duplicateAction(): Action
    {
        return Action::make('duplicate')
            ->label(__('products.duplicate_action'))
            ->icon('heroicon-o-document-duplicate')
            ->visible(fn (): bool => static::canCreate())
            ->action(function (ProductModel $record, $livewire): void {
                $duplicate = app(DuplicateProduct::class)->duplicate((string) $record->id);

                $editPage = $duplicate->type() === ProductType::SIMPLE ? 'edit' : 'edit-variable';

                $livewire->redirect(static::getUrl($editPage, ['record' => $duplicate->id()]));
            });
    }

    /**
     * "Избутай напред" ("Move to front") — the product timeline
     * promotion row action, App\Services\ProductTimelinePromoter's real
     * admin-panel entry point. $at is `new DateTimeImmutable()`, called
     * HERE at the outermost Livewire-action edge (never inside the
     * service — see that class's own "explicit required parameter,
     * never internal now()" docblock).
     *
     * ->icon('heroicon-o-bars-arrow-up') reads as "move up/promote" —
     * deliberately not an upload icon (heroicon-o-arrow-up-tray, easy
     * to reach for by mistake, means something completely different).
     *
     * Gated by the SAME permission as EditAction (canEdit(), not a new
     * dedicated permission) and hidden for an ARCHIVED product — an
     * archived product is never shown in any merchant-facing timeline,
     * so the action would be meaningless there; this is the real UX
     * guard, ProductTimelinePromoter::promote()'s own
     * CannotPromoteArchivedProductException is the defense-in-depth
     * behind it, same "never trust the button's own visibility alone"
     * posture already established elsewhere in this Resource
     * (historyAction()'s own docblock).
     */
    public static function promoteAction(): Action
    {
        return Action::make('promote')
            ->label(__('products.actions.promote'))
            ->icon('heroicon-o-bars-arrow-up')
            ->requiresConfirmation()
            ->modalHeading(__('products.actions.promote_confirm_heading'))
            ->modalDescription(fn (ProductModel $record): string => __('products.actions.promote_confirm_description', ['name' => $record->name]))
            ->modalSubmitActionLabel(__('products.actions.promote_confirm_submit'))
            ->modalCancelActionLabel(__('products.actions.promote_confirm_cancel'))
            ->visible(fn (ProductModel $record): bool => static::canEdit($record) && $record->status !== ProductStatus::ARCHIVED->value)
            ->action(function (ProductModel $record): void {
                app(ProductTimelinePromoter::class)->promote((string) $record->id, new DateTimeImmutable());

                Notification::make()
                    ->title(__('products.actions.promote_done'))
                    ->success()
                    ->send();
            });
    }

    /**
     * "Undo move to front" — the counterpart of promoteAction() above.
     * Visible only when the row is ACTUALLY promoted
     * ($record->timeline_at > $record->created_at, the exact same
     * strict comparison Product::isPromoted() itself uses — read
     * directly off the already-loaded table row's own cast Carbon
     * columns, not a fresh domain reload per row) — an un-promoted
     * product has nothing for this action to undo.
     */
    public static function unpromoteAction(): Action
    {
        return Action::make('unpromote')
            ->label(__('products.actions.unpromote'))
            ->icon('heroicon-o-bars-arrow-down')
            ->requiresConfirmation()
            ->modalHeading(__('products.actions.unpromote_confirm_heading'))
            ->modalDescription(fn (ProductModel $record): string => __('products.actions.unpromote_confirm_description', ['name' => $record->name]))
            ->modalSubmitActionLabel(__('products.actions.unpromote_confirm_submit'))
            ->modalCancelActionLabel(__('products.actions.unpromote_confirm_cancel'))
            ->visible(fn (ProductModel $record): bool => static::canEdit($record)
                && $record->status !== ProductStatus::ARCHIVED->value
                && $record->timeline_at->gt($record->created_at))
            ->action(function (ProductModel $record): void {
                app(ProductTimelinePromoter::class)->unpromote((string) $record->id);

                Notification::make()
                    ->title(__('products.actions.unpromote_done'))
                    ->success()
                    ->send();
            });
    }

    /**
     * «Виж в магазина» (ML-3 §4): an icon button beside the page title of EditProduct, EditVariableProduct and ViewProduct that opens the product's storefront page in a NEW tab. ONE factory,
     * three mounts, so the pages cannot drift. It reads the SAVED record (`$record`, never the form's unsaved state), so after «Запази» the header answers for what is stored. Enabled only when
     * StorefrontVisibility::isProductReachable() says the page opens; otherwise it is disabled and the tooltip says why (draft, archived). A HIDDEN product's page opens by its link (VAL-4a.3):
     * the button stays enabled and its tooltip, like the page's subheading (hiddenLinkHint()), says the product is not shown in the store. Stock is
     * deliberately NOT a reason: "in stock" is a fact about a shown product, never part of visibility (StorefrontVisibility's own docblock). Nothing in the storefront changes.
     */
    public static function viewInStoreAction(): Action
    {
        return Action::make('view_in_store')
            ->label(__('products.view_in_store.label'))
            ->icon('heroicon-o-arrow-top-right-on-square')
            ->iconButton()
            ->color('gray')
            ->tooltip(fn (ProductModel $record): string => static::storeVisibilityReason($saved = static::savedProduct($record))
                ?? (static::isHiddenButReachable($saved) ? __('products.view_in_store.hidden_link') : __('products.view_in_store.label')))
            ->extraAttributes(['aria-label' => __('products.view_in_store.label'), 'rel' => 'noopener'])
            ->disabled(fn (ProductModel $record): bool => static::storeVisibilityReason(static::savedProduct($record)) !== null)
            ->url(fn (ProductModel $record): ?string => static::storeVisibilityReason($saved = static::savedProduct($record)) === null ? route('storefront.product', ['slug' => $saved->slug]) : null, shouldOpenInNewTab: true);
    }

    /** The product as it is STORED right now (the page's own model may predate a save, and never carries unsaved form values). */
    private static function savedProduct(ProductModel $record): ProductModel
    {
        return ProductModel::query()->withTrashed()->find($record->getKey()) ?? $record;
    }

    /** VAL-4a.3: a saved HIDDEN product whose page opens by its link: the hint and the link, for the subheading of the edit pages; null for every other product. */
    public static function hiddenLinkHint(ProductModel $record): ?\Illuminate\Support\HtmlString
    {
        $saved = static::savedProduct($record);

        if (! static::isHiddenButReachable($saved)) {
            return null;
        }

        $url = e(route('storefront.product', ['slug' => $saved->slug]));

        return new \Illuminate\Support\HtmlString(e(__('products.view_in_store.hidden_link')).' · <a href="'.$url.'" target="_blank" rel="noopener" style="text-decoration: underline; word-break: break-all;">'.$url.'</a>');
    }

    private static function isHiddenButReachable(ProductModel $product): bool
    {
        $visibility = app(\App\Storefront\Visibility\StorefrontVisibility::class);

        return $visibility->isProductReachable($product) && ! $visibility->isProductListed($product);
    }

    /** Why this (saved) product's storefront page does not open, as a sentence; null when it opens. */
    public static function storeVisibilityReason(ProductModel $record): ?string
    {
        if (app(\App\Storefront\Visibility\StorefrontVisibility::class)->isProductReachable($record)) {
            return null;
        }

        $why = match (true) {
            $record->status === ProductStatus::DRAFT->value => __('products.view_in_store.draft'),
            $record->status === ProductStatus::ARCHIVED->value => __('products.view_in_store.archived'),
            default => null,
        };

        return __('products.view_in_store.not_shown').($why === null ? '' : ': '.$why);
    }
    /**
     * "History" — links to ProductActivityLog, a real page navigation
     * (->url(), not ->action()) mirroring the "products" count column's
     * own ->url(fn (...$record...) => static::getUrl(...)) pattern used
     * throughout the other Resources' drill-down links. Gated by
     * viewPermission()/PRODUCT_VIEW (browsing history is a read
     * operation, same as this Resource's own canView(), not
     * canEdit()/createPermission() like duplicateAction() above) AND
     * COST_VIEW — a real gap closed by this check: the activity log
     * records every changed field, cost included, so a staff member
     * without COST_VIEW could read past cost values through History even
     * though the live Cost field is correctly hidden from them
     * everywhere else (priceStockTabComponents()'s own COST_VIEW gate).
     * ProductActivityLog::mount() re-checks the same combined condition
     * server-side — this ->visible() alone is a UX aid, not the real
     * enforcement, same "never trust nav/action visibility alone"
     * posture as ActivityLogJournal's own isAccessible().
     */
    public static function historyAction(): Action
    {
        return Action::make('history')
            ->label(__('products.activity_log.history_button'))
            ->icon('heroicon-o-clock')
            ->visible(fn (ProductModel $record): bool => static::canView($record) && static::staffHasPermission(Permission::COST_VIEW))
            ->url(fn (ProductModel $record): string => static::getUrl('activity-log', ['record' => $record]));
    }

    /**
     * "Delete product permanently" — catalog-domain-design.md §3.19.8 B, the
     * ARCHIVED-product half of the delete UX. ONE factory, TWO mounts:
     * ViewProduct's header and this Resource's own list row action, so the
     * two cannot drift in wording, gating or behaviour (the same "row action
     * on the list, header action on View" pattern duplicateAction() uses).
     *
     * VISIBLE ONLY WITH PRODUCT_DELETE AND ONLY FOR AN ARCHIVED PRODUCT
     * (G-D3) — visible, not disabled: §3.19.8 B avoids a dead control, and the
     * non-archived case is offered archiveFirstAction() below instead.
     * Visibility is a UX aid and never the enforcement: deleteProductRecord()
     * re-checks BOTH facts server-side, and CatalogDeletion::deleteProduct()
     * re-checks the ARCHIVED gate once more on a locking read inside its own
     * transaction (§3.19.5).
     *
     * THE RECORD IS THE ACTION'S OWN RECORD, THROUGHOUT. There is no parameter
     * anywhere a product id could be injected into — the modal's content, its
     * confirmation fields, its submit-button state and the delete all read
     * `$record`, which Filament resolves from the page's own route-bound record
     * or from the table row. No page here defines a public Livewire method that
     * takes a product id, so a crafted request has nothing to point at another
     * product.
     *
     * The three modal closures share one memoized impact per action instance
     * (see below) — the read-only half of the same fact the delete re-checks,
     * never a substitute for it.
     */
    public static function deleteProductAction(): Action
    {
        /**
         * Per-ACTION-INSTANCE memo, deliberately NOT a static: the modal's
         * content, its confirmation fields and its submit-button state each
         * need the same read-only impact, and
         * CatalogDeletion::impactForProduct() is a dozen indexed reads. The
         * Action object is rebuilt on every request, so this cache lives
         * exactly as long as the render that uses it — it can never hand a
         * later request a stale verdict for a product that has since been
         * deleted or un-archived, and it never mixes two products up.
         *
         * @var array<string, ProductDeletionImpact>
         */
        $impacts = [];

        $impactFor = static function (ProductModel $record) use (&$impacts): ProductDeletionImpact {
            $productId = (string) $record->id;

            return $impacts[$productId] ??= app(CatalogDeletion::class)->impactForProduct($productId);
        };

        return Action::make('delete_product')
            ->label(__('products.deletion.product_button_label'))
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->visible(fn (ProductModel $record): bool => static::staffHasPermission(Permission::PRODUCT_DELETE)
                && $record->status === ProductStatus::ARCHIVED->value)
            ->modalHeading(__('products.deletion.product_confirm_heading'))
            ->modalSubmitActionLabel(__('products.deletion.product_confirm_submit'))
            ->modalCancelActionLabel(__('products.deletion.confirm_cancel'))
            ->modalContent(fn (ProductModel $record): View => static::productDeletionImpactView($impactFor($record)))
            // §3.19.8 B, both halves: when the impact refuses, the modal has
            // NO submit button at all — the refusal is shown instead, and
            // asking for a confirmation the action will never use would be
            // indistinguishable from a working control.
            ->modalSubmitAction(fn (ProductModel $record, Action $action): Action|false => $impactFor($record)->isDeletable() ? $action : false)
            ->schema(fn (ProductModel $record): array => static::productDeletionConfirmationFields($impactFor($record)))
            ->action(function (ProductModel $record, array $data, $livewire) use ($impactFor): void {
                static::deleteProductRecord($record, $data, $impactFor, $livewire);
            });
    }

    /**
     * The non-archived half of §3.19.8 B's header slot: the two-step rule
     * (G-D3) said in one line, with a real way to take the first step.
     *
     * WHY THIS IS NOT "THE EXISTING ARCHIVE ACTION" — a reported deviation
     * from §3.19.8 B's own wording: this admin panel has no standalone archive
     * action on ViewProduct. Archiving happens by setting the product's Status
     * to Archived on its Edit page (EditProduct::handleRecordUpdate(), which
     * also runs ArchiveProductMediaCleaner and logs the change), and this
     * Resource's own docblock says as much ("archive() is the real 'remove from
     * active use' operation"). Adding a second archive code path here would
     * duplicate that whole flow, so this offers the existing one: a modal that
     * states the rule, and a button that opens the correct Edit page for the
     * product's type.
     *
     * Same visibility posture as deleteProductAction(): PRODUCT_DELETE only —
     * a staff member who may not delete has nothing to be told about the
     * two-step rule.
     */
    public static function archiveFirstAction(): Action
    {
        return Action::make('archive_first')
            ->label(__('products.deletion.archive_first_button'))
            ->icon('heroicon-o-archive-box')
            ->color('gray')
            ->visible(fn (ProductModel $record): bool => static::staffHasPermission(Permission::PRODUCT_DELETE)
                && $record->status !== ProductStatus::ARCHIVED->value)
            ->requiresConfirmation()
            ->modalHeading(__('products.deletion.archive_first_heading'))
            ->modalDescription(fn (ProductModel $record): string => __('products.deletion.archive_first_description', ['name' => $record->name]))
            ->modalSubmitActionLabel(__('products.deletion.archive_first_submit'))
            ->modalCancelActionLabel(__('products.deletion.confirm_cancel'))
            ->action(function (ProductModel $record, $livewire): void {
                $editPage = $record->type === ProductType::SIMPLE->value ? 'edit' : 'edit-variable';

                $livewire->redirect(static::getUrl($editPage, ['record' => $record]));
            });
    }

    /** The modal BODY for the product delete — see the view itself for why modalContent() and not modalDescription(). */
    private static function productDeletionImpactView(ProductDeletionImpact $impact): View
    {
        $variationLabels = [];
        foreach ($impact->variations as $variation) {
            $variationLabels[$variation->variationId] = implode(', ', array_map(
                static fn (array $attribute): string => $attribute['name'].': '.$attribute['value'],
                $variation->attributes,
            ));
        }

        return view('filament.product-resource.product-deletion-impact', [
            'impact' => $impact,
            // Already localised — the view never builds a merchant-facing
            // sentence of its own (see ProductDeletionRefusalMessage).
            'refusalMessage' => $impact->refusal !== null
                ? ProductDeletionRefusalMessage::for($impact->refusal)
                : null,
            'variationLabels' => $variationLabels,
            'openCartLines' => $impact->cartLineCount - $impact->convertedCartLineCount,
        ]);
    }

    /** @return array<int, Component> */
    private static function productDeletionConfirmationFields(ProductDeletionImpact $impact): array
    {
        // Nothing to confirm when the delete is already refused: that modal
        // has no submit button at all, so asking for a confirmation it will
        // never use would be indistinguishable from a working control.
        if (! $impact->isDeletable()) {
            return [];
        }

        return [
            Checkbox::make('understand_permanent')
                ->label(__('products.deletion.product_field_confirm_label'))
                ->accepted()
                ->required(),
            TextInput::make('base_sku_confirmation')
                ->label(__('products.deletion.product_field_base_sku_label', ['base_sku' => $impact->baseSku]))
                ->required()
                // EXACT match, as a closure that RETURNS a rule — see
                // EditVariableProduct::deletionConfirmationFields()'s own
                // comment for why a bare rule closure would be evaluated by
                // Filament's own injector first, and why Laravel's "in:…"
                // cannot express this (a SKU may contain a comma).
                ->rule(fn (): \Closure => static function (string $attribute, mixed $value, \Closure $fail) use ($impact): void {
                    if ((string) $value !== $impact->baseSku) {
                        $fail(__('products.deletion.product_field_base_sku_mismatch'));
                    }
                }),
        ];
    }

    /**
     * The server-side half of §3.19.8 B — every gate re-checked here, never
     * "the modal only let them through": a Livewire call can carry any $data
     * it likes, and the record can have changed since the modal was rendered.
     *
     * ORDER: permission (PRODUCT_DELETE), then the impact's own verdict (which
     * includes the ARCHIVED gate and every variation's history/stock), then
     * BOTH confirmations, and only then the call. Each failure is a
     * notification with the reason, never a silent no-op.
     *
     * CatalogDeletion::deleteProduct() re-checks all of it again inside its
     * locking transaction, so a sale line or an un-archive landing between the
     * impact read and the delete is refused there and surfaces through the
     * same localised message (ProductDeletionRefusalMessage).
     *
     * @param array<string, mixed> $data
     * @param \Closure(ProductModel): ProductDeletionImpact $impactFor
     */
    private static function deleteProductRecord(ProductModel $record, array $data, \Closure $impactFor, $livewire): void
    {
        if (! static::staffHasPermission(Permission::PRODUCT_DELETE)) {
            Notification::make()
                ->title(__('products.deletion.product_notification_unauthorized'))
                ->danger()
                ->send();

            return;
        }

        $impact = $impactFor($record);

        if (! $impact->isDeletable()) {
            Notification::make()
                ->title(ProductDeletionRefusalMessage::for($impact->refusal))
                ->danger()
                ->send();

            return;
        }

        if (! static::productDeletionIsConfirmed($impact, $data)) {
            Notification::make()
                ->title(__('products.deletion.product_notification_not_confirmed'))
                ->danger()
                ->send();

            return;
        }

        try {
            app(CatalogDeletion::class)->deleteProduct($impact->productId);
        } catch (ProductNotDeletableException $e) {
            // Reachable through a stale modal: a sale line or an un-archive
            // landed after the impact was read. The reason is a fact, the
            // sentence is the merchant's own locale.
            Notification::make()
                ->title(ProductDeletionRefusalMessage::for($e))
                ->danger()
                ->send();

            return;
        } catch (\InvalidArgumentException $e) {
            // Stale page: another staff member already deleted it.
            Notification::make()->title($e->getMessage())->danger()->send();

            return;
        }

        Notification::make()
            ->title(__('products.deletion.product_notification_success', ['name' => $impact->productName]))
            ->success()
            ->send();

        // §3.19.8 B: back to the list — the record no longer exists, so its
        // own view page cannot be re-rendered.
        $livewire->redirect(static::getUrl('index'));
    }

    /**
     * Both confirmations, re-checked — never "the modal only let them
     * through": a Livewire call can carry any $data it likes.
     *
     * @param array<string, mixed> $confirmation
     */
    private static function productDeletionIsConfirmed(ProductDeletionImpact $impact, array $confirmation): bool
    {
        return filter_var($confirmation['understand_permanent'] ?? false, FILTER_VALIDATE_BOOLEAN)
            && (string) ($confirmation['base_sku_confirmation'] ?? '') === $impact->baseSku;
    }

    /**
     * Shared by Create/EditProduct — resolves the real domain
     * AttributeDefinition (and, for SELECT, the real AttributeValue)
     * from a submitted form value and calls
     * Product::setDescriptiveAttribute(). Fail-loud throughout: the
     * form only ever offers real ids as options, so a missing id at
     * this point is a genuine bug, not something to silently skip.
     */
    public static function applyDescriptiveAttribute(Product $product, AttributeDefinitionModel $definitionModel, mixed $rawValue): void
    {
        $definition = static::toDomainAttributeDefinition($definitionModel);
        $type = AttributeType::from($definitionModel->type);

        if ($type === AttributeType::SELECT) {
            $valueModel = AttributeValueModel::findOrFail($rawValue);
            $product->setDescriptiveAttribute($definition, new AttributeValue(
                id: (string) $valueModel->id,
                attributeDefinitionId: (string) $valueModel->attribute_definition_id,
                value: $valueModel->value,
                sortOrder: $valueModel->sort_order,
            ));

            return;
        }

        if ($type === AttributeType::BOOLEAN) {
            $product->setDescriptiveAttribute($definition, $rawValue ? '1' : '0');

            return;
        }

        $product->setDescriptiveAttribute($definition, (string) $rawValue);
    }

    public static function toDomainAttributeDefinition(AttributeDefinitionModel $model): AttributeDefinition
    {
        return new AttributeDefinition(
            id: (string) $model->id,
            code: $model->code,
            name: $model->name,
            type: AttributeType::from($model->type),
        );
    }

    /**
     * The single call site resolving a submitted "descriptive_attributes"
     * form value back to a comparable, normalized value for the
     * Create/Edit diff logic — a SELECT's normalized form is the
     * AttributeValue id string; every other type is its own string
     * (BOOLEAN as '1'/'0', matching Product::setDescriptiveAttribute()'s
     * own established convention — see ProductDescriptiveAttributeTest).
     * Returns null for "nothing meaningfully submitted" (blank
     * TEXT/NUMBER, no SELECT choice) — BOOLEAN is never null, since an
     * unchecked Toggle is itself a meaningful "No", not "unset".
     */
    public static function normalizeSubmittedDescriptiveValue(AttributeDefinitionModel $definitionModel, mixed $rawValue): ?string
    {
        $type = AttributeType::from($definitionModel->type);

        if ($type === AttributeType::BOOLEAN) {
            return $rawValue ? '1' : '0';
        }

        if (! filled($rawValue)) {
            return null;
        }

        return (string) $rawValue;
    }

    /**
     * The inverse of applyDescriptiveAttribute() — normalizes a
     * Product's CURRENT descriptive-attribute value (as returned by
     * descriptiveAttributes(), string|AttributeValue) to the same
     * comparable shape normalizeSubmittedDescriptiveValue() produces,
     * so Edit's diff logic can compare old vs new directly.
     */
    public static function normalizeCurrentDescriptiveValue(string|AttributeValue|null $value): ?string
    {
        if ($value instanceof AttributeValue) {
            return (string) $value->id();
        }

        return $value;
    }

    /**
     * Creates a real MediaAsset for an already-stored file path — mirrors
     * BrandResource::createLogoMediaAsset()'s exact sequence
     * (MediaAsset::create() -> MediaAssetRepository::save() ->
     * ProcessMediaAssetJob::dispatch()), reused here per uploaded
     * photo/video instead of once for a single logo.
     *
     * $type defaults to IMAGE (every existing photo call site is
     * unaffected). Dispatch is gated to IMAGE only — mirrors
     * MediaController::store()'s identical guard exactly
     * (media-domain-design.md §3.6): VIDEO/SOCIAL_VIDEO have no
     * processing pipeline at all (§4), and ProcessMediaAssetJob's own
     * markProcessing() unconditionally rejects them
     * (InvalidMediaStateTransitionException, uncaught by the job) — a
     * dispatch for video would crash a queue worker, not merely waste
     * one.
     */
    public static function createMediaAsset(string $storedPath, MediaType $type = MediaType::IMAGE): MediaAsset
    {
        $disk = config('services.media.default_disk', 'public');

        $asset = MediaAsset::create($type, $disk, $storedPath);
        app(MediaAssetRepository::class)->save($asset);

        if ($type === MediaType::IMAGE) {
            ProcessMediaAssetJob::dispatch($asset->id());
        }

        return $asset;
    }

    /**
     * Extracted from CreateVariableProduct::buildVariationAxes() — the
     * raw-input-to-VariationAxis[] construction loop, now shared
     * verbatim between CreateVariableProduct (declareAxes()/
     * generateVariationPreview()) and EditVariableProduct's own Axes
     * tab write path, so there is exactly one copy of this loop in the
     * codebase, not two drifting independently. Throws
     * InvalidVariationAxisException uncaught by design — every caller
     * is responsible for its own Notification+Halt handling, since the
     * two pages catch it differently (see each page's own call site).
     *
     * @param array<int, array{attribute_definition_id?: mixed, value_ids?: array<int, mixed>}> $axesInput
     * @return VariationAxis[]
     */
    public static function buildVariationAxesFromInput(array $axesInput): array
    {
        $axes = [];

        foreach ($axesInput as $axisInput) {
            $attributeDefinitionId = (string) ($axisInput['attribute_definition_id'] ?? '');

            $definition = app(AttributeDefinitionRepository::class)->findById($attributeDefinitionId);
            $values = array_map(
                fn ($valueId) => app(AttributeValueRepository::class)->findById((string) $valueId),
                $axisInput['value_ids'] ?? []
            );

            $axes[] = new VariationAxis($definition, $values);
        }

        return $axes;
    }

    /**
     * The real "create one STANDARD variation" core shared by
     * CreateVariableProduct::addStandardVariations() and
     * EditVariableProduct's own "Add variation" write path — both
     * pages need the exact same addStandardVariation() +
     * 'catalog.variation.barcode' Hook wrapping + optional activate()
     * sequence; this is that one shared core.
     *
     * Uniqueness/validity exceptions (InvalidVariationAxisException,
     * DuplicateVariationCombinationException — both real,
     * uncaught-by-design here) are NOT caught in this method: each
     * caller wraps its own call in its own Notification+Halt, because
     * the two pages catch a genuinely different exception set —
     * CreateVariableProduct's own combinations already came from
     * generateVariationPreview()'s own upfront validation, so only a
     * duplicate is realistically reachable there; EditVariableProduct's
     * own combination is built directly from per-axis Select input, so
     * it catches more broadly (see that page's own call site).
     *
     * @param array<int|string, int|string> $combination
     */
    public static function writeStandardVariation(Product $product, array $combination, string $sku, mixed $barcodeInput, bool $activate, mixed $shippingClassId = null): Variation
    {
        $variation = $product->addStandardVariation($combination, $sku);

        // The class chosen on the new row (shipping stage 5e), set on the variation before the product is saved: a
        // creation, so it is covered by the product's own save and needs no separate assignment. A class that
        // vanished meanwhile is a ShippingClassNotFoundException the page turns into a notice and a rollback.
        if (is_scalar($shippingClassId) && (string) $shippingClassId !== '') {
            $class = app(ShippingClassRepository::class)->findById((string) $shippingClassId) ?? throw new ShippingClassNotFoundException();
            $variation->setShippingClass($class->code());
        }

        $barcode = Hook::apply('catalog.variation.barcode', filled($barcodeInput) ? $barcodeInput : '', $variation);
        if ($barcode !== '') {
            $variation->setBarcode($barcode);
        }

        if ($activate) {
            $variation->activate();
        }

        return $variation;
    }

    /**
     * How many products one BULK STATUS run may touch (D7) — and why the number
     * exists at all: every product is its own transaction (D5), each one loads
     * its own aggregate, saves it and (for archiving) walks its media rows, so a
     * run's cost is LINEAR in the selection while it holds writes the whole time.
     * 500 keeps the worst case to a few seconds; a merchant with more than that
     * to archive is doing a migration, not an admin action.
     */
    public const BULK_STATUS_LIMIT = 500;

    /**
     * How many products one BULK DELETE run may touch (D7) — deliberately the
     * smaller number, because deleting is irreversible and each product's own
     * transaction takes a row lock, a stock lock and a history read
     * (CatalogDeletion::deleteProduct()) — and because the modal has to render one
     * impact per selected product BEFORE anything happens (D6), which is a dozen
     * reads each. 50 bounds both.
     */
    public const BULK_DELETE_LIMIT = 50;

    /**
     * The four status views, as ONE button group at the left of the table toolbar
     * (D1).
     *
     * ->buttonGroup() IS WHAT MAKES THEM BUTTONS: ActionGroup::isButtonGroup()
     * switches each child's default view from GROUPED_VIEW (a row inside a
     * dropdown) to BUTTON_VIEW (an inline button) — confirmed against the
     * installed v5.8.1 ActionGroup source, line ~243 — so this renders as the
     * group of four side-by-side buttons the requirement asks for rather than a
     * "Status" dropdown.
     *
     * THE CURRENT ONE IS VISIBLY HIGHLIGHTED by colour alone (primary vs gray):
     * NOT disabled, because a disabled current view looks like an unavailable
     * control and the same state is already unmistakable from the highlighted
     * button plus the rows themselves.
     */
    public static function statusViewButtons(): ActionGroup
    {
        return ActionGroup::make(array_map(
            static fn (string $view): Action => static::statusViewButton($view),
            self::STATUS_VIEWS,
        ))->buttonGroup();
    }

    /**
     * One status view button — a plain (non-bulk) toolbar Action, which is what
     * keeps the toolbar row permanently visible (see the Blade comment in table()).
     */
    private static function statusViewButton(string $view): Action
    {
        return Action::make("status_view_{$view}")
            ->label(__("products.status_views.{$view}"))
            ->color(fn ($livewire): string => static::statusViewFrom($livewire) === $view ? 'primary' : 'gray')
            ->action(function ($livewire) use ($view): void {
                // The page's own #[Url] property: the view is the ONLY piece of
                // state these buttons have, and it lives in the URL query string
                // so a reload or a back-navigation returns to it (D1).
                $livewire->statusView = $view;

                // D1: switching CLEARS the row selection. A selection made in one
                // view must never be carried into a bulk action mounted under a
                // different one — the actions' own visibility differs per view, so
                // "the same rows stayed selected" is not even well defined across a
                // switch.
                static::clearTableSelection($livewire);

                // AND IT RESETS THE PAGE, because pagination is the OTHER piece of
                // view-scoped state: switching from a wide view on page 2 to a
                // narrower one left the table EMPTY — the narrower view simply has
                // no page 2 — and the stale page is visible to the merchant, since
                // Livewire binds it to the URL query string as `?page=2`
                // (SupportPagination/HandlesPagination.php:10-16).
                //
                // WHY IT HAS TO BE SAID HERE: the view reaches the query through
                // the table's own modifyQueryUsing() (see table()), which is NOT a
                // filter — so Filament never runs the `resetPage()` that ends its
                // own filter-change handling
                // (vendor/filament/tables/src/Concerns/HasFilters.php:75). Every
                // other narrowing control on this list already resets the page:
                // filters (HasFilters.php:75), the search box
                // (CanSearchRecords.php:37), the sort (CanSortRecords.php:63) and
                // the per-page select (CanPaginateRecords.php:26). The status view
                // was the ONE control that did not, which is the whole bug.
                //
                // NOT AN `updatedStatusView()` HOOK ON THE PAGE, deliberately:
                // Livewire dispatches its property hooks from
                // HandleComponents::updateProperty() — the browser-to-server path
                // (vendor/livewire/livewire/src/Mechanisms/HandleComponents/
                // HandleComponents.php:442, `trigger('update', …)`) — while these
                // buttons write the property SERVER-SIDE, so such a hook would
                // never fire on a click, the one way a view is switched.
                //
                // resetPage() IS FILAMENT'S OWN (InteractsWithTable.php:262), and
                // it resolves the TABLE's own page name rather than the literal
                // 'page', so this stays right if the list ever carries more than
                // one table.
                $livewire->resetPage();
            });
    }

    /**
     * Clears the table's row selection SERVER-SIDE, then tells the browser to
     * untick the boxes.
     *
     * WHY BOTH, quoting the installed v5.8.1 source: Filament's own
     * HasBulkActions::deselectAllTableRecords() ONLY dispatches the
     * 'deselectAllTableRecords' browser event — the JS handler
     * (vendor/filament/tables/resources/js/components/table.js, "$wire.$on(
     * 'deselectAllTableRecords', () => this.deselectAllRecords())") is what empties
     * the Alpine checkbox Set — so on its own it leaves $selectedTableRecords and
     * the "select all except…" tracking untouched in the component's own state.
     * Clearing them here as well is what makes "the selection does not survive a
     * view switch or a completed bulk run" true on the SERVER rather than merely in
     * the browser: whatever the client sends, a stale selection cannot be replayed
     * into an action mounted under another view.
     */
    private static function clearTableSelection(mixed $livewire): void
    {
        $livewire->selectedTableRecords = [];
        $livewire->deselectedTableRecords = [];
        $livewire->isTrackingDeselectedTableRecords = false;

        $livewire->deselectAllTableRecords();
    }

    // ================================================================== P6d: «Масови действия»

    /**
     * P6d: the ONE menu «Масови действия»: categories (add / remove), tags (add / remove), the season, the article group and the reset of the manual promo prices, on the filtered or hand-picked products. The
     * actions are hidden by their Catalog switch and their permission, but that is only a UI affordance: ProductMassEditor and runMassEdit() re-check everything on the server.
     */
    public static function massActionsGroup(): BulkActionGroup
    {
        return BulkActionGroup::make([
            static::massAction(ProductMassEditor::ADD_CATEGORY, 'heroicon-o-folder-plus', fn (): array => CategoryResource::hierarchicalOptions(), null),
            static::massAction(ProductMassEditor::REMOVE_CATEGORY, 'heroicon-o-folder-minus', fn (): array => CategoryResource::hierarchicalOptions(), null),
            static::massAction(ProductMassEditor::ADD_TAG, 'heroicon-o-tag', fn (): array => TagModel::pluck('name', 'id')->all(), fn (): bool => static::tagsFieldEnabled()),
            static::massAction(ProductMassEditor::REMOVE_TAG, 'heroicon-o-minus-circle', fn (): array => TagModel::pluck('name', 'id')->all(), fn (): bool => static::tagsFieldEnabled()),
            static::massAction(ProductMassEditor::ADD_COLLECTION, 'heroicon-o-rectangle-stack', fn (): array => CollectionModel::pluck('name', 'id')->all(), fn (): bool => static::collectionsEnabled()),
            static::massAction(ProductMassEditor::REMOVE_COLLECTION, 'heroicon-o-minus-circle', fn (): array => CollectionModel::pluck('name', 'id')->all(), fn (): bool => static::collectionsEnabled()),
            static::massAction(ProductMassEditor::SET_SEASON, 'heroicon-o-sun', fn (): array => SeasonModel::pluck('name', 'id')->all(), fn (): bool => static::seasonFieldEnabled(), clearable: true),
            static::massAction(ProductMassEditor::SET_GROUP, 'heroicon-o-rectangle-group', fn (): array => ProductGroupModel::pluck('name', 'id')->all(), fn (): bool => static::productGroupFieldEnabled(), clearable: true),
            static::massResetAction(),
        ])
            ->label(__('product_mass.group'))
            ->icon('heroicon-m-ellipsis-vertical')
            ->color('gray');
    }

    /**
     * One mass action with a picker. `$clearable`: an empty choice CLEARS the value (the season; the article group unless the Catalog settings make it required).
     *
     * @param  \Closure(): array<int|string, string>  $options
     */
    private static function massAction(string $operation, string $icon, \Closure $options, ?\Closure $switchedOn, bool $clearable = false): BulkAction
    {
        $selection = null;
        $resolve = static function ($livewire) use (&$selection): MassEditSelection {
            return $selection ??= static::massSelection($livewire);
        };
        $mayClear = static fn (): bool => $clearable && ! ($operation === ProductMassEditor::SET_GROUP && (app(SiteSettingsRepository::class)->get('catalog.product_group_required') ?? '0') === '1');

        return BulkAction::make('mass_'.$operation)
            ->label(__('product_mass.actions.'.$operation))
            ->icon($icon)
            ->color('gray')
            ->visible(fn (): bool => static::staffHasPermission(Permission::PRODUCT_MANAGE) && ($switchedOn === null || $switchedOn()))
            ->fetchSelectedRecords(false)
            ->modalWidth('md')
            ->modalHeading(__('product_mass.actions.'.$operation))
            ->modalDescription(fn ($livewire): string => static::massDescription($resolve($livewire)))
            ->modalSubmitActionLabel(__('product_mass.submit'))
            ->modalCancelActionLabel(__('products.deletion.confirm_cancel'))
            ->modalSubmitAction(fn ($livewire, Action $action): Action|false => static::massIsAllowed($resolve($livewire)) ? $action : false)
            ->schema(fn (): array => [
                Select::make('value')
                    ->label(__('product_mass.fields.'.$operation))
                    ->afterLabel(InfoHint::make(__('product_mass.hints.'.$operation), 'value'))
                    ->options($options)
                    ->searchable()
                    ->placeholder($mayClear() ? __('product_mass.clear_choice') : null)
                    ->required(! $mayClear()),
            ])
            ->action(function (array $data, $livewire) use ($operation): void {
                static::runMassEdit($livewire, $operation, filled($data['value'] ?? null) ? (string) $data['value'] : null, ProductMassEditor::permissionsFor($operation));
            })
            ->deselectRecordsAfterCompletion();
    }

    /**
     * «Върни към регулярни цени»: deletes the manual promo prices of ALL variations of the selection. Red, `price_manage` AND the product-edit permission, no audit, no restore (the owner's decision); the modal
     * says so in red.
     */
    private static function massResetAction(): BulkAction
    {
        $selection = null;
        $resolve = static function ($livewire) use (&$selection): MassEditSelection {
            return $selection ??= static::massSelection($livewire);
        };

        return BulkAction::make('mass_'.ProductMassEditor::RESET_MANUAL_PRICES)
            ->label(__('product_mass.actions.reset_manual_prices'))
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('danger')
            ->visible(fn (): bool => static::staffHasPermission(Permission::PRODUCT_MANAGE) && static::staffHasPermission(Permission::PRICE_MANAGE))
            ->fetchSelectedRecords(false)
            ->modalWidth('md')
            ->modalHeading(__('product_mass.actions.reset_manual_prices'))
            ->modalDescription(fn ($livewire): string => static::massDescription($resolve($livewire)))
            ->modalContent(fn ($livewire): ?View => static::massIsAllowed($resolve($livewire)) ? view('filament.products.mass-reset-warning', ['count' => $resolve($livewire)->count()]) : null)
            ->modalSubmitActionLabel(__('product_mass.reset_submit'))
            ->modalCancelActionLabel(__('products.deletion.confirm_cancel'))
            ->modalSubmitAction(fn ($livewire, Action $action): Action|false => static::massIsAllowed($resolve($livewire)) ? $action : false)
            ->action(function ($livewire): void {
                static::runMassEdit($livewire, ProductMassEditor::RESET_MANUAL_PRICES, null, ProductMassEditor::permissionsFor(ProductMassEditor::RESET_MANUAL_PRICES));
            })
            ->deselectRecordsAfterCompletion();
    }

    /**
     * WHAT the staff member selected and HOW, decided from the Livewire component's own state on the SERVER: picked by hand (not «select all»), or «all matching» of a table where a filter or a search is active.
     * The ids are read as a plain key pluck (never hydrated), capped one above the limit.
     */
    public static function massSelection(mixed $livewire): MassEditSelection
    {
        $handPicked = ! $livewire->isTrackingDeselectedTableRecords;
        $filtered = $livewire->getTable()->isFiltered() || filled($livewire->tableSearch);

        if ($handPicked) {
            return new MassEditSelection(array_values($livewire->selectedTableRecords), true, $filtered);
        }

        $query = $livewire->getSelectedTableRecordsQuery(false);
        $ids = $query->toBase()->limit(ProductMassEditor::MAX_PRODUCTS + 1)->pluck($query->getModel()->getQualifiedKeyName())->all();

        return new MassEditSelection($ids, false, $filtered);
    }

    private static function massIsAllowed(MassEditSelection $selection): bool
    {
        try {
            $selection->assertAllowed();

            return true;
        } catch (MassEditRefused) {
            return false;
        }
    }

    /** The count of the confirmation (the count that WILL be processed), or the reason the run is refused. */
    private static function massDescription(MassEditSelection $selection): string
    {
        try {
            $selection->assertAllowed();
        } catch (MassEditRefused $refused) {
            return __('product_mass.refused.'.$refused->reason, ['limit' => ProductMassEditor::MAX_PRODUCTS]);
        }

        return __('product_mass.confirm', ['count' => $selection->count()]);
    }

    /**
     * The server-side gate of EVERY mass action: the permissions, then the rules inside ProductMassEditor::start(); the outcome is one notification. A refusal changes nothing.
     *
     * @param  list<Permission>  $permissions
     */
    public static function runMassEdit(mixed $livewire, string $operation, ?string $value, array $permissions): void
    {
        foreach ($permissions as $permission) {
            if (! static::staffHasPermission($permission)) {
                Notification::make()->title(__('product_mass.unauthorized'))->danger()->send();

                return;
            }
        }

        try {
            $actor = \Filament\Facades\Filament::auth()->user()?->getAuthIdentifier();
            $result = app(ProductMassEditor::class)->start($operation, $value, static::massSelection($livewire), $actor === null ? null : (string) $actor);
        } catch (MassEditRefused $refused) {
            Notification::make()->title(__('product_mass.refused.'.$refused->reason, ['limit' => ProductMassEditor::MAX_PRODUCTS]))->danger()->send();

            return;
        }

        static::clearTableSelection($livewire);
        static::massNotify($operation, $result);
    }

    private static function massNotify(string $operation, MassEditResult $result): void
    {
        if ($result->queued > 0) {
            Notification::make()->title(__('product_mass.queued', ['count' => $result->queued]))->success()->send();

            return;
        }

        $body = __('product_mass.result', ['changed' => $result->changed, 'unchanged' => $result->unchanged]);
        $operation === ProductMassEditor::RESET_MANUAL_PRICES && $body = __('product_mass.result_prices', ['prices' => $result->removedPrices, 'changed' => $result->changed, 'unchanged' => $result->unchanged]);
        $result->skipped > 0 && $body .= ' '.__('product_mass.result_skipped', ['skipped' => $result->skipped]);

        Notification::make()->title($body)->success()->send();
    }

    /**
     * BULK ARCHIVE (D3) — `PRODUCT_MANAGE`, and never offered in the Archived
     * view: archiving what is already archived is not a guard the domain owns
     * (Product::archive() is unconditional), it is simply pointless, and a button
     * that can only ever pad a result list does not belong on screen.
     *
     * REQUIRES CONFIRMATION WITH THE COUNT (D6): a plain confirmation, because
     * archiving is REVERSIBLE — nothing here is destroyed, and the count is the
     * only thing a merchant needs to check against their own selection.
     */
    public static function bulkArchiveAction(): BulkAction
    {
        return BulkAction::make('bulk_archive')
            ->label(__('products.bulk.archive_label'))
            ->icon('heroicon-o-archive-box')
            ->color('gray')
            ->visible(fn ($livewire): bool => static::staffHasPermission(Permission::PRODUCT_MANAGE)
                && static::statusViewFrom($livewire) !== ProductStatus::ARCHIVED->value)
            ->requiresConfirmation()
            ->modalHeading(__('products.bulk.archive_heading'))
            ->modalDescription(fn (Collection $records): string => __('products.bulk.archive_description', [
                'count' => $records->count(),
                'limit' => static::BULK_STATUS_LIMIT,
            ]))
            ->modalSubmitActionLabel(__('products.bulk.archive_submit'))
            ->modalCancelActionLabel(__('products.deletion.confirm_cancel'))
            ->deselectRecordsAfterCompletion()
            ->action(function (Collection $records, $livewire): void {
                static::archiveSelectedRecords($records, $livewire);
            });
    }

    /**
     * BULK PUBLISH (D3) — `PRODUCT_MANAGE`, offered in the Draft and All views
     * only: in the Active view every row is already published (nothing to do),
     * and in the Archived view publishing is deliberately not part of the flow
     * (an archived product comes back by restoring it, one product at a time, so
     * the merchant sees its own state first).
     *
     * "ONLY PRODUCTS THE DOMAIN ALLOWS TO PUBLISH ARE PUBLISHED": this action
     * adds no rule of its own — Product::publish()'s own guard (a VARIABLE product
     * with no non-ARCHIVED STANDARD variation) throws
     * CannotPublishEmptyVariableProductException, and that per-product refusal is
     * reported while every other selected product is still published (D5).
     */
    public static function bulkPublishAction(): BulkAction
    {
        return BulkAction::make('bulk_publish')
            ->label(__('products.bulk.publish_label'))
            ->icon('heroicon-o-check-circle')
            ->color('success')
            ->visible(fn ($livewire): bool => static::staffHasPermission(Permission::PRODUCT_MANAGE)
                && in_array(static::statusViewFrom($livewire), [ProductStatus::DRAFT->value, 'all'], true))
            ->requiresConfirmation()
            ->modalHeading(__('products.bulk.publish_heading'))
            ->modalDescription(fn (Collection $records): string => __('products.bulk.publish_description', [
                'count' => $records->count(),
                'limit' => static::BULK_STATUS_LIMIT,
            ]))
            ->modalSubmitActionLabel(__('products.bulk.publish_submit'))
            ->modalCancelActionLabel(__('products.deletion.confirm_cancel'))
            ->deselectRecordsAfterCompletion()
            ->action(function (Collection $records, $livewire): void {
                static::publishSelectedRecords($records, $livewire);
            });
    }

    /**
     * BULK DELETE (D3) — offered ONLY in the Archived view, `PRODUCT_DELETE` only.
     *
     * TWO REASONS FOR THAT PAIRING: deletion is the ONE irreversible operation on
     * this list, and only an ARCHIVED product may be deleted at all (G-D3's
     * two-step rule, enforced per product by CatalogDeletion — this visibility is
     * a UI affordance, never the gate). An Active or Draft row therefore has
     * nothing to delete, and showing the button there would offer an action that
     * can only refuse.
     *
     * THE MODAL IS THE PER-ROW ONE'S BIGGER SIBLING (D6): the impact for the whole
     * SELECTION (how many will be deleted, which ones will be refused and why,
     * each through stage 3's own translated sentence), a "cannot be undone"
     * checkbox, and the NUMBER of products to be deleted typed exactly — the count
     * of DELETABLE ones, not the selection size, because the refused ones are
     * skipped and the modal says so per product.
     */
    public static function bulkDeleteAction(): BulkAction
    {
        /**
         * Per-ACTION-INSTANCE memo, exactly like deleteProductAction()'s own: the
         * modal's content, its confirmation fields and its submit-button state each
         * need the same read-only impacts, and one impact is a dozen indexed reads
         * for ONE product. The Action object is rebuilt every request, so this can
         * never hand a later request a stale verdict for a product that has since
         * changed.
         *
         * BOUNDED BY BULK_DELETE_LIMIT: the 50-product cap exists partly so this map
         * stays small enough to render synchronously (D7).
         *
         * @var array<string, ProductDeletionImpact>
         */
        $impacts = [];

        $impactFor = static function (ProductModel $record) use (&$impacts): ProductDeletionImpact {
            $productId = (string) $record->id;

            return $impacts[$productId] ??= app(CatalogDeletion::class)->impactForProduct($productId);
        };

        return BulkAction::make('bulk_delete')
            ->label(__('products.bulk.delete_label'))
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->visible(fn ($livewire): bool => static::staffHasPermission(Permission::PRODUCT_DELETE)
                && static::statusViewFrom($livewire) === ProductStatus::ARCHIVED->value)
            ->modalHeading(__('products.bulk.delete_heading'))
            ->modalSubmitActionLabel(__('products.deletion.product_confirm_submit'))
            ->modalCancelActionLabel(__('products.deletion.confirm_cancel'))
            ->modalContent(fn (Collection $records): View => static::bulkDeletionImpactView($records, $impactFor))
            // NO SUBMIT BUTTON when there is nothing to do: over the limit, or with
            // every selected product refused (D6/D7) — the modal then shows the
            // reason instead, the same "no dead control" posture the per-row delete
            // takes.
            ->modalSubmitAction(fn (Collection $records, Action $action): Action|false => $records->count() <= static::BULK_DELETE_LIMIT
                && static::bulkDeletionDeletableCount($records, $impactFor) > 0
                    ? $action
                    : false)
            ->schema(fn (Collection $records): array => static::bulkDeletionConfirmationFields($records, $impactFor))
            ->action(function (Collection $records, array $data, $livewire): void {
                static::deleteSelectedRecords($records, $data, $livewire);
            })
            ->deselectRecordsAfterCompletion();
    }

    /**
     * The two gates EVERY bulk action re-checks server-side (D8), in ONE place: the
     * permission — a bulk action's own ->visible() is a UI affordance, never
     * authorization — and the per-run limit (D7). It sends the refusal notification
     * itself when a run may not proceed, so no caller can forget to, and returns
     * true only when the run may go ahead.
     *
     * @param Collection<int, ProductModel> $records
     */
    private static function bulkRunIsAllowed(Collection $records, Permission $permission, string $unauthorizedTitle, int $limit): bool
    {
        if (! static::staffHasPermission($permission)) {
            Notification::make()
                ->title($unauthorizedTitle)
                ->danger()
                ->send();

            return false;
        }

        if ($records->count() > $limit) {
            Notification::make()
                ->title(__('products.bulk.limit_exceeded', ['limit' => $limit]))
                ->danger()
                ->send();

            return false;
        }

        return true;
    }

    /**
     * Bulk archive, ONE PRODUCT PER TRANSACTION (D5) — ProductStatusChanger::
     * archive() owns each product's own transaction, so a refusal or a failure on
     * one row cannot take another row's write with it.
     *
     * AN ALREADY-ARCHIVED PRODUCT IS REPORTED, NOT AN ERROR: it is counted and
     * listed as skipped (with its own translated reason), which is what makes a
     * selection that accidentally includes one behave like the rest.
     *
     * @param Collection<int, ProductModel> $records
     */
    private static function archiveSelectedRecords(Collection $records, mixed $livewire): void
    {
        if (! static::bulkRunIsAllowed($records, Permission::PRODUCT_MANAGE, __('products.bulk.notification_unauthorized_status'), static::BULK_STATUS_LIMIT)) {
            return;
        }

        $changer = app(ProductStatusChanger::class);

        $archived = 0;
        $skipped = [];
        $failed = [];

        foreach ($records as $record) {
            if ($record->status === ProductStatus::ARCHIVED->value) {
                $skipped[] = static::bulkRefusalLine((string) $record->name, __('products.bulk.reason.already_archived'));

                continue;
            }

            try {
                $changer->archive((string) $record->id);
                $archived++;
            } catch (\InvalidArgumentException) {
                // The record vanished between the selection and this loop.
                $skipped[] = static::bulkRefusalLine((string) $record->name, __('products.bulk.reason.no_longer_exists'));
            } catch (\Throwable $e) {
                $failed[] = static::bulkRefusalLine((string) $record->name, __('products.bulk.reason.failed', [
                    'detail' => $e->getMessage(),
                ]));
            }
        }

        static::notifyBulkResult(
            __('products.bulk.archive_done_title'),
            __('products.bulk.archive_done_body', [
                'archived' => $archived,
                'skipped' => count($skipped),
                'failed' => count($failed),
            ]),
            [...$skipped, ...$failed],
        );

        static::clearTableSelection($livewire);
    }

    /**
     * Bulk publish, ONE PRODUCT PER TRANSACTION (D5), and — the whole point of this
     * action — ONLY THE PRODUCTS THE DOMAIN ALLOWS: Product::publish()'s own guard
     * throws CannotPublishEmptyVariableProductException, caught per product and
     * reported while every other selected product is still published.
     *
     * An already-ACTIVE product is not a failure: publish() is idempotent, and its
     * end state is exactly what the merchant asked for.
     *
     * @param Collection<int, ProductModel> $records
     */
    private static function publishSelectedRecords(Collection $records, mixed $livewire): void
    {
        if (! static::bulkRunIsAllowed($records, Permission::PRODUCT_MANAGE, __('products.bulk.notification_unauthorized_status'), static::BULK_STATUS_LIMIT)) {
            return;
        }

        $changer = app(ProductStatusChanger::class);

        $published = 0;
        $refused = [];

        foreach ($records as $record) {
            try {
                $changer->publish((string) $record->id);
                $published++;
            } catch (CannotPublishEmptyVariableProductException) {
                $refused[] = static::bulkRefusalLine(
                    (string) $record->name,
                    __('products.bulk.reason.cannot_publish_empty_variable'),
                );
            } catch (\InvalidArgumentException) {
                $refused[] = static::bulkRefusalLine((string) $record->name, __('products.bulk.reason.no_longer_exists'));
            } catch (\Throwable $e) {
                $refused[] = static::bulkRefusalLine((string) $record->name, __('products.bulk.reason.failed', [
                    'detail' => $e->getMessage(),
                ]));
            }
        }

        static::notifyBulkResult(
            __('products.bulk.publish_done_title'),
            __('products.bulk.publish_done_body', [
                'published' => $published,
                'failed' => count($refused),
            ]),
            $refused,
        );

        static::clearTableSelection($livewire);
    }

    /** One "— Name: reason" line, the shape every bulk result lists its refusals in (D5). */
    private static function bulkRefusalLine(string $name, string $reason): string
    {
        return __('products.bulk.refusal_line', ['name' => $name, 'reason' => $reason]);
    }

    /**
     * The ONE result notification a bulk run sends (D5): the counts, then one line
     * per product that was refused or skipped, each already carrying its own
     * translated reason (or, for deletion, stage 3's own full sentence).
     *
     * ->warning() WHEN SOMETHING WAS REFUSED, ->success() only when everything the
     * merchant selected went through — a run that always looked successful would
     * hide the very rows the merchant still has to deal with.
     *
     * @param list<string> $refusals
     */
    private static function notifyBulkResult(string $title, string $counts, array $refusals): void
    {
        $body = $counts;

        if ($refusals !== []) {
            $body .= "\n".implode("\n", $refusals);
        }

        $notification = Notification::make()->title($title)->body($body);

        ($refusals === [] ? $notification->success() : $notification->warning())->send();
    }

    /**
     * Bulk delete (D3/D5/D6/D7/D8): the permission, the limit, a FRESH impact per
     * selected product, the two confirmations, then ONE PRODUCT PER TRANSACTION.
     *
     * THE IMPACTS ARE RE-READ HERE, never taken from the modal: the modal is a UI
     * affordance, and a product that gained a sale line or stock since it opened
     * must be refused — CatalogDeletion re-checks each of these inside its own
     * transaction anyway (§3.19.5), this just reaches the refusal before a
     * transaction is opened, and lists it per product.
     *
     * @param Collection<int, ProductModel> $records
     * @param array<string, mixed> $data
     */
    private static function deleteSelectedRecords(Collection $records, array $data, mixed $livewire): void
    {
        if (! static::bulkRunIsAllowed($records, Permission::PRODUCT_DELETE, __('products.deletion.product_notification_unauthorized'), static::BULK_DELETE_LIMIT)) {
            return;
        }

        $deletion = app(CatalogDeletion::class);

        $deletable = [];
        $refused = [];

        foreach ($records as $record) {
            try {
                $impact = $deletion->impactForProduct((string) $record->id);
            } catch (\InvalidArgumentException) {
                $refused[] = static::bulkRefusalLine((string) $record->name, __('products.bulk.reason.no_longer_exists'));

                continue;
            }

            if (! $impact->isDeletable()) {
                // Stage 3's own translated sentence, reused verbatim: one refusal
                // must not grow two vocabularies (§3.19.8 D).
                $refused[] = ProductDeletionRefusalMessage::for($impact->refusal);

                continue;
            }

            $deletable[] = $impact;
        }

        if (! static::bulkDeletionIsConfirmed($data, count($deletable))) {
            Notification::make()
                ->title(__('products.bulk.notification_not_confirmed', ['count' => count($deletable)]))
                ->danger()
                ->send();

            return;
        }

        $deleted = 0;

        foreach ($deletable as $impact) {
            try {
                $deletion->deleteProduct($impact->productId);
                $deleted++;
            } catch (ProductNotDeletableException $e) {
                // A refusal that only became true between the impact above and the
                // delete's own re-check inside its transaction.
                $refused[] = ProductDeletionRefusalMessage::for($e);
            } catch (\InvalidArgumentException) {
                $refused[] = static::bulkRefusalLine($impact->productName, __('products.bulk.reason.no_longer_exists'));
            }
        }

        static::notifyBulkResult(
            __('products.bulk.delete_done_title'),
            __('products.bulk.delete_done_body', ['deleted' => $deleted, 'failed' => count($refused)]),
            $refused,
        );

        static::clearTableSelection($livewire);
    }

    /**
     * Both confirmations, re-checked server-side (D6) — never "the modal only let
     * them through": the count is re-derived from the FRESH impacts above, so a
     * modal that showed "3" against a product that has since become undeletable
     * refuses instead of proceeding on a promise it can no longer keep.
     *
     * @param array<string, mixed> $data
     */
    private static function bulkDeletionIsConfirmed(array $data, int $deletableCount): bool
    {
        if ($deletableCount === 0) {
            return false;
        }

        return filter_var($data['understand_permanent'] ?? false, FILTER_VALIDATE_BOOLEAN)
            && (int) ($data['count_confirmation'] ?? 0) === $deletableCount;
    }

    /**
     * How many of the selected products are actually deletable, through the SAME
     * memoized impacts the modal renders — ONE definition, used by the modal body,
     * by its confirmation rule and by the submit button's own state.
     *
     * OVER THE LIMIT IT RETURNS 0 WITHOUT READING ANYTHING: the run will not happen
     * (D7), and computing 51+ impacts just to report a zero would be pure cost.
     *
     * @param Collection<int, ProductModel> $records
     * @param \Closure(ProductModel): ProductDeletionImpact $impactFor
     */
    private static function bulkDeletionDeletableCount(Collection $records, \Closure $impactFor): int
    {
        if ($records->count() > static::BULK_DELETE_LIMIT) {
            return 0;
        }

        $count = 0;

        foreach ($records as $record) {
            try {
                $impact = $impactFor($record);
            } catch (\InvalidArgumentException) {
                // Vanished since the selection: refused, never counted.
                continue;
            }

            if ($impact->isDeletable()) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * The modal BODY for the bulk delete — see the view itself for why
     * modalContent() and not modalDescription().
     *
     * @param Collection<int, ProductModel> $records
     * @param \Closure(ProductModel): ProductDeletionImpact $impactFor
     */
    private static function bulkDeletionImpactView(Collection $records, \Closure $impactFor): View
    {
        $rows = [];
        $deletableCount = 0;
        $overLimit = $records->count() > static::BULK_DELETE_LIMIT;

        if (! $overLimit) {
            foreach ($records as $record) {
                try {
                    $impact = $impactFor($record);
                } catch (\InvalidArgumentException) {
                    $rows[] = [
                        'name' => (string) $record->name,
                        'deletable' => false,
                        'sentence' => static::bulkRefusalLine((string) $record->name, __('products.bulk.reason.no_longer_exists')),
                    ];

                    continue;
                }

                if ($impact->isDeletable()) {
                    $deletableCount++;
                    $rows[] = ['name' => $impact->productName, 'deletable' => true, 'sentence' => null];

                    continue;
                }

                $rows[] = [
                    'name' => $impact->productName,
                    'deletable' => false,
                    'sentence' => ProductDeletionRefusalMessage::for($impact->refusal),
                ];
            }
        }

        return view('filament.product-resource.bulk-deletion-impact', [
            'rows' => $rows,
            'selectedCount' => $records->count(),
            'deletableCount' => $deletableCount,
            'refusedCount' => count($rows) - $deletableCount,
            'limit' => static::BULK_DELETE_LIMIT,
            'overLimit' => $overLimit,
        ]);
    }

    /**
     * The bulk delete's two confirmations (D6): the "cannot be undone" checkbox and
     * the NUMBER of products that will be deleted, typed exactly.
     *
     * The number is the DELETABLE count, not the selection size — the modal refuses
     * a mismatch with the count it showed, which is the whole point of typing it.
     *
     * @param Collection<int, ProductModel> $records
     * @param \Closure(ProductModel): ProductDeletionImpact $impactFor
     * @return array<int, Component>
     */
    private static function bulkDeletionConfirmationFields(Collection $records, \Closure $impactFor): array
    {
        $deletableCount = static::bulkDeletionDeletableCount($records, $impactFor);

        return [
            TextInput::make('count_confirmation')
                ->label(__('products.bulk.field_count_label', ['count' => $deletableCount]))
                ->numeric()
                ->required()
                // EXACT match, as a closure that RETURNS a rule — see
                // productDeletionConfirmationFields()'s own comment for why a bare
                // rule closure would be evaluated by Filament's injector first.
                ->rule(fn (): \Closure => static function (string $attribute, mixed $value, \Closure $fail) use ($deletableCount): void {
                    if ((int) $value !== $deletableCount) {
                        $fail(__('products.bulk.field_count_mismatch', ['count' => $deletableCount]));
                    }
                }),
            Checkbox::make('understand_permanent')
                ->label(__('products.bulk.field_confirm_label'))
                ->accepted()
                ->required(),
        ];
    }
}
