<?php

namespace Tests\Feature\Modules;

use App\Modules\ModulePanelSanitizer;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * VAL-2a (module_api 1.6): the panel styling kit. The class list is ONE constant (ModulePanelSanitizer::CLASSES); the sanitiser keeps only its tokens, the tooltip
 * attributes only in their one form, and the stylesheet and module-api.md say exactly the same list.
 */
class ModulePanelKitTest extends TestCase
{
    private function root(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3).'/'.$path);
    }

    // ---- the sanitiser ------------------------------------------------------------------------------------------------------------------------

    public function test_kit_classes_are_kept_and_unknown_tokens_are_dropped_with_the_element_staying(): void
    {
        $html = ModulePanelSanitizer::clean('<div class="ec-row vb-warn p-4 ec-hint ec-row"><span class="vb-muted fi-btn">text</span></div>');

        $this->assertStringContainsString('<div class="ec-row ec-hint">', $html, 'the kit tokens stay, once each; the others go');
        $this->assertStringContainsString('<span>text</span>', $html, 'no kit token left: no class attribute, the element stays');
        $this->assertStringNotContainsString('vb-', $html);
        $this->assertStringNotContainsString('p-4', $html);
    }

    public function test_every_class_of_the_constant_survives(): void
    {
        foreach (ModulePanelSanitizer::CLASSES as $class) {
            $this->assertStringContainsString('class="'.$class.'"', ModulePanelSanitizer::clean('<div class="'.$class.'">x</div>'), $class);
        }
    }

    public function test_style_handlers_and_alpine_are_still_dropped_next_to_kit_classes(): void
    {
        $html = ModulePanelSanitizer::clean('<div class="ec-info" style="position:fixed" onclick="x()" x-data="{a:1}" @click="b()" :class="c" wire:click="d" data-ok="1"><style>.a{}</style><script>alert(1)</script>t</div>');

        $this->assertStringContainsString('class="ec-info"', $html);
        $this->assertStringContainsString('data-ok="1"', $html);

        foreach (['style', 'onclick', 'x-data', '@click', ':class', 'wire:click', 'script', 'alert'] as $gone) {
            $this->assertStringNotContainsString($gone, $html, $gone);
        }
    }

    public function test_the_tooltip_attributes_are_kept_in_their_allowed_form(): void
    {
        $html = ModulePanelSanitizer::clean('<span class="ec-tip" tabindex="0" aria-describedby="ec-w-tip"><span class="ec-tip__text" role="tooltip" id="ec-w-tip">Why</span></span>');

        $this->assertStringContainsString('<span class="ec-tip" tabindex="0" aria-describedby="ec-w-tip">', $html);
        $this->assertStringContainsString('<span class="ec-tip__text" role="tooltip" id="ec-w-tip">Why</span>', $html);

        $field = ModulePanelSanitizer::clean('<input class="ec-field" type="text" id="ec-weight" aria-describedby="ec-w-tip ec-other" wire:model="voucherInput.w">');
        $this->assertStringContainsString('aria-describedby="ec-w-tip ec-other"', $field, 'a control may point at a tip');
        $this->assertStringContainsString('id="ec-weight"', $field);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function misusedTooltipAttributes(): array
    {
        return [
            'tabindex -1' => ['<span class="ec-tip" tabindex="-1">i</span>', 'tabindex'],
            'tabindex 5' => ['<span class="ec-tip" tabindex="5">i</span>', 'tabindex'],
            'tabindex on a plain div' => ['<div class="ec-row" tabindex="0">i</div>', 'tabindex'],
            'tabindex with no class at all' => ['<span tabindex="0">i</span>', 'tabindex'],
            'tabindex when the class is unknown' => ['<span class="vb-x" tabindex="0">i</span>', 'tabindex'],
            'role other than tooltip' => ['<span class="ec-tip__text" role="button">i</span>', 'role'],
            'role tooltip on a plain span' => ['<span class="ec-hint" role="tooltip">i</span>', 'role'],
            'other roles' => ['<div class="ec-row" role="alert">i</div>', 'role'],
            'an id on a plain div' => ['<div class="ec-row" id="ec-x">i</div>', 'id='],
            'a tip id with no prefix' => ['<span class="ec-tip__text" id="tip1">i</span>', 'id='],
            'a tip id that could be the page\'s' => ['<span class="ec-tip__text" id="ec-a b">i</span>', 'id='],
            'aria-describedby with a foreign id' => ['<span class="ec-tip" aria-describedby="wire-1">i</span>', 'aria-describedby'],
            'aria-describedby with five ids' => ['<span class="ec-tip" aria-describedby="ec-a ec-b ec-c ec-d ec-e">i</span>', 'aria-describedby'],
            'aria-describedby on a plain div' => ['<div class="ec-row" aria-describedby="ec-a">i</div>', 'aria-describedby'],
            'aria-label' => ['<span class="ec-tip" aria-label="x">i</span>', 'aria-label'],
            'aria-hidden' => ['<span class="ec-tip" aria-hidden="true">i</span>', 'aria-hidden'],
            'aria-live' => ['<span class="ec-tip" aria-live="polite">i</span>', 'aria-live'],
        ];
    }

    #[DataProvider('misusedTooltipAttributes')]
    public function test_a_tooltip_attribute_in_any_other_form_is_dropped(string $html, string $gone): void
    {
        $this->assertStringNotContainsString($gone, ModulePanelSanitizer::clean($html));
    }

    // ---- the constant, the stylesheet and the document say the same ---------------------------------------------------------------------------

    public function test_the_constant_is_a_list_of_unique_ec_classes(): void
    {
        $classes = ModulePanelSanitizer::CLASSES;

        $this->assertSame($classes, array_values(array_unique($classes)));

        foreach ($classes as $class) {
            $this->assertMatchesRegularExpression('/^ec-[a-z]+(__[a-z]+|--[a-z]+|-[a-z]+)?$/D', $class);
        }
    }

    public function test_every_class_of_the_constant_is_in_the_stylesheet_under_the_panel_wrapper(): void
    {
        $css = $this->root('public/css/admin/module-panel.css');

        foreach (ModulePanelSanitizer::CLASSES as $class) {
            $this->assertMatchesRegularExpression('/\.ec-panel[^{,]*\.'.preg_quote($class, '/').'(?![A-Za-z0-9_-])/', $css, $class.' has no rule under .ec-panel');
        }
    }

    public function test_the_stylesheet_styles_no_class_outside_the_constant_and_has_no_inline_or_outside_resource(): void
    {
        $css = $this->root('public/css/admin/module-panel.css');
        preg_match_all('/\.(ec-[A-Za-z0-9_-]+)/', $css, $m);

        $own = array_diff(array_unique($m[1]), ModulePanelSanitizer::CLASSES);
        $this->assertSame(['ec-panel'], array_values($own), 'only the core\'s own wrapper is styled besides the kit');

        $this->assertDoesNotMatchRegularExpression('/@import|url\(|https?:\/\//i', $css, 'no CDN, no font, no image: nothing is fetched');

        foreach (preg_split('/\}/', $css) ?: [] as $rule) {
            if (preg_match('/\{/', $rule) === 1 && ! str_contains($rule, '@') && preg_match('/^\s*(?:\/\*.*?\*\/\s*)*([^{]+)\{/s', $rule, $selector) === 1) {
                foreach (explode(',', $selector[1]) as $one) {
                    $this->assertMatchesRegularExpression('/\.ec-panel(?![A-Za-z0-9_-])/', $one, 'a rule outside the wrapper: '.trim($one));
                }
            }
        }
    }

    public function test_the_class_table_in_module_api_md_is_exactly_the_constant(): void
    {
        $doc = $this->root('packages/EasyCo/documents/module-api.md');
        $this->assertSame(1, preg_match('/^### 9\.1 Panel styling\R(.*?)^### 9\.2/ms', $doc, $section));

        preg_match_all('/^\| `(ec-[A-Za-z0-9_-]+)` \|/m', $section[1], $rows);
        $this->assertEqualsCanonicalizing(ModulePanelSanitizer::CLASSES, $rows[1], 'the table lists every class and nothing else');

        // every class an example uses is in the constant too
        preg_match_all('/class="([^"]+)"/', $section[1], $used);
        $tokens = array_unique(array_merge(...array_map(static fn (string $v): array => preg_split('/\s+/', trim($v)) ?: [], $used[1])));
        $this->assertSame([], array_values(array_diff($tokens, ModulePanelSanitizer::CLASSES)), 'an example uses a class that is not in the kit');

        // and every example survives the sanitiser as written (what the document shows is what is printed)
        preg_match_all('/```html\R(.*?)```/s', $section[1], $examples);
        $this->assertGreaterThanOrEqual(3, count($examples[1]));

        foreach ($examples[1] as $example) {
            $clean = ModulePanelSanitizer::clean($example);
            preg_match_all('/class="([^"]+)"/', $example, $before);
            preg_match_all('/class="([^"]+)"/', $clean, $after);
            $this->assertSame($before[1], $after[1], 'a class of an example was changed by the sanitiser');

            foreach (['tabindex="0"', 'role="tooltip"', 'aria-describedby='] as $attribute) {
                $this->assertSame(substr_count($example, $attribute), substr_count($clean, $attribute), $attribute.' of an example was dropped');
            }
        }
    }

    public function test_module_api_is_1_12_where_it_is_pinned(): void
    {
        $this->assertSame('1.12', config('easyco.module_api'));
        $this->assertMatchesRegularExpression('/`module_api`[^\n]*\(`1\.12`\)/', $this->root('packages/EasyCo/documents/module-api.md'));
    }
}
