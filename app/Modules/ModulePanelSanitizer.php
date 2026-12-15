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
 *   attributes  class (letters, digits, space and `_ - : / . [ ]`), title, data-* (lower-case name, value up to 200 printable characters) on every element; on controls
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

    private const CONTROLS = ['label', 'input', 'select', 'option', 'optgroup', 'textarea', 'fieldset', 'legend'];

    private const INPUT_TYPES = ['text', 'number', 'tel', 'email', 'date', 'time', 'checkbox', 'radio'];

    private const FLAGS = ['required', 'disabled', 'readonly', 'checked', 'selected', 'multiple'];

    private const SHORT_VALUES = ['value', 'placeholder', 'title'];

    private const NUMERIC = ['min', 'max', 'step', 'minlength', 'maxlength', 'rows', 'cols', 'colspan', 'rowspan'];

    protected static function filterAttributes(DOMElement $element, string $name): void
    {
        $keep = [];

        foreach (iterator_to_array($element->attributes) as $attribute) {
            $key = strtolower($attribute->nodeName);
            $value = (string) $attribute->nodeValue;

            if ($key === 'class' && preg_match('/^[A-Za-z0-9 _\\-:\\/.\\[\\]]{1,300}$/D', $value) === 1) {
                $keep[$key] = $value;
            } elseif ($key === 'title' && self::printable($value, 200)) {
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
