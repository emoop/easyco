<?php

namespace App\Storefront\Home;

use App\Content\HtmlBlocks\HtmlBlockPictures;
use App\Storefront\Design\FieldKinds;

/**
 * Validates the home layout and returns it NORMALISED (HP-1). It runs on «Приложи» (the admin), when the layout is compiled and again every time the storefront reads the compiled copy: an unknown key, a
 * type that is not in the catalog, more than 12 sections, a spacing outside the closed list, a bad heading level, a text over 120 characters or with HTML, or an HTML block that is not chosen is REFUSED
 * (the page then prints the old home page). Paths: `spacing`, `sections` (the list as a whole), `sections.{i}` (one section), `sections.{i}.settings.{name}`.
 */
final class HomeValidator
{
    /** @var array<string, string> */
    private array $errors = [];

    /** P3: validating a listing page's template (the «Съдържание» zone): the carousel is limited to CONTENT_CAROUSEL_KINDS and may have the source `current` */
    private bool $content = false;

    /** P4: the source a content mode adds (`current` for a listing template, `similar` for a product page's slot) */
    private array $extra = [];

    /** @var array<string, true> HP-2: the paths of an image grid's settings: a bad value there falls back to its own default (the other settings stay), so READING the layout does not refuse it for them */
    private array $soft = [];

    /** @var array<string, int> DES-CONT: the product grids, carousels and heroes seen so far, in the list AND inside containers (their limits are the page's) */
    private array $seen = ['product_grid' => 0, 'carousel' => 0, 'hero' => 0];

    /**
     * @param  array<string, mixed>  $layout
     * @return array{0: array{spacing: string, sections: list<array{type: string, settings: array<string, mixed>}>}, 1: array<string, string>} the normalised layout and the messages by path
     */
    public static function validate(array $layout, bool|string $content = false): array
    {
        $validator = new self;
        $validator->content = $content !== false;
        $validator->extra = HomeCatalog::extraSources($content);
        $clean = $validator->layout($layout);

        return [$clean, $validator->errors];
    }

    /**
     * HP-2: the same as validate(), for READING a stored layout: an image grid's bad value is replaced by its default (validate() reports it, the page must still print the other settings), so only the
     * errors that really make the layout unusable are returned.
     *
     * @param  array<string, mixed>  $layout
     * @return array{0: array{spacing: string, sections: list<array{type: string, settings: array<string, mixed>}>}, 1: array<string, string>}
     */
    public static function validateForRead(array $layout, bool|string $content = false): array
    {
        $validator = new self;
        $validator->content = $content !== false;
        $validator->extra = HomeCatalog::extraSources($content);
        $clean = $validator->layout($layout);

        return [$clean, array_diff_key($validator->errors, $validator->soft)];
    }

    /** @param  array<string, mixed>  $params */
    private function fail(string $path, string $code, array $params = []): void
    {
        // the first message of a path is the useful one
        $this->errors[$path] ??= (string) __('design.home.errors.'.$code, $params);
    }

    /** @param  array<string, mixed>  $layout */
    private function layout(array $layout): array
    {
        foreach (array_diff(array_keys($layout), ['spacing', 'sections']) as $key) {
            $this->fail('sections', 'unknown_key', ['key' => mb_substr((string) $key, 0, 30)]);
        }

        $spacing = $layout['spacing'] ?? HomeCatalog::DEFAULT_SPACING;

        if (! is_string($spacing) || ! in_array($spacing, HomeCatalog::SPACINGS, true)) {
            $this->fail('spacing', 'bad_choice');
            $spacing = HomeCatalog::DEFAULT_SPACING;
        }

        $list = $layout['sections'] ?? [];

        if (! is_array($list) || ! array_is_list($list)) {
            $this->fail('sections', 'bad_list');

            return ['spacing' => $spacing, 'sections' => []];
        }

        if (count($list) > HomeCatalog::MAX_SECTIONS) {
            $this->fail('sections', 'too_many', ['max' => HomeCatalog::MAX_SECTIONS]);
            $list = array_slice($list, 0, HomeCatalog::MAX_SECTIONS);
        }

        return ['spacing' => $spacing, 'sections' => $this->sections($list, 'sections', false)];
    }

    /**
     * The sections of the page, or (DES-CONT) of one container.
     *
     * @param  array<int, mixed>  $list
     * @return list<array<string, mixed>>
     */
    private function sections(array $list, string $at, bool $inContainer): array
    {
        $catalog = HomeCatalog::all();
        $clean = [];
        // HP-4/5/6: at most 2 product grids, 2 carousels, 1 hero: saving refuses the layout, reading drops the extra ones (the path is soft)
        $limits = [
            'product_grid' => [HomeCatalog::MAX_PRODUCT_GRIDS, 'too_many_product_grids'],
            'carousel' => [HomeCatalog::MAX_CAROUSELS, 'too_many_carousels'],
            'hero' => [HomeCatalog::MAX_HEROES, 'too_many_heroes'],
        ];

        foreach ($list as $i => $section) {
            $path = "{$at}.{$i}";

            // DES-CONT.2: a spacer is not a thing of a listing page's template or a product page's slot list
            if (is_array($section) && ($section['type'] ?? null) === SpacerBlock::TYPE && $this->content) {
                $this->fail($path, 'unknown_type');

                continue;
            }

            // a container is a section of the PAGE's own list only: never inside another one, never in a listing page's or a product page's slot
            if (is_array($section) && ($section['type'] ?? null) === ContainerBlock::TYPE && ($inContainer || $this->content)) {
                $this->fail($path, $inContainer ? 'nested_container' : 'unknown_type');

                continue;
            }

            $one = $this->section($section, $path, $catalog);
            [$max, $code] = $limits[$one['type'] ?? ''] ?? [null, null];

            if ($max !== null && ++$this->seen[$one['type']] > $max) {
                $this->fail($path, $code, ['max' => $max]);
                $this->soft[$path] = true;

                continue;
            }

            $one === null || $clean[] = $one;
        }

        return $clean;
    }

    /** DES-CONT: a container's `children`: a list of at most MAX_SECTIONS sections. @return list<array<string, mixed>> */
    private function children(mixed $list, string $path): array
    {
        if (! is_array($list) || ! array_is_list($list)) {
            $this->fail($path, 'bad_list');

            return [];
        }

        if (count($list) > HomeCatalog::MAX_SECTIONS) {
            $this->fail($path, 'too_many', ['max' => HomeCatalog::MAX_SECTIONS]);
            $list = array_slice($list, 0, HomeCatalog::MAX_SECTIONS);
        }

        return $this->sections($list, $path, true);
    }

    /**
     * @param  array<string, array{label: string, schema: array<string, array<string, mixed>>, view: string}>  $catalog
     * @return array{type: string, settings: array<string, mixed>}|null
     */
    private function section(mixed $section, string $path, array $catalog): ?array
    {
        if (! is_array($section)) {
            $this->fail($path, 'bad_element');

            return null;
        }

        $keys = ($section['type'] ?? null) === ContainerBlock::TYPE ? ['type', 'settings', 'children'] : ['type', 'settings'];

        foreach (array_diff(array_keys($section), $keys) as $key) {
            $this->fail($path, 'unknown_key', ['key' => mb_substr((string) $key, 0, 30)]);
        }

        $type = $section['type'] ?? null;

        if (! is_string($type) || ! isset($catalog[$type])) {
            $this->fail($path, 'unknown_type');

            return null;
        }

        $settings = $section['settings'] ?? [];

        if (! is_array($settings)) {
            $this->fail("{$path}.settings", 'bad_element');

            return null;
        }

        $schema = HomeCatalog::common() + $catalog[$type]['schema'];

        if ($type === ContainerBlock::TYPE) {
            $settings = ContainerBlock::upgrade($settings, fn (string $field, string $code) => $this->fail("{$path}.settings.{$field}", $code));
        }

        // P3: a listing page's carousel may take its products from the page itself
        $this->content && $type === 'carousel' && $schema['source']['options'] = [...$schema['source']['options'], ...$this->extra];

        foreach (array_diff(array_keys($settings), array_keys($schema)) as $key) {
            $this->fail("{$path}.settings.{$key}", 'unknown_setting', ['key' => mb_substr((string) $key, 0, 30)]);
        }

        // HP-4: a product grid whose SOURCE is not one of the closed list is dropped (reported; soft, so reading prints the other sections)
        if ($type === 'product_grid' && array_key_exists('source', $settings) && ! (is_string($settings['source']) && in_array($settings['source'], HomeCatalog::PRODUCT_SOURCES, true))) {
            $this->fail("{$path}.settings.source", 'bad_choice');
            $this->soft["{$path}.settings.source"] = true;

            return null;
        }

        // HP-5: a carousel whose KIND is not one of the closed list is dropped (reported; soft, so reading prints the other sections)
        if ($type === 'carousel' && array_key_exists('kind', $settings) && ! (is_string($settings['kind']) && in_array($settings['kind'], $this->content ? HomeCatalog::CONTENT_CAROUSEL_KINDS : CarouselGeometry::KINDS, true))) {
            $this->fail("{$path}.settings.kind", 'bad_choice');
            $this->soft["{$path}.settings.kind"] = true;

            return null;
        }

        $clean = [];
        $soft = in_array($type, ['image_grid', 'tiles', 'product_grid', 'carousel', 'hero', SpacerBlock::TYPE], true);
        $failer = function (string $p, string $code, array $params = []) use ($soft): void {
            $this->fail($p, $code, $params);
            $soft && $this->soft[$p] = true;
        };

        $uses = $type === 'carousel' ? HomeCatalog::carouselUses((string) ($settings['kind'] ?? 'products')) : [];

        foreach ($schema as $name => $field) {
            // HP-5: a setting the chosen kind of carousel does not use is IGNORED (its default, no message)
            if ($type === 'carousel' && ! in_array($name, ['kind', 'arrows', 'label', 'show', 'spacing'], true) && ! in_array($name, $uses, true)) {
                $clean[$name] = $field['default'] ?? null;

                continue;
            }

            if (($field['kind'] ?? null) === 'hero_slides') {
                $clean[$name] = $this->heroSlides($settings[$name] ?? [], "{$path}.settings.{$name}", $failer);

                continue;
            }

            if (($field['kind'] ?? null) === 'carousel_blocks') {
                $clean[$name] = $this->carouselBlocks($settings[$name] ?? [], "{$path}.settings.{$name}", $failer);

                continue;
            }

            if (($field['kind'] ?? null) === 'carousel_images') {
                $clean[$name] = $this->carouselImages($settings[$name] ?? [], "{$path}.settings.{$name}", $failer);

                continue;
            }

            if (($field['kind'] ?? null) === 'tiles') {
                $clean[$name] = $this->tiles($settings[$name] ?? [], "{$path}.settings.{$name}", $failer);

                continue;
            }

            if (($field['kind'] ?? null) === 'entity') {
                $clean[$name] = $this->entity($settings[$name] ?? null, (string) ($clean['source'] ?? 'newest'), "{$path}.settings.{$name}", $failer);

                continue;
            }

            if (($field['kind'] ?? null) === 'cells') {
                $clean[$name] = $this->cells($settings[$name] ?? [], (string) ($clean['scheme'] ?? ImageGridGeometry::DEFAULT_SCHEME), "{$path}.settings.{$name}", $failer);

                continue;
            }

            $clean[$name] = FieldKinds::validate($settings[$name] ?? ($field['default'] ?? null), $field, "{$path}.settings.{$name}", $failer);
        }

        // a heading is PLAIN text: a tag, even one the plain-text rule let through, is refused
        if (isset($clean['text']) && is_string($clean['text']) && $clean['text'] !== strip_tags($clean['text'])) {
            $this->fail("{$path}.settings.text", 'not_plain');
            $clean['text'] = '';
        }

        // the carousel's label (its accessible name) is plain text too
        if (isset($clean['label']) && is_string($clean['label']) && $clean['label'] !== strip_tags($clean['label'])) {
            $this->fail("{$path}.settings.label", 'not_plain');
            $clean['label'] = '';
        }

        if ($type === ContainerBlock::TYPE) {
            ContainerBlock::check($clean, $settings, fn (string $field, string $code) => $this->fail("{$path}.settings.{$field}", $code));

            return ['type' => $type, 'settings' => $clean, 'children' => $this->children($section['children'] ?? [], "{$path}.children")];
        }

        return ['type' => $type, 'settings' => $clean];
    }

    /**
     * HP-6: the slides of a «Hero слайдер»: 1 to 6 items `{block (required), block_phone (optional)}`, each an id of an HTML block (of ANY kind). A slide that does not validate is DROPPED from the result (and reported):
     * saving refuses the layout, reading shows the slides that are fine. That a block still exists is not decided here (this class asks no database): a block that is gone drops its slide when the page is printed.
     *
     * @param  callable(string, string, array<string, mixed>=): void  $fail
     * @return list<array{block: int, block_phone: int|null}>
     */
    private function heroSlides(mixed $value, string $path, callable $fail): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            $fail($path, 'bad_list', []);

            return [];
        }

        if ($value === []) {
            $fail($path, 'too_few_slides', []);
        }

        if (count($value) > HeroGeometry::SLIDES_MAX) {
            $fail($path, 'too_many_slides', ['max' => HeroGeometry::SLIDES_MAX]);
            $value = array_slice($value, 0, HeroGeometry::SLIDES_MAX);
        }

        $out = [];

        foreach ($value as $i => $item) {
            $bad = false;
            $at = "{$path}.{$i}";
            $report = function (string $p, string $code, array $params = []) use (&$bad, $fail): void {
                $bad = true;
                $fail($p, $code, $params);
            };

            if (! is_array($item)) {
                $report($at, 'bad_element');

                continue;
            }

            foreach (array_diff(array_keys($item), ['block', 'block_phone']) as $key) {
                $report($at, 'unknown_key', ['key' => mb_substr((string) $key, 0, 30)]);
            }

            $block = FieldKinds::reference($item['block'] ?? null, true, "{$at}.block", $report);
            $phone = FieldKinds::reference($item['block_phone'] ?? null, false, "{$at}.block_phone", $report);

            $bad || $block === null || $out[] = ['block' => $block, 'block_phone' => $phone];
        }

        $out === [] && $value !== [] && $fail($path, 'too_few_slides', []);

        return $out;
    }

    /**
     * HP-5: the blocks of a «Блокове» carousel: 1 to 12 block ids in order (a repeated block is allowed). 0 is refused; more than 12 are refused (reading keeps the first 12); an element that is not an id is dropped (reported).
     *
     * @param  callable(string, string, array<string, mixed>=): void  $fail
     * @return list<int>
     */
    private function carouselBlocks(mixed $value, string $path, callable $fail): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            $fail($path, 'bad_list', []);

            return [];
        }

        if (count($value) > HomeCatalog::CAROUSEL_BLOCKS_MAX) {
            $fail($path, 'too_many_blocks', ['max' => HomeCatalog::CAROUSEL_BLOCKS_MAX]);
            $value = array_slice($value, 0, HomeCatalog::CAROUSEL_BLOCKS_MAX);
        }

        $out = [];

        foreach ($value as $i => $id) {
            $one = FieldKinds::reference($id, true, "{$path}.{$i}", $fail);
            $one === null || $out[] = $one;
        }

        $out === [] && $fail($path, 'too_few_blocks', []);

        return $out;
    }

    /**
     * HP-5: the pictures of an «Снимки» carousel: 1 to 24 items `{picture (required), link (optional, the shop's link rule), alt (plain, at most 120; required when there is a link)}`. An item that does not validate is
     * DROPPED from the result (and reported): saving refuses the layout, reading prints the items that are fine.
     *
     * @param  callable(string, string, array<string, mixed>=): void  $fail
     * @return list<array{picture: int, link: string|null, alt: string}>
     */
    private function carouselImages(mixed $value, string $path, callable $fail): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            $fail($path, 'bad_list', []);

            return [];
        }

        if ($value === []) {
            $fail($path, 'too_few_images', []);
        }

        if (count($value) > HomeCatalog::CAROUSEL_IMAGES_MAX) {
            $fail($path, 'too_many_images', ['max' => HomeCatalog::CAROUSEL_IMAGES_MAX]);
            $value = array_slice($value, 0, HomeCatalog::CAROUSEL_IMAGES_MAX);
        }

        $out = [];

        foreach ($value as $i => $item) {
            $bad = false;
            $at = "{$path}.{$i}";
            $report = function (string $p, string $code, array $params = []) use (&$bad, $fail): void {
                $bad = true;
                $fail($p, $code, $params);
            };

            if (! is_array($item)) {
                $report($at, 'bad_element');

                continue;
            }

            foreach (array_diff(array_keys($item), ['picture', 'link', 'alt']) as $key) {
                $report($at, 'unknown_key', ['key' => mb_substr((string) $key, 0, 30)]);
            }

            $picture = FieldKinds::reference($item['picture'] ?? null, true, "{$at}.picture", $report);
            $link = $item['link'] ?? null;
            $link = is_string($link) && trim($link) !== '' ? trim($link) : null;

            if ($link !== null) {
                $safe = HtmlBlockPictures::safeUrl($link);
                $safe === null ? $report("{$at}.link", 'bad_link') : $link = $safe;
            }

            $alt = FieldKinds::text($item['alt'] ?? '', HomeCatalog::CAROUSEL_ALT_MAX, false, "{$at}.alt", $report);

            if ($alt !== strip_tags($alt)) {
                $report("{$at}.alt", 'not_plain');
                $alt = '';
            }

            $link !== null && $alt === '' && $report("{$at}.alt", 'alt_required');

            $bad || $picture === null || $out[] = ['picture' => $picture, 'link' => $link, 'alt' => $alt];
        }

        $out === [] && $value !== [] && $fail($path, 'too_few_images', []);

        return $out;
    }

    /**
     * HP-4: the item (category, season, tag, brand) of a product grid's source: a positive whole number, required when the source needs one; `newest` has none (a value given is dropped). Whether the item
     * still exists is checked when the page is printed (a missing one prints nothing), not here.
     *
     * @param  callable(string, string, array<string, mixed>=): void  $fail
     */
    private function entity(mixed $value, string $source, string $path, callable $fail): ?int
    {
        if (! in_array($source, HomeCatalog::PRODUCT_SOURCES_WITH_ENTITY, true)) {
            return null;
        }

        return FieldKinds::reference($value, true, $path, $fail);
    }

    /**
     * HP-3: the manual list of tiles of a «Плочки» section: 1 to 12, each tile validated by tile(). A tile that does not validate is DROPPED from the result (and reported): saving refuses the layout, reading
     * prints the tiles that are fine.
     *
     * @param  callable(string, string, array<string, mixed>=): void  $fail
     * @return list<array{source: string, entity: int|null, label: string, picture: int|null, link: string|null}>
     */
    private function tiles(mixed $value, string $path, callable $fail): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            $fail($path, 'bad_list', []);

            return [];
        }

        if ($value === []) {
            $fail($path, 'too_few_tiles', []);
        }

        if (count($value) > HomeCatalog::TILES_MAX) {
            $fail($path, 'too_many_tiles', ['max' => HomeCatalog::TILES_MAX]);
            $value = array_slice($value, 0, HomeCatalog::TILES_MAX);
        }

        $out = [];

        foreach ($value as $i => $tile) {
            $one = $this->tile($tile, "{$path}.{$i}", $fail);
            $one === null || $out[] = $one;
        }

        return $out;
    }

    /**
     * One tile: its source (a closed list), the entity (a whole number, but for a free tile), the caption (plain text, at most 60; a free tile needs one), the picture (the library's id; a free tile needs one) and the
     * link (the shop's own address or https:, never javascript:; a season, a tag, a brand and a free tile have no page of their own, so the link is required). Null = the tile is not valid.
     *
     * @param  callable(string, string, array<string, mixed>=): void  $fail
     * @return array{source: string, entity: int|null, label: string, picture: int|null, link: string|null}|null
     */
    private function tile(mixed $tile, string $path, callable $fail): ?array
    {
        $bad = false;
        $report = function (string $p, string $code, array $params = []) use (&$bad, $fail): void {
            $bad = true;
            $fail($p, $code, $params);
        };

        if (! is_array($tile)) {
            $report($path, 'bad_element');

            return null;
        }

        foreach (array_diff(array_keys($tile), ['source', 'entity', 'label', 'picture', 'link']) as $key) {
            $report($path, 'unknown_key', ['key' => mb_substr((string) $key, 0, 30)]);
        }

        $source = $tile['source'] ?? null;

        if (! is_string($source) || ! in_array($source, HomeCatalog::TILE_SOURCES, true)) {
            $report("{$path}.source", 'bad_choice');

            return null;
        }

        $custom = $source === 'custom';
        $entity = $custom ? null : FieldKinds::reference($tile['entity'] ?? null, true, "{$path}.entity", $report);

        $label = FieldKinds::text($tile['label'] ?? '', HomeCatalog::TILE_LABEL_MAX, $custom, "{$path}.label", $report);

        if ($label !== strip_tags($label)) {
            $report("{$path}.label", 'not_plain');
            $label = '';
        }

        $picture = FieldKinds::reference($tile['picture'] ?? null, $custom, "{$path}.picture", $report);

        $link = $tile['link'] ?? null;
        $link = is_string($link) && trim($link) !== '' ? trim($link) : null;

        if ($link !== null) {
            $safe = HtmlBlockPictures::safeUrl($link);
            $safe === null ? $report("{$path}.link", 'bad_link') : $link = $safe;
        } elseif (! in_array($source, HomeCatalog::SOURCES_WITH_PAGE, true)) {
            $report("{$path}.link", 'link_required');
        }

        return $bad ? null : ['source' => $source, 'entity' => $entity, 'label' => $label, 'picture' => $picture, 'link' => $link];
    }

    /**
     * HP-2: the cells of an image grid: a map from a cell name of the CHOSEN scheme to an HTML block id or nothing. A name that is not in the scheme is dropped (and reported); a value that is not an id is
     * refused (that cell is empty). Every cell of the scheme is in the result, in reading order.
     *
     * @param  callable(string, string, array<string, mixed>=): void  $fail
     * @return array<string, int|null>
     */
    private function cells(mixed $value, string $scheme, string $path, callable $fail): array
    {
        $names = ImageGridGeometry::names($scheme);
        $out = array_fill_keys($names, null);

        if (! is_array($value)) {
            $fail($path, 'bad_cells', []);

            return $out;
        }

        foreach ($value as $name => $id) {
            if (! is_string($name) || ! in_array($name, $names, true)) {
                // an empty cell of a scheme that is no longer chosen is not a mistake: only a cell that holds a block is reported
                $id === null || $id === '' || $fail($path.'.'.(is_string($name) ? mb_substr($name, 0, 10) : '?'), 'unknown_cell', []);

                continue;
            }

            $out[$name] = FieldKinds::reference($id, false, "{$path}.{$name}", $fail);
        }

        return $out;
    }
}
