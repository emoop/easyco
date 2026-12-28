<?php

namespace EasyCo\Catalog;

use EasyCo\Catalog\Enums\AttributeType;
use EasyCo\Catalog\Enums\CatalogVisibility;
use EasyCo\Catalog\Enums\ProductStatus;
use EasyCo\Catalog\Enums\ProductType;
use EasyCo\Catalog\Enums\VariationStatus;
use EasyCo\Catalog\Enums\VariationType;
use EasyCo\Catalog\Exceptions\CannotPublishEmptyVariableProductException;
use EasyCo\Catalog\Exceptions\CannotRemoveVariationAxisAttributeException;
use EasyCo\Catalog\Exceptions\DuplicateVariationCombinationException;
use EasyCo\Catalog\Exceptions\InvalidVariationAxisException;
use EasyCo\Catalog\Exceptions\UnsafeAxisRedeclarationException;
use EasyCo\Catalog\Exceptions\UnsafeProductTypeTransitionException;
use EasyCo\Catalog\Exceptions\VariationNotRestorableException;

/**
 * The Product aggregate root.
 *
 * AUTHORITATIVE MODEL (see catalog-domain-design.md):
 * SIMPLE and VARIABLE Products are the same aggregate. Every Product owns
 * one or more Variations:
 *   - SIMPLE:   exactly one Variation, type UNIVERSAL, never selectable.
 *   - VARIABLE: one or more Variations, type STANDARD, selectable.
 *
 * This class is the ONLY place that is allowed to create or retire a
 * Variation — callers never construct Variation directly for that reason.
 * It is also the only place that validates a Variation's attribute
 * combination against the Product's declared variation axes — see
 * declareVariationAxes() / addStandardVariation() / changeVariationCombination().
 */
final class Product
{
    /** @var array<string, Variation> keyed by Variation id once persisted, or a temporary spl_object_id() before */
    private array $variations = [];

    /** @var array<string, VariationAxis> keyed by attribute_definition_id. Only meaningful for VARIABLE. */
    private array $variationAxes = [];

    /**
     * @var array<string, string|AttributeValue> keyed by
     *   attribute_definition_id — mirrors $variationAxes's own keying
     *   convention exactly (catalog-domain-design.md §3.11's own text
     *   said "keyed by AttributeDefinition->code()", but that turned out
     *   to be a documentation-only claim never implemented; keying by
     *   id here instead, consistent with the one real precedent this
     *   class already has for the same kind of per-definition map).
     */
    private array $descriptiveAttributes = [];

    public function __construct(
        private ?string $id,
        private string $name,
        private ProductType $type,
        private string $baseSku,
        private string $slug,
        private ProductStatus $status = ProductStatus::DRAFT,
        private CatalogVisibility $catalogVisibility = CatalogVisibility::HIDDEN,
        private ?string $brandId = null,
        private ?string $seasonId = null,
        private ?string $description = null,
        private ?string $productGroupId = null,
        // FIX-1b: the caller's instant, never a clock of this package (CLAUDE.md rule 1; validation-architecture.md, «Now»). createSimple() /
        // createVariable() take it as a REQUIRED `$createdAt` and reconstituteFromStorage() passes both stored values; the constructor keeps
        // the nullable default only so that no parameter order changes, and a missing creation time is refused loudly below.
        // A new product starts with timelineAt = createdAt.
        private ?\DateTimeImmutable $createdAt = null,
        private ?\DateTimeImmutable $timelineAt = null,
        // P1: the «Препоръчан» flag (catalog_products.is_featured); a plain on / off, new products start off
        private bool $isFeatured = false,
    ) {
        self::assertValidName($name);
        self::assertValidBaseSku($baseSku);
        self::assertValidSlug($slug);

        $this->createdAt ?? throw new \InvalidArgumentException('A product needs its creation time from the caller: this package reads no clock.');
        $this->timelineAt ??= $this->createdAt;
    }

    private static function assertValidName(string $name): void
    {
        if ($name === '') {
            throw new \InvalidArgumentException('Product name must not be empty.');
        }
    }

    private static function assertValidBaseSku(string $baseSku): void
    {
        if ($baseSku === '') {
            throw new \InvalidArgumentException('Product baseSku must not be empty.');
        }
    }

    /**
     * Validates a slug's format: lowercase Unicode letters from ANY script
     * (Cyrillic, Turkish, etc. — not ASCII-only), combining marks, ASCII
     * digits, and single hyphens between segments. No leading, trailing,
     * or consecutive hyphens; never empty.
     *
     * Deliberately NOT forced to ASCII/Latin — following WordPress's
     * sanitize_title() philosophy, a slug is a normalized, URL-safe form
     * of the name in whatever script the name is actually written in, not
     * a transliteration of it. ASCII transliteration (e.g. "червена" ->
     * "chervena") is a separate, OPTIONAL concern for a future hook
     * listener (see EasyCo\Extensibility / extensibility-design-and-hooks.md),
     * never baked into this validation — a merchant whose product names
     * are Cyrillic or Turkish gets correct, readable Cyrillic/Turkish
     * slugs by default.
     *
     * Framework-agnostic on purpose, like every other validation in this
     * class: plain PHP PCRE with Unicode property escapes (\p{Ll} for
     * lowercase letters of any script, \p{M} for combining marks, the 'u'
     * modifier for UTF-8 mode) — no Illuminate\Support\Str or any other
     * Laravel helper. The single pattern below encodes every rule at
     * once: it must start and end with an allowed letter/mark/digit
     * segment, so a leading or trailing hyphen can never match, and each
     * hyphen must be immediately followed by another such segment, so
     * consecutive hyphens can never match either.
     */
    private static function assertValidSlug(string $slug): void
    {
        if (preg_match('/^[\p{Ll}\p{M}\d]+(-[\p{Ll}\p{M}\d]+)*$/u', $slug) !== 1) {
            throw new \InvalidArgumentException(
                "Product slug \"{$slug}\" is invalid: it must contain only lowercase letters ".
                '(any script), combining marks, digits, and single hyphens between segments — '.
                'no leading, trailing, or consecutive hyphens, and it must not be empty.'
            );
        }
    }

    /**
     * Creates a brand-new SIMPLE product together with its Universal
     * variation in one step — a SIMPLE product without its Universal
     * variation is not a valid state to construct at all. The Universal
     * variation's sku is set to exactly $baseSku, with no suffix: a SIMPLE
     * product has exactly one sellable thing, so a distinguishing suffix
     * would be meaningless.
     *
     * `$createdAt` is the caller's instant (the app passes `now()->toDateTimeImmutable()`): this package reads no clock. The timeline starts there too.
     */
    public static function createSimple(string $name, string $baseSku, string $slug, \DateTimeImmutable $createdAt): self
    {
        $product = new self(id: null, name: $name, type: ProductType::SIMPLE, baseSku: $baseSku, slug: $slug, createdAt: $createdAt);
        $universal = $product->newUniversalVariation();
        $product->variations[spl_object_id($universal)] = $universal;

        return $product;
    }

    /**
     * Builds a fresh Universal variation for this product. If this
     * Product does not have an id yet, the Variation is created with an
     * empty productId and back-filled later — see assignId() below.
     */
    private function newUniversalVariation(): Variation
    {
        return new Variation(
            id: null,
            productId: $this->id ?? '',
            type: VariationType::UNIVERSAL,
            status: VariationStatus::ACTIVE,
            attributeAssignments: [],
            attributeSignature: VariationSignature::forUniversalVariation(),
            sku: $this->baseSku,
        );
    }

    /**
     * Creates a brand-new VARIABLE product with no variations yet — the
     * merchant adds them afterwards via addStandardVariation() or a
     * VariationCombinationGenerator run.
     *
     * `$createdAt` is the caller's instant, as for createSimple().
     */
    public static function createVariable(string $name, string $baseSku, string $slug, \DateTimeImmutable $createdAt): self
    {
        return new self(id: null, name: $name, type: ProductType::VARIABLE, baseSku: $baseSku, slug: $slug, createdAt: $createdAt);
    }

    /**
     * Reconstitutes a Product aggregate exactly as it exists in storage,
     * together with its already-persisted Variations.
     *
     * PERSISTENCE-LAYER ONLY — trusts the caller (a repository) that every
     * argument is already-valid data read back from storage. It does NOT
     * re-run any business validation: in particular, each Variation in
     * $variations is attached as-is, without re-checking its combination
     * against this Product's declared variation axes — that check already
     * happened once, at the moment the Variation was originally created or
     * changed via addStandardVariation()/changeVariationCombination(), and
     * this Product's VariationAxis declarations are not even loaded from
     * storage in this vertical slice (a separate, later concern — see
     * catalog-domain-design.md §6). This method is not a business
     * operation and application code must never call it directly; only a
     * repository implementation reconstructing an aggregate from
     * already-validated rows should call it.
     *
     * @param Variation[] $variations Already-reconstituted Variations
     *   (e.g. via Variation::reconstituteFromStorage()), each with its
     *   real persisted id.
     * @param VariationAxis[] $variationAxes This Product's declared
     *   variation axes, already-reconstituted from storage
     *   (catalog_product_attributes + catalog_product_axis_values — see
     *   EloquentProductRepository). Passed through declareVariationAxes()
     *   itself (so the normal within-set validation — SELECT-only axes,
     *   no duplicate definition — still runs on the way in), but
     *   deliberately called BEFORE $variations are attached below: at
     *   that point this aggregate has no variations yet regardless of
     *   how many are about to be attached, so declareVariationAxes()'s
     *   STANDARD-variation guard (added to protect the live business
     *   operation from silently orphaning existing variations) can never
     *   fire here — reconstitution is restoring an already-consistent
     *   prior state, not proposing a new one that might orphan anything.
     * @param array<int, array{definition: AttributeDefinition, value: string|AttributeValue}> $descriptiveAttributes
     *   This Product's descriptive (non-axis) attributes, already-
     *   reconstituted from storage (catalog_product_attributes,
     *   is_variation_axis=false — see EloquentProductRepository). Passed
     *   through setDescriptiveAttribute() itself, same reasoning as
     *   $variationAxes above — this also happens AFTER
     *   declareVariationAxes() runs, so setDescriptiveAttribute()'s own
     *   hasVariationAxis() guard sees the real, final axis set rather
     *   than an empty one.
     */
    public static function reconstituteFromStorage(
        string $id,
        string $name,
        ProductType $type,
        string $baseSku,
        string $slug,
        ProductStatus $status,
        CatalogVisibility $catalogVisibility,
        // $createdAt/$timelineAt REQUIRED, not defaulted — unlike the
        // constructor's own "now if not given" fallback (right for a
        // brand-new Product), persisted storage always has a real value
        // for both; a reconstituted Product must never silently invent
        // "now" in their place. Positioned before the first defaulted
        // param below (not appended at the end) so PHP's "no required
        // parameter after an optional one" rule is never violated —
        // every call site here already uses named arguments exclusively
        // (confirmed: nothing outside this file constructs a Product
        // positionally), so this reordering changes no call site at all.
        \DateTimeImmutable $createdAt,
        \DateTimeImmutable $timelineAt,
        array $variations = [],
        array $variationAxes = [],
        ?string $brandId = null,
        ?string $seasonId = null,
        array $descriptiveAttributes = [],
        ?string $description = null,
        ?string $productGroupId = null,
        bool $isFeatured = false,
    ): self {
        $product = new self(
            id: $id,
            name: $name,
            type: $type,
            baseSku: $baseSku,
            slug: $slug,
            status: $status,
            catalogVisibility: $catalogVisibility,
            brandId: $brandId,
            seasonId: $seasonId,
            description: $description,
            productGroupId: $productGroupId,
            createdAt: $createdAt,
            timelineAt: $timelineAt,
            isFeatured: $isFeatured,
        );

        if ($variationAxes !== []) {
            $product->declareVariationAxes($variationAxes);
        }

        foreach ($descriptiveAttributes as $entry) {
            $product->setDescriptiveAttribute($entry['definition'], $entry['value']);
        }

        foreach ($variations as $variation) {
            $product->variations[$variation->id()] = $variation;
        }

        return $product;
    }

    public function id(): ?string
    {
        return $this->id;
    }

    public function assignId(string $id): void
    {
        if ($this->id !== null) {
            throw new \LogicException('Product already has an id; assignId() is a one-time operation.');
        }

        $this->id = $id;

        // Back-fill productId on any not-yet-persisted variation created
        // before this Product had an id (see createSimple()).
        foreach ($this->variations as $variation) {
            if ($variation->id() === null && $variation->productId() === '') {
                $variation->assignProductId($id);
            }
        }
    }

    public function createdAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    /**
     * This Product's EFFECTIVE position in the merchant-facing product
     * timeline — equal to createdAt() unless explicitly promote()d.
     */
    public function timelineAt(): \DateTimeImmutable
    {
        return $this->timelineAt;
    }

    /**
     * True once this Product's timeline position has been moved later
     * than its own createdAt — i.e. explicitly promote()d.
     *
     * EDGE CASE, documented deliberately: a promotion landing within
     * the SAME SECOND as creation is indistinguishable from "not
     * promoted" by this strict `>` comparison (timelineAt === createdAt
     * in that narrow window) — harmless, since the timeline POSITION is
     * identical either way; nothing about ordering or display behaves
     * differently for that one-second case.
     */
    public function isPromoted(): bool
    {
        return $this->timelineAt > $this->createdAt;
    }

    /**
     * Moves this Product's timeline position to $at — the merchant-
     * facing "move to front" operation (App\Services\
     * ProductTimelinePromoter is the only real caller). Fails loud
     * rather than silently clamping: promoting to a point BEFORE this
     * Product was created would place it timeline-BEHIND genuinely
     * older products it should be shown ahead of — an obviously wrong
     * result no caller could have intended, not a value worth
     * tolerating.
     *
     * DELIBERATELY KNOWS ONLY *WHEN*, NEVER *WHY*: no reason/comment
     * field exists or is accepted here — the merchandising motive for a
     * promotion (a campaign, a restock, a merchant's own judgment call)
     * is never this entity's concern, only the resulting position is.
     */
    public function promote(\DateTimeImmutable $at): void
    {
        if ($at < $this->createdAt) {
            throw new \InvalidArgumentException(
                "Cannot promote Product \"{$this->id}\" to {$at->format(\DATE_ATOM)}: ".
                "that is before its own createdAt ({$this->createdAt->format(\DATE_ATOM)})."
            );
        }

        $this->timelineAt = $at;
    }

    /** Resets this Product's timeline position back to its own createdAt — the merchant-facing "undo promote" operation. */
    public function unpromote(): void
    {
        $this->timelineAt = $this->createdAt;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function rename(string $newName): void
    {
        self::assertValidName($newName);
        $this->name = $newName;
    }

    public function baseSku(): string
    {
        return $this->baseSku;
    }

    /**
     * Changes this Product's base_sku after creation, subject to the
     * same validation as construction (assertValidBaseSku()) — mirrors
     * changeSlug()'s shape. Deliberately does NOT touch a SIMPLE
     * product's Universal variation sku (which happens to equal
     * baseSku at creation time, per createSimple()'s own docblock) —
     * the two are only coupled at the moment of creation; changing one
     * afterward does not retroactively rename the other. A caller that
     * wants both changed makes both calls explicitly.
     */
    public function changeBaseSku(string $newBaseSku): void
    {
        self::assertValidBaseSku($newBaseSku);
        $this->baseSku = $newBaseSku;
    }

    public function slug(): string
    {
        return $this->slug;
    }

    /**
     * Renames the Product's slug after creation, subject to the same
     * validation as construction (assertValidSlug()). Calling this with
     * the exact current value is a harmless no-op: it returns immediately
     * without even re-running validation, so it can never fail on an
     * already-valid, unchanged slug.
     */
    public function changeSlug(string $newSlug): void
    {
        if ($newSlug === $this->slug) {
            return;
        }

        self::assertValidSlug($newSlug);
        $this->slug = $newSlug;
    }

    public function brandId(): ?string
    {
        return $this->brandId;
    }

    /**
     * Sets or clears this Product's brand. A cross-domain-by-id
     * reference only — Catalog does not verify the referenced Brand
     * actually exists, same posture EasyCo\Promotions\PromotionScope
     * takes toward the ids it references. Passing null is a valid,
     * meaningful "remove this product's brand" operation, not an error.
     */
    public function assignBrand(?string $brandId): void
    {
        $this->brandId = $brandId;
    }

    public function seasonId(): ?string
    {
        return $this->seasonId;
    }

    /**
     * Sets or clears this Product's season — byte-for-byte the same
     * shape as assignBrand() above, same reasoning: a cross-domain-by-id
     * reference only, no existence check, null is a valid "remove this
     * product's season" operation.
     */
    public function assignSeason(?string $seasonId): void
    {
        $this->seasonId = $seasonId;
    }

    public function productGroupId(): ?string
    {
        return $this->productGroupId;
    }

    /**
     * Sets or clears this Product's group — byte-for-byte the same
     * shape as assignSeason() above, same reasoning: a cross-domain-by-id
     * reference only, no existence check, null is a valid "remove this
     * product's group" operation.
     */
    public function assignProductGroup(?string $productGroupId): void
    {
        $this->productGroupId = $productGroupId;
    }

    public function description(): ?string
    {
        return $this->description;
    }

    /**
     * Sets or clears this Product's description. Passing null is a
     * valid, meaningful "clear the description" operation, not an
     * error — same posture as assignBrand()/assignSeason() above. No
     * validation beyond the string|null type itself: unlike name/
     * baseSku/slug, an empty or missing description is always a valid
     * state (it is simply not shown), never an invariant violation.
     */
    public function changeDescription(?string $newDescription): void
    {
        $this->description = $newDescription;
    }

    public function type(): ProductType
    {
        return $this->type;
    }

    public function status(): ProductStatus
    {
        return $this->status;
    }

    /**
     * DRAFT/ARCHIVED -> ACTIVE. Guarded for a VARIABLE product only: a
     * SIMPLE product's single Universal variation always exists from
     * the moment createSimple() runs (it is never deleted, only
     * archived alongside the whole product elsewhere), so this branch
     * can structurally never fire for one. A VARIABLE product with no
     * variations at all, or only ARCHIVED ones, would put an empty
     * listing in front of customers — see
     * CannotPublishEmptyVariableProductException's own docblock.
     * Idempotent: calling this while already ACTIVE simply re-asserts
     * the same status (still subject to the same guard).
     */
    public function publish(): void
    {
        if ($this->type === ProductType::VARIABLE && ! $this->hasAnyNonArchivedStandardVariation()) {
            throw CannotPublishEmptyVariableProductException::forProduct($this);
        }

        $this->status = ProductStatus::ACTIVE;
    }

    /**
     * Any status -> DRAFT. Unconditional: taking a Product offline back
     * to draft is always safe regardless of its variations, unlike
     * publish() — idempotent from DRAFT itself too.
     */
    public function markAsDraft(): void
    {
        $this->status = ProductStatus::DRAFT;
    }

    /**
     * Any status -> ARCHIVED. Unconditional, same reasoning as
     * markAsDraft() — idempotent from ARCHIVED itself too. Deliberately
     * does not cascade to this Product's own Variations (unlike
     * forceConvertToSimple(), which archives them as part of a type
     * change) — archiving the Product record itself and archiving its
     * individual Variations are separate operations left to the caller.
     */
    public function archive(): void
    {
        $this->status = ProductStatus::ARCHIVED;
    }

    /**
     * True if this Product has at least one STANDARD variation whose
     * status is not ARCHIVED — the "has something sellable" check
     * publish() relies on. A separate, purpose-built helper from
     * assertAxisChangeIsSafe()'s own local live-STANDARD-variation
     * collection (built inline there for the directional axis-change
     * guard, §3.17 — a different concern with a different shape: it
     * also needs the actual variation id list, not just a boolean) and
     * from forceConvertToSimple()'s own inline STANDARD-and-not-ARCHIVED
     * loop (which mutates rather than reports) — no existing helper
     * already matched this exact boolean check, so this is new, not a
     * duplicate of one.
     */
    private function hasAnyNonArchivedStandardVariation(): bool
    {
        foreach ($this->variations as $variation) {
            if ($variation->type() === VariationType::STANDARD && $variation->status() !== VariationStatus::ARCHIVED) {
                return true;
            }
        }

        return false;
    }

    public function catalogVisibility(): CatalogVisibility
    {
        return $this->catalogVisibility;
    }

    public function setCatalogVisibility(CatalogVisibility $visibility): void
    {
        // Deliberately no coupling to sellability here — a HIDDEN product
        // may still have purchasable variations for POS / direct-order use.
        $this->catalogVisibility = $visibility;
    }

    public function isFeatured(): bool
    {
        return $this->isFeatured;
    }

    public function setFeatured(bool $featured): void
    {
        $this->isFeatured = $featured;
    }

    /** @return Variation[] */
    public function variations(): array
    {
        return array_values($this->variations);
    }

    public function universalVariation(): ?Variation
    {
        if ($this->type !== ProductType::SIMPLE) {
            return null;
        }

        foreach ($this->variations as $variation) {
            if ($variation->type() === VariationType::UNIVERSAL) {
                return $variation;
            }
        }

        return null;
    }

    /**
     * Declares (replacing any previous declaration) which attributes are
     * this VARIABLE product's variation axes, and which values are
     * enabled for each. This is the domain-layer equivalent of the
     * merchant's catalog_product_attributes(is_variation_axis=true) +
     * catalog_product_axis_values choices, and is what
     * addStandardVariation() / changeVariationCombination() validate
     * every combination against — see catalog-domain-design.md
     * §"Variation attribute validation".
     *
     * Deliberately a full replace, not an incremental add, to keep v1's
     * mental model simple: re-declare the whole axis set whenever it
     * changes. Existing Variations are not retroactively re-validated
     * against a new declaration — that is a merchant-workflow concern
     * (e.g. warning about now-orphaned combinations) intentionally left
     * to the application layer, not this aggregate.
     *
     * GUARD (catalog-domain-design.md §3.17 — DIRECTIONAL, not a
     * blanket refusal): assertAxisChangeIsSafe() compares the proposed
     * set against the current one and against every LIVE (non-ARCHIVED)
     * STANDARD variation. Re-declaring an identical set is always a
     * no-op; adding a brand-new value to an existing axis is always
     * safe; removing an axis or a value, or introducing a new axis, is
     * refused only while it would actually orphan a live variation's
     * combination — never because of an ARCHIVED one. See
     * assertAxisChangeIsSafe()'s own docblock for the full rule table
     * and UnsafeAxisRedeclarationException's docblock for what each of
     * its three factories means.
     *
     * @param VariationAxis[] $axes
     */
    public function declareVariationAxes(array $axes): void
    {
        if ($this->type !== ProductType::VARIABLE) {
            throw new \LogicException('Only a VARIABLE product can declare variation axes.');
        }

        $byDefinitionId = [];
        foreach ($axes as $axis) {
            $definitionId = $axis->attributeDefinitionId();
            if (isset($byDefinitionId[$definitionId])) {
                throw new \LogicException(
                    "Attribute definition \"{$definitionId}\" was declared as a variation axis more than once."
                );
            }
            $byDefinitionId[$definitionId] = $axis;
        }

        $this->assertAxisChangeIsSafe($byDefinitionId);
        $this->variationAxes = $byDefinitionId;
    }

    /**
     * The directional compatibility check behind declareVariationAxes()'s
     * guard — catalog-domain-design.md §3.17. $newAxesByDefinitionId is
     * the already-validated (SELECT-only, no duplicate definition), keyed-
     * by-attribute_definition_id map about to replace $this->variationAxes.
     * Only LIVE (type STANDARD && status !== VariationStatus::ARCHIVED)
     * variations are ever considered "at risk" — an ARCHIVED variation is
     * a historical record that is never re-validated against a changing
     * axis declaration, and its own combination rows are never touched by
     * one; see restoreArchivedVariation() for the fail-loud check that
     * applies instead, at the point someone actually tries to bring an
     * archived variation back.
     *
     * Rules, evaluated in this order — the first one that matches decides
     * the WHOLE operation (this does not attempt to collect every
     * simultaneous violation across a submission that trips more than one
     * rule for different definitions at once; the caller gets the first
     * one found, fixes it, and resubmits):
     *
     *   R1. The new set is IDENTICAL to the current one (same declared
     *       attribute_definition_id keys, and per definition the same
     *       allowed-value id set, order-insensitive both times) => ALLOW
     *       unconditionally, even with live variations — this is what
     *       keeps Product::reconstituteFromStorage()-style reloads and a
     *       plain admin re-save harmless.
     *   R2. A currently-declared attribute_definition_id is absent from
     *       the new set (an axis is being REMOVED) => refused while any
     *       live STANDARD variation exists. assertValidCombination()
     *       requires every declared axis to be supplied by every
     *       variation, so if any live variation exists at all, it
     *       necessarily has a value for every currently-declared axis —
     *       removing one would make it an illegal partial combination.
     *   R3. The new set introduces an attribute_definition_id this
     *       Product never declared before (an axis is being ADDED) =>
     *       refused while any live STANDARD variation exists, for the
     *       mirror-image reason: no existing live variation can possibly
     *       have a value for a genuinely new axis, and v1 has no
     *       migration path that invents one for an existing combination.
     *   R4. For a definition present in BOTH sets, one or more currently-
     *       enabled value ids are absent from the new set (values are
     *       being REMOVED from an otherwise-kept axis) => refused only if
     *       at least one live variation's own attributeAssignments()
     *       actually uses one of those specific removed values — unlike
     *       R2/R3, this one really does check per-variation usage, since
     *       the axis itself is being kept and most of its other values
     *       may still be perfectly fine.
     *   R5. Otherwise — identical axes with a pure value ADDITION, or
     *       removing an axis/value that no LIVE variation depends on
     *       (including a Product with zero live variations at all) =>
     *       ALLOW.
     *
     * @param array<string, VariationAxis> $newAxesByDefinitionId
     */
    private function assertAxisChangeIsSafe(array $newAxesByDefinitionId): void
    {
        $currentAxes = $this->variationAxes;

        if ($this->axisSetsAreIdentical($currentAxes, $newAxesByDefinitionId)) {
            return;
        }

        $liveStandardVariations = [];
        foreach ($this->variations as $variation) {
            if ($variation->type() === VariationType::STANDARD && $variation->status() !== VariationStatus::ARCHIVED) {
                $liveStandardVariations[] = $variation;
            }
        }

        $liveVariationIds = array_map(
            static fn (Variation $variation): string => $variation->id() ?? '(unsaved)',
            $liveStandardVariations
        );

        // R2: a currently-declared axis is absent from the new set.
        foreach (array_keys($currentAxes) as $definitionId) {
            $definitionId = (string) $definitionId;

            if (isset($newAxesByDefinitionId[$definitionId])) {
                continue;
            }

            if ($liveVariationIds !== []) {
                throw UnsafeAxisRedeclarationException::becauseLiveVariationsWouldLoseAnAxis(
                    $this->id ?? '(unsaved)',
                    $definitionId,
                    $liveVariationIds
                );
            }
        }

        // R3: the new set introduces an axis not currently declared.
        foreach (array_keys($newAxesByDefinitionId) as $definitionId) {
            $definitionId = (string) $definitionId;

            if (isset($currentAxes[$definitionId])) {
                continue;
            }

            if ($liveVariationIds !== []) {
                throw UnsafeAxisRedeclarationException::becauseNewAxisWouldInvalidateLiveVariations(
                    $this->id ?? '(unsaved)',
                    $definitionId,
                    $liveVariationIds
                );
            }
        }

        // R4: a definition present in both sets had one or more of its
        // allowed values removed, and a live variation actually uses one.
        foreach ($currentAxes as $definitionId => $currentAxis) {
            $newAxis = $newAxesByDefinitionId[$definitionId] ?? null;
            if ($newAxis === null) {
                // Absent entirely from the new set — R2's concern, not
                // this one (and if we reached here, R2 already allowed it).
                continue;
            }

            $removedValueIds = array_values(array_diff($currentAxis->allowedValueIds(), $newAxis->allowedValueIds()));
            if ($removedValueIds === []) {
                continue;
            }

            $dependentVariationIds = [];
            foreach ($liveStandardVariations as $variation) {
                $assignments = $variation->attributeAssignments();
                $usedValueId = isset($assignments[$definitionId]) ? (string) $assignments[$definitionId] : null;

                if ($usedValueId !== null && in_array($usedValueId, $removedValueIds, true)) {
                    $dependentVariationIds[] = $variation->id() ?? '(unsaved)';
                }
            }

            if ($dependentVariationIds !== []) {
                throw UnsafeAxisRedeclarationException::becauseLiveVariationsUseRemovedValues(
                    $this->id ?? '(unsaved)',
                    $definitionId,
                    $removedValueIds,
                    $dependentVariationIds
                );
            }
        }

        // R5: nothing above tripped — allow.
    }

    /**
     * "Identical set" per assertAxisChangeIsSafe()'s own R1: same
     * declared attribute_definition_id keys AND, per definition, the
     * same allowed-value id set — the order of axes and of values must
     * never matter, only real set membership.
     *
     * @param array<string, VariationAxis> $currentAxes
     * @param array<string, VariationAxis> $newAxes
     */
    private function axisSetsAreIdentical(array $currentAxes, array $newAxes): bool
    {
        $currentDefinitionIds = $this->normalizedIdSet(array_map(strval(...), array_keys($currentAxes)));
        $newDefinitionIds = $this->normalizedIdSet(array_map(strval(...), array_keys($newAxes)));

        if ($currentDefinitionIds !== $newDefinitionIds) {
            return false;
        }

        foreach ($currentAxes as $definitionId => $currentAxis) {
            $newAxis = $newAxes[$definitionId];

            $currentValueIds = $this->normalizedIdSet($currentAxis->allowedValueIds());
            $newValueIds = $this->normalizedIdSet($newAxis->allowedValueIds());

            if ($currentValueIds !== $newValueIds) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param string[] $ids
     * @return string[]
     */
    private function normalizedIdSet(array $ids): array
    {
        $unique = array_values(array_unique($ids));
        sort($unique, SORT_STRING);

        return $unique;
    }

    /** @return VariationAxis[] */
    public function variationAxes(): array
    {
        return array_values($this->variationAxes);
    }

    /**
     * True if $definition is currently declared as one of this
     * Product's variation axes — the same "is one or the other, never
     * both" check setDescriptiveAttribute() below relies on (§4.3's
     * schema comment: "per-product: descriptive OR axis").
     */
    public function hasVariationAxis(AttributeDefinition $definition): bool
    {
        return isset($this->variationAxes[(string) $definition->id()]);
    }

    /**
     * Sets a descriptive (non-axis) value for $definition on this
     * Product — catalog-domain-design.md §3.11. Keyed internally by
     * attribute_definition_id, the same convention $variationAxes
     * already uses (see that property's own docblock for why this
     * deviates from §3.11's own — incorrect — "keyed by code()" text).
     *
     * Validation, in this order:
     *  1. $definition must not currently be one of this Product's
     *     declared variation axes — the same underlying
     *     catalog_product_attributes row is one or the other, never
     *     both.
     *  2. SELECT: $value must be an AttributeValue belonging to
     *     $definition.
     *  3. TEXT/NUMBER/BOOLEAN: $value must be a plain string.
     *  4. MULTISELECT: unconditionally rejected — still explicitly
     *     deferred (§6), not silently accepted as if it worked.
     */
    public function setDescriptiveAttribute(AttributeDefinition $definition, string|AttributeValue $value): void
    {
        if ($this->hasVariationAxis($definition)) {
            throw new \InvalidArgumentException(
                "Attribute definition \"{$definition->code()}\" is currently declared as a variation axis ".
                'of this Product and cannot also be set as a descriptive attribute.'
            );
        }

        $type = $definition->type();

        if ($type === AttributeType::MULTISELECT) {
            throw new \InvalidArgumentException(
                "Attribute definition \"{$definition->code()}\" is MULTISELECT-typed — true multiselect ".
                'descriptive attributes are not supported yet (catalog-domain-design.md §6).'
            );
        }

        if ($type === AttributeType::SELECT) {
            if (! $value instanceof AttributeValue) {
                throw new \InvalidArgumentException(
                    "Attribute definition \"{$definition->code()}\" is SELECT-typed and requires an ".
                    'AttributeValue, not a plain string.'
                );
            }

            if ($value->attributeDefinitionId() !== $definition->id()) {
                throw new \InvalidArgumentException(
                    "The given AttributeValue does not belong to attribute definition \"{$definition->code()}\"."
                );
            }
        } elseif (! is_string($value)) {
            throw new \InvalidArgumentException(
                "Attribute definition \"{$definition->code()}\" is {$type->value}-typed and requires a plain ".
                'string value, not an AttributeValue.'
            );
        }

        $this->descriptiveAttributes[(string) $definition->id()] = $value;
    }

    /** @return array<string, string|AttributeValue> keyed by attribute_definition_id */
    public function descriptiveAttributes(): array
    {
        return $this->descriptiveAttributes;
    }

    /**
     * The inverse of setDescriptiveAttribute() — catalog-domain-
     * design.md §3.13. Idempotent: calling this for a definition that
     * was never set on this Product at all (no descriptive value, no
     * axis) is a no-op, not an error, same "no invariant violated by
     * doing this twice" reasoning Staff::deactivate() already
     * established — unset() on a key that was never present is already
     * a harmless no-op in PHP, so no explicit isset() guard is needed
     * to get that behavior.
     *
     * Guarded against axis usage — see
     * CannotRemoveVariationAxisAttributeException's own docblock for
     * why: a variation axis in real use has real Variation rows
     * depending on it, and this method only ever touches
     * is_variation_axis=false rows.
     */
    public function removeDescriptiveAttribute(AttributeDefinition $definition): void
    {
        if ($this->hasVariationAxis($definition)) {
            throw CannotRemoveVariationAxisAttributeException::forDefinition($definition->code());
        }

        unset($this->descriptiveAttributes[(string) $definition->id()]);
    }

    /**
     * Adds a STANDARD variation for the given axis/value combination.
     *
     * Two independent layers of protection, both required:
     *  1. Combination VALIDITY (this method, via assertValidCombination):
     *     every supplied attribute must be a declared axis of this
     *     Product, every declared axis must be supplied exactly once, and
     *     every value must be one the merchant enabled for that axis.
     *  2. Combination UNIQUENESS: an in-memory check here for a fast,
     *     friendly failure when the duplicate is already loaded in this
     *     aggregate instance, backed by the real, race-condition-safe
     *     guarantee — the DB UNIQUE(product_id, attribute_signature)
     *     index (see VariationSignature and the design doc). The
     *     in-memory check is not a substitute for the DB constraint.
     *
     * ARCHIVED-VARIATION REVIVAL: if an ARCHIVED variation of this Product
     * already occupies this exact attribute_signature (e.g. the merchant
     * archived Color:Black/Size:M and is now re-adding that same
     * combination), this method does NOT create a new row/object for it.
     * It instead transitions that exact Variation back to DRAFT via
     * Variation::reviveFromArchive(), keeping its original id/sku/barcode
     * untouched — the $sku argument passed here is deliberately ignored in
     * that case (see the branch below for why). A revived variation still
     * occupies exactly the one (product_id, attribute_signature) slot it
     * always did, so this never bypasses the DB uniqueness guarantee — it
     * simply avoids a redundant new identity for a combination the product
     * already has on file.
     *
     * @param array<int|string, int|string> $axisValueIdsByAttributeDefinitionId
     */
    public function addStandardVariation(array $axisValueIdsByAttributeDefinitionId, string $sku): Variation
    {
        if ($this->type !== ProductType::VARIABLE) {
            throw new \LogicException('Cannot add a STANDARD variation to a SIMPLE product.');
        }

        $this->assertValidCombination($axisValueIdsByAttributeDefinitionId);

        $signature = VariationSignature::forCombination($axisValueIdsByAttributeDefinitionId);

        $archived = $this->findArchivedVariationBySignature($signature);
        if ($archived !== null) {
            // Reusing the archived variation's own identity is the whole
            // point of reviving it — assigning it the freshly-supplied
            // $sku would defeat that (and could collide with the sku of
            // whatever the merchant meant to create instead). The caller
            // gets back the revived Variation and can read its actual sku
            // via sku() if it needs to know what was kept.
            $archived->reviveFromArchive();

            return $archived;
        }

        $this->assertSignatureNotAlreadyUsed($signature);

        $variation = new Variation(
            id: null,
            productId: $this->id ?? '',
            type: VariationType::STANDARD,
            status: VariationStatus::DRAFT,
            attributeAssignments: $axisValueIdsByAttributeDefinitionId,
            attributeSignature: $signature,
            sku: $sku,
        );

        // Keyed by object identity until persisted and assigned a real id.
        $this->variations[spl_object_id($variation)] = $variation;

        return $variation;
    }

    /**
     * Removes a STANDARD variation from this aggregate — the domain half
     * of catalog-domain-design.md §3.19's variation deletion (G-D2).
     *
     * THIS DELETES NOTHING, AND THAT IS THE POINT. It only detaches the
     * variation from the in-memory collection, so a caller can go on to
     * re-declare axes and generate replacements in the same instance.
     * `EloquentProductRepository::save()` upserts the variations it is
     * given and has no delete path at all, so "removed from the
     * aggregate" and "row gone" stay two separately-authorized steps —
     * the physical delete is the one that needs the cross-domain history
     * check, and it must not be reachable through a plain save().
     *
     * The two guards here are the ones this aggregate can actually
     * enforce: the variation must belong to this Product (§3.7's own
     * ownership rule), and it must be STANDARD — a UNIVERSAL variation is
     * deleted only together with its Product (G-D2). The history and
     * stock checks are deliberately NOT here: Catalog may never query
     * `operational_sales_sale_lines` or `stock_levels` (CLAUDE.md rule 1,
     * operational-sales-domain-design.md §1). They live in
     * App\Services\CatalogDeletion, which is the only caller that pairs
     * this operation with an actual delete.
     */
    public function removeStandardVariation(Variation $variation): void
    {
        $key = array_search($variation, $this->variations, true);

        if ($key === false) {
            throw new \LogicException('This Variation does not belong to this Product.');
        }

        if ($variation->type() !== VariationType::STANDARD) {
            throw new \LogicException(
                'Only a STANDARD variation can be removed on its own; a UNIVERSAL variation is only '.
                'ever deleted together with its Product.'
            );
        }

        unset($this->variations[$key]);
    }

    private function findArchivedVariationBySignature(VariationSignature $signature): ?Variation
    {
        foreach ($this->variations as $existing) {
            if ($existing->status() === VariationStatus::ARCHIVED
                && $existing->attributeSignature()->equals($signature)) {
                return $existing;
            }
        }

        return null;
    }

    /**
     * The EXPLICIT, merchant-facing "bring this archived variation back"
     * operation — catalog-domain-design.md §3.17. This method and
     * addStandardVariation()'s own archived-revival branch (via
     * findArchivedVariationBySignature() above) are the ONLY two callers
     * of Variation::reviveFromArchive() anywhere in this codebase:
     * addStandardVariation()'s is the IMPLICIT case ("re-adding this
     * exact combination reuses its identity", §3.9 — triggered merely by
     * re-submitting the same axis values, no explicit "restore" intent
     * required), while this one is the explicit operation of picking a
     * specific, already-known archived Variation and asking for it back
     * directly.
     *
     * No uniqueness/signature check here, unlike addStandardVariation():
     * flipping the status of an EXISTING row can never create a
     * duplicate signature — the DB UNIQUE(product_id, attribute_signature)
     * index (§3.1) remains the sole authoritative guarantee, completely
     * unaffected by this method.
     *
     * $variation's id/sku/barcode/attributeAssignments()/
     * attributeSignature() are left completely untouched — the only
     * thing that changes is status (ARCHIVED -> DRAFT, via
     * reviveFromArchive() itself, step 5 below). is_visible/
     * is_purchasable deliberately STAY false: Variation::archive() forced
     * both false when this variation was retired, and revival does not
     * silently restore them — the merchant re-enables them explicitly
     * afterward (e.g. activate(), which also flips status to ACTIVE).
     *
     * Validation, in order:
     *  1. $variation must already belong to this Product.
     *  2. Only a STANDARD variation can be restored — a UNIVERSAL
     *     variation is never customer-selectable and has no "restore"
     *     concept.
     *  3. $variation must actually be ARCHIVED — mirrors
     *     reviveFromArchive()'s own guard, checked here first for a
     *     clearer, Product-level error before ever reaching it.
     *  4. The archived variation's CURRENT attributeAssignments() must
     *     still validate against this Product's CURRENT declared axes
     *     (assertValidCombination(), unchanged, reused as-is) — the
     *     fail-loud check for axes that drifted since this variation was
     *     archived (assertAxisChangeIsSafe() deliberately never blocks an
     *     axis change on an ARCHIVED variation's behalf — see that
     *     method's own docblock — so THIS is where that risk is finally
     *     checked, at the point someone actually tries to bring it back).
     *     A resulting InvalidVariationAxisException is translated into
     *     the more specific VariationNotRestorableException.
     *  5. Variation::reviveFromArchive().
     */
    public function restoreArchivedVariation(Variation $variation): void
    {
        if (! in_array($variation, $this->variations, true)) {
            throw new \LogicException('This Variation does not belong to this Product.');
        }

        if ($variation->type() !== VariationType::STANDARD) {
            throw new \LogicException('Only a STANDARD variation can be restored from the archive.');
        }

        if ($variation->status() !== VariationStatus::ARCHIVED) {
            throw new \LogicException('restoreArchivedVariation() only applies to an ARCHIVED variation.');
        }

        try {
            $this->assertValidCombination($variation->attributeAssignments());
        } catch (InvalidVariationAxisException $e) {
            throw VariationNotRestorableException::becauseItsCombinationIsNoLongerValid(
                $variation->id() ?? '(unsaved)',
                $variation->sku(),
                $e->getMessage()
            );
        }

        $variation->reviveFromArchive();
    }

    /**
     * The single, atomic operation for changing an existing STANDARD
     * variation's defining combination (e.g. Color:Black/Size:M ->
     * Color:Red/Size:M). Validates the new combination against the
     * declared axes, checks it doesn't collide with another existing
     * variation, computes the new signature, and swaps both assignments
     * and signature together via Variation::replaceCombination() so they
     * can never end up inconsistent with each other — see
     * catalog-domain-design.md §"Atomic variation combination changes".
     *
     * $variation must already belong to this Product (enforced below);
     * callers get it from $product->variations(), not constructed
     * independently.
     *
     * @param array<int|string, int|string> $newAxisValueIdsByAttributeDefinitionId
     */
    public function changeVariationCombination(
        Variation $variation,
        array $newAxisValueIdsByAttributeDefinitionId
    ): void {
        if (! in_array($variation, $this->variations, true)) {
            throw new \LogicException('This Variation does not belong to this Product.');
        }

        if ($variation->type() !== VariationType::STANDARD) {
            throw new \LogicException('Only a STANDARD variation has a mutable attribute combination.');
        }

        $this->assertValidCombination($newAxisValueIdsByAttributeDefinitionId);

        $newSignature = VariationSignature::forCombination($newAxisValueIdsByAttributeDefinitionId);
        $this->assertSignatureNotAlreadyUsed($newSignature, excluding: $variation);

        // Only mutate the Variation after every validation above has
        // already succeeded — a failed validation must leave the
        // variation completely untouched (no partial update).
        $variation->replaceCombination($newAxisValueIdsByAttributeDefinitionId, $newSignature);
    }

    /**
     * Validates a candidate combination against this Product's declared
     * axes:
     *   - every supplied attribute_definition_id must be a declared axis
     *   - every declared axis must be supplied (no partial combinations)
     *   - every supplied value must be one the merchant enabled for its axis
     *
     * Note that "duplicate axis assignment" (e.g. assigning two different
     * values to Color at once) is structurally impossible with this
     * method's input shape — a PHP array cannot hold two values under the
     * same key — rather than something validated at runtime. See
     * ProductStandardVariationTest for a test documenting this guarantee.
     *
     * @param array<int|string, int|string> $axisValueIdsByAttributeDefinitionId
     */
    private function assertValidCombination(array $axisValueIdsByAttributeDefinitionId): void
    {
        if ($axisValueIdsByAttributeDefinitionId === []) {
            throw InvalidVariationAxisException::missingValueForAxis('(none supplied)');
        }

        $supplied = $this->normalizeKeysToString($axisValueIdsByAttributeDefinitionId);

        foreach ($supplied as $attributeDefinitionId => $attributeValueId) {
            $axis = $this->variationAxes[$attributeDefinitionId] ?? null;
            if ($axis === null) {
                throw InvalidVariationAxisException::axisNotDeclaredForProduct($attributeDefinitionId);
            }

            if (! $axis->isAllowedValueId((string) $attributeValueId)) {
                throw InvalidVariationAxisException::valueNotAllowedForAxis($attributeDefinitionId, (string) $attributeValueId);
            }
        }

        foreach ($this->variationAxes as $definitionId => $axis) {
            if (! array_key_exists($definitionId, $supplied)) {
                throw InvalidVariationAxisException::missingValueForAxis($axis->attributeDefinitionCode());
            }
        }
    }

    /** @param array<int|string, int|string> $map */
    private function normalizeKeysToString(array $map): array
    {
        $normalized = [];
        foreach ($map as $key => $value) {
            $normalized[(string) $key] = $value;
        }

        return $normalized;
    }

    private function assertSignatureNotAlreadyUsed(VariationSignature $signature, ?Variation $excluding = null): void
    {
        foreach ($this->variations as $existing) {
            if ($excluding !== null && $existing === $excluding) {
                continue;
            }

            if ($existing->attributeSignature()->equals($signature)) {
                throw DuplicateVariationCombinationException::forSignature($this->id ?? '(unsaved)', $signature->value());
            }
        }
    }

    /**
     * Called by the repository after a Variation has been persisted and
     * assigned a real id, so the aggregate's in-memory collection is keyed
     * consistently.
     */
    public function reindexVariationAfterPersist(Variation $variation): void
    {
        foreach ($this->variations as $key => $candidate) {
            if ($candidate === $variation) {
                unset($this->variations[$key]);
                $this->variations[$variation->id()] = $variation;

                return;
            }
        }
    }

    /**
     * SIMPLE -> VARIABLE.
     *
     * The Universal variation is never deleted: it is archived (never
     * customer-selectable to begin with, and now also never purchasable),
     * preserving its id for any historical reference that may already
     * point at it, while the product starts accumulating real STANDARD
     * variations.
     */
    public function changeToVariable(): void
    {
        if ($this->type === ProductType::VARIABLE) {
            return;
        }

        $universal = $this->universalVariation();
        if ($universal !== null) {
            $universal->archive();
        }

        $this->type = ProductType::VARIABLE;
    }

    /**
     * VARIABLE -> SIMPLE, the safe/guarded path.
     *
     * Refuses whenever the product has ever had a STANDARD variation
     * created, because Catalog cannot see whether Orders, POS or
     * Inventory already reference that variation's id — see
     * UnsafeProductTypeTransitionException and the design doc §4.
     *
     * On success, creates a fresh Universal variation (the previous one,
     * if any, stays archived and untouched).
     */
    public function attemptConvertToSimple(): void
    {
        if ($this->type === ProductType::SIMPLE) {
            return;
        }

        $hasAnyStandardVariation = false;
        foreach ($this->variations as $variation) {
            if ($variation->type() === VariationType::STANDARD) {
                $hasAnyStandardVariation = true;

                break;
            }
        }

        if ($hasAnyStandardVariation) {
            throw UnsafeProductTypeTransitionException::becauseStandardVariationsExist($this->id ?? '(unsaved)');
        }

        $this->type = ProductType::SIMPLE;
        $fresh = $this->newUniversalVariation();
        $this->variations[spl_object_id($fresh)] = $fresh;
    }

    /**
     * VARIABLE -> SIMPLE, the explicit, unsafe escape hatch.
     *
     * Named and shaped so it can never be reached accidentally: no default
     * arguments, requires the caller to have already verified (outside
     * Catalog's boundary, since Catalog cannot see Orders/POS/Inventory)
     * that no external system references the STANDARD variations about to
     * be archived. All existing STANDARD variations are archived — never
     * deleted — and a fresh Universal variation is created.
     */
    public function forceConvertToSimple(bool $iHaveVerifiedNoExternalReferencesExist): void
    {
        if (! $iHaveVerifiedNoExternalReferencesExist) {
            throw new \InvalidArgumentException(
                'forceConvertToSimple() requires explicit confirmation that no external references exist.'
            );
        }

        foreach ($this->variations as $variation) {
            if ($variation->type() === VariationType::STANDARD && $variation->status() !== VariationStatus::ARCHIVED) {
                $variation->archive();
            }
        }

        $this->type = ProductType::SIMPLE;
        $fresh = $this->newUniversalVariation();
        $this->variations[spl_object_id($fresh)] = $fresh;
    }
}
