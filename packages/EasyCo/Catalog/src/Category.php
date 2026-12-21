<?php

namespace EasyCo\Catalog;

use InvalidArgumentException;
use LogicException;

/**
 * A merchant-managed product category, optionally nested under a parent
 * Category — a simple, standalone, non-Product-owned lookup entity, same
 * shape as AttributeDefinition (plain public constructor, no
 * reconstituteFromStorage() distinction). Domain + persistence layer
 * only for now: not yet wired into Product, no HTTP surface yet.
 *
 * NO SELF-REFERENCE CYCLE VALIDATION AT THIS LAYER FOR V1 — deliberately.
 * catalog_categories.parent_id's nullOnDelete() FK is the only real-world
 * safety net right now; a fuller category hierarchy (cycle detection,
 * depth limits, etc.) is explicitly deferred per
 * catalog-domain-design.md §6. Not this prompt's scope to add.
 */
final class Category
{
    public function __construct(
        private ?string $id,
        private ?string $parentId,
        private string $name,
        private string $slug,
        private ?string $pictureMediaAssetId = null,
        private ?string $headerBlockId = null,
    ) {
        self::assertValidName($name);
        self::assertValidSlug($slug);
    }

    private static function assertValidName(string $name): void
    {
        if ($name === '') {
            throw new InvalidArgumentException('Category name must not be empty.');
        }
    }

    /**
     * Mirrors Product::assertValidSlug() verbatim — see Brand::
     * assertValidSlug()'s own docblock for why this is duplicated per
     * class rather than shared.
     */
    private static function assertValidSlug(string $slug): void
    {
        if (preg_match('/^[\p{Ll}\p{M}\d]+(-[\p{Ll}\p{M}\d]+)*$/u', $slug) !== 1) {
            throw new InvalidArgumentException(
                "Category slug \"{$slug}\" is invalid: it must contain only lowercase letters ".
                '(any script), combining marks, digits, and single hyphens between segments — '.
                'no leading, trailing, or consecutive hyphens, and it must not be empty.'
            );
        }
    }

    public function id(): ?string
    {
        return $this->id;
    }

    public function assignId(string $id): void
    {
        if ($this->id !== null) {
            throw new LogicException('Category already has an id; assignId() is a one-time operation.');
        }

        $this->id = $id;
    }

    public function parentId(): ?string
    {
        return $this->parentId;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function slug(): string
    {
        return $this->slug;
    }

    public function rename(string $newName): void
    {
        self::assertValidName($newName);
        $this->name = $newName;
    }

    public function changeSlug(string $newSlug): void
    {
        self::assertValidSlug($newSlug);
        $this->slug = $newSlug;
    }

    /**
     * No cycle detection here — matches this class's own constructor,
     * which already has none (see this class's docblock: deliberately
     * deferred per catalog-domain-design.md §6). Not this method's job
     * to add validation the constructor itself doesn't have.
     */
    public function changeParent(?string $newParentId): void
    {
        $this->parentId = $newParentId;
    }

    /** CT-1: the id of the picture in the media library (a plain string: no dependency on EasyCo\Media, as Brand's logo). */
    public function pictureMediaAssetId(): ?string
    {
        return $this->pictureMediaAssetId;
    }

    public function setPicture(string $mediaAssetId): void
    {
        if ($mediaAssetId === '') {
            throw new InvalidArgumentException('A Category\'s picture media asset id must not be empty.');
        }

        $this->pictureMediaAssetId = $mediaAssetId;
    }

    /** Only detaches: the picture stays in the library. */
    public function removePicture(): void
    {
        $this->pictureMediaAssetId = null;
    }

    /**
     * VAL-4d.2 (CD-1b): the id of the HTML block shown above this category's list («Блок отгоре»): a plain string, no dependency on the content
     * blocks (as the picture's media asset id). Written with the rest of the category by the repository's save(); that the block exists is
     * the admin form's check (and the column's foreign key).
     */
    public function headerBlockId(): ?string
    {
        return $this->headerBlockId;
    }

    public function setHeaderBlock(string $blockId): void
    {
        if ($blockId === '') {
            throw new InvalidArgumentException('A Category\'s header block id must not be empty.');
        }

        $this->headerBlockId = $blockId;
    }

    public function removeHeaderBlock(): void
    {
        $this->headerBlockId = null;
    }
}
