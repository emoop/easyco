<?php

namespace App\Modules;

use App\Storefront\Support\DescriptionSanitizer;
use DOMElement;

/**
 * SEC-5d: the PANEL PROFILE of the core's HTML filter (DescriptionSanitizer's DOM walker, the same one the storefront's descriptions and HTML blocks use).
 *
 * A courier module draws its own part of the order page's «Товарителница» block (module-api.md, X3) and the page prints it unescaped, inside an admin session.
 * So it is rebuilt from an allow-list before it is printed, exactly as any other HTML the core did not write.
 *
 * WHY A FILTER AND NOT PLAIN ESCAPING: a panel is a small FORM (fields bound to `voucherInput.*`). Escaped, it would be text on the screen and no form at all.
 *
 *   elements    div span p br strong em b i small ul ol li h3 h4 table thead tbody tfoot tr th td caption, and the form controls: label fieldset legend input select option
 *               optgroup textarea; `a` (https:, mailto: or relative links, as everywhere). Everything else is dropped (script, style, iframe, svg, img, button, form, ...)
 *               or unwrapped (its text kept).
 *   attributes  class (VAL-2a: only the tokens of the panel styling kit, CLASSES below; an unknown token is dropped, the element stays), title, data-* (lower-case name, value up
 *               to 200 printable characters) on every element; the tooltip of the kit (VAL-2a), each ONLY in its one form: `tabindex="0"` on an `ec-tip`, `role="tooltip"` and an `id`
 *               (`ec-` + letters, digits, `_ -`) on an `ec-tip__text`, `aria-describedby` (such ids) on an `ec-tip` or a control; on controls
 *               only: id, for, name, type (text number tel email date time checkbox radio), value, placeholder, min, max, step, minlength, maxlength, rows, cols,
 *               inputmode, and the flags required disabled readonly checked selected multiple; `colspan` / `rowspan` on cells.
 *   Livewire    `wire:model` with the modifiers live, blur, lazy, number, boolean and debounce / throttle with a time, and ONLY when its value is a field of the module's
 *               own input: `voucherInput.<name>` (letters, digits, underscore; up to three levels). Every other `wire:*` (click, submit, poll, ...), every Alpine `x-*` / `@*` / `:*`
 *               attribute, `style`, every `on*` handler and every `javascript:` / `data:` address is removed.
 *
 * It does not run a module's panel as code: it only decides what of the HTML it printed reaches the browser.
 */
final class ModulePanelSanitizer extends DescriptionSanitizer
{
    /**
     * VAL-2a: THE ONE LIST of the classes a module's panel may use: the panel styling kit (public/css/admin/module-panel.css; module-api.md §9). A test checks this list against the
     * stylesheet and the document, both ways. Any other class token is removed from the element (the element stays). The core's own wrapper class is not in it: a module cannot name it.
     */
    public const CLASSES = [
        'ec-panel-grid', 'ec-row',
        'ec-label', 'ec-field', 'ec-field--short',
        'ec-choice-group', 'ec-choice', 'ec-choice__desc',
        'ec-hint', 'ec-info', 'ec-warning',
        'ec-tip', 'ec-tip__text',
        'ec-button', 'ec-button--primary',
    ];

    protected const DROP = [
        'script', 'style', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'form', 'button', 'svg', 'math', 'template', 'noscript', 'title', 'head',
        'meta', 'link', 'base', 'audio', 'video', 'source', 'canvas', 'img', 'picture', 'map', 'area', 'xml', 'plaintext', 'listing', 'xmp', 'image', 'bgsound',
    ];

    protected const ALLOWED = [
        'div' => [], 'span' => [], 'p' => [], 'br' => [], 'strong' => [], 'em' => [], 'b' => [], 'i' => [], 'small' => [],
        'ul' => [], 'ol' => [], 'li' => [], 'h3' => [], 'h4' => [],
        'table' => [], 'thead' => [], 'tbody' => [], 'tfoot' => [], 'tr' => [], 'th' => [], 'td' => [], 'caption' => [],
        'a' => ['href'],
        'label' => [], 'fieldset' => [], 'legend' => [], 'input' => [], 'select' => [], 'option' => [], 'optgroup' => [], 'textarea' => [],
    ];

    /** VAL-2a: an id of a tooltip text (and what `aria-describedby` may name): `ec-` and up to 60 letters, digits, `_` and `-`. The prefix keeps a module's id off the page's own ids. */
    private const TIP_ID = '/^ec-[A-Za-z0-9_\\-]{1,60}$/D';

    private const CONTROLS = ['label', 'input', 'select', 'option', 'optgroup', 'textarea', 'fieldset', 'legend'];

    private const INPUT_TYPES = ['text', 'number', 'tel', 'email', 'date', 'time', 'checkbox', 'radio'];

    private const FLAGS = ['required', 'disabled', 'readonly', 'checked', 'selected', 'multiple'];

    private const SHORT_VALUES = ['value', 'placeholder', 'title'];

    private const NUMERIC = ['min', 'max', 'step', 'minlength', 'maxlength', 'rows', 'cols', 'colspan', 'rowspan'];

    protected static function filterAttributes(DOMElement $element, string $name): void
    {
        $keep = [];
        $classes = self::kitClasses((string) $element->getAttribute('class'));

        if ($classes !== []) {
            $keep['class'] = implode(' ', $classes);
        }

        foreach (iterator_to_array($element->attributes) as $attribute) {
            $key = strtolower($attribute->nodeName);
            $value = (string) $attribute->nodeValue;

            if ($key === 'class') {
                continue;
            }

            if ($key === 'title' && self::printable($value, 200)) {
                $keep[$key] = $value;
            } elseif (preg_match('/^data-[a-z0-9-]{1,40}$/D', $key) === 1 && self::printable($value, 200)) {
                $keep[$key] = $value;
            } elseif ($name === 'a' && $key === 'href') {
                $safe = static::safeHref($value);

                if ($safe !== null) {
                    $keep[$key] = $safe;
                }
            } elseif (in_array($name, ['th', 'td'], true) && in_array($key, ['colspan', 'rowspan'], true) && preg_match('/^[1-9][0-9]?$/D', $value) === 1) {
                $keep[$key] = $value;
            } elseif (($kept = self::tooltipAttribute($name, $key, $value, $classes)) !== null) {
                $keep[$key] = $kept;
            } elseif (in_array($name, self::CONTROLS, true)) {
                $kept = self::controlAttribute($name, $key, $value);

                if ($kept !== null) {
                    $keep[$key] = $kept;
                }
            }
        }

        foreach (iterator_to_array($element->attributes) as $attribute) {
            $element->removeAttribute($attribute->nodeName);
        }

        foreach ($keep as $key => $value) {
            $element->setAttribute($key, $value);
        }

        if ($name === 'a') {
            $element->setAttribute('rel', 'noopener nofollow');
        }
    }

    /**
     * VAL-2a: the tokens of a `class` that are in the kit (CLASSES), once each, in their order. Anything else (a core class, a Tailwind or Filament class, a misspelling) is dropped.
     *
     * @return list<string>
     */
    private static function kitClasses(string $value): array
    {
        $tokens = preg_split('/\s+/', trim($value), -1, PREG_SPLIT_NO_EMPTY);

        return $tokens === false ? [] : array_values(array_unique(array_filter($tokens, static fn (string $token): bool => in_array($token, self::CLASSES, true))));
    }

    /**
     * VAL-2a: the three attributes of the kit's tooltip, each kept ONLY in its one form and on its one element (decided by the classes that survived): `tabindex="0"` on an `ec-tip`,
     * `role="tooltip"` and an `ec-…` id on an `ec-tip__text`, `aria-describedby` (a list of such ids) on an `ec-tip` or a control. Null = not a tooltip attribute (or not allowed here).
     *
     * @param  list<string>  $classes
     */
    private static function tooltipAttribute(string $element, string $key, string $value, array $classes): ?string
    {
        $tip = in_array('ec-tip', $classes, true);
        $text = in_array('ec-tip__text', $classes, true);

        return match (true) {
            $key === 'tabindex' => $tip && $value === '0' ? '0' : null,
            $key === 'role' => $text && $value === 'tooltip' ? 'tooltip' : null,
            // a control's own id is the control rule's; the tooltip text is the only other element that may carry one
            $key === 'id' && $text && ! in_array($element, self::CONTROLS, true) => preg_match(self::TIP_ID, $value) === 1 ? $value : null,
            $key === 'aria-describedby' && ($tip || in_array($element, self::CONTROLS, true)) => self::describedBy($value),
            default => null,
        };
    }

    private static function describedBy(string $value): ?string
    {
        $ids = preg_split('/\s+/', trim($value), -1, PREG_SPLIT_NO_EMPTY);

        if ($ids === false || $ids === [] || count($ids) > 4) {
            return null;
        }

        foreach ($ids as $id) {
            if (preg_match(self::TIP_ID, $id) !== 1) {
                return null;
            }
        }

        return implode(' ', $ids);
    }

    private static function controlAttribute(string $element, string $key, string $value): ?string
    {
        if (preg_match('/^wire:model(\\.[a-z0-9]+)*$/D', $key) === 1) {
            return self::wireModel($key, $value) ? $value : null;
        }

        if (in_array($key, ['id', 'for', 'name'], true)) {
            return preg_match('/^[A-Za-z][A-Za-z0-9_\\-.\\[\\]]{0,63}$/D', $value) === 1 ? $value : null;
        }

        if ($key === 'type') {
            return $element === 'input' && in_array(strtolower($value), self::INPUT_TYPES, true) ? strtolower($value) : null;
        }

        if (in_array($key, self::FLAGS, true)) {
            return $value === '' || $value === $key ? $key : null;
        }

        if (in_array($key, self::SHORT_VALUES, true)) {
            return self::printable($value, 200) ? $value : null;
        }

        if (in_array($key, self::NUMERIC, true)) {
            return preg_match('/^-?[0-9]{1,10}(\\.[0-9]{1,6})?$/D', $value) === 1 ? $value : null;
        }

        if ($key === 'inputmode') {
            return in_array($value, ['text', 'numeric', 'decimal', 'tel', 'email'], true) ? $value : null;
        }

        return null;
    }

    /** `wire:model` (+ allowed modifiers) bound to a field of `voucherInput`, nothing else. */
    private static function wireModel(string $key, string $value): bool
    {
        $modifiers = array_slice(explode('.', $key), 1);

        foreach ($modifiers as $i => $modifier) {
            $isTime = preg_match('/^[0-9]{1,5}ms$/D', $modifier) === 1;
            $isKnown = in_array($modifier, ['live', 'blur', 'lazy', 'number', 'boolean', 'debounce', 'throttle'], true);

            if (! $isKnown && ! ($isTime && in_array($modifiers[$i - 1] ?? '', ['debounce', 'throttle'], true))) {
                return false;
            }
        }

        return preg_match('/^voucherInput(\\.[A-Za-z0-9_]{1,40}){1,3}$/D', $value) === 1;
    }

    private static function printable(string $value, int $max): bool
    {
        return strlen($value) <= $max && preg_match('/[\\x00-\\x1F\\x7F]/', $value) !== 1;
    }
}
