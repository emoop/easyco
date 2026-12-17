<?php

namespace App\Shipments;

use App\Rules\PlainText;
use Illuminate\Support\Facades\Log;

/**
 * VAL-2d (module_api 1.8): the ONE field of its own panel (`voucherInput.<key>`) that a module's refusal names, with the short label it calls it by.
 *
 * The core never prints more of the module than this label. The key is `[a-z][a-z0-9_]{0,31}`; the label is plain text (PlainText: no control or bidirectional
 * character), not blank and at most 60 characters. Anything else is NO field: the refusal is shown as its code says, and only a closed reason is logged (never
 * the key or the label). `isBoundIn()` is the last check, made by the order page against the panel it drew: the key must be one the panel really binds.
 */
final class RefusedField
{
    public const KEY_PATTERN = '/^[a-z][a-z0-9_]{0,31}$/D';

    public const MAX_LABEL = 60;

    private function __construct(
        public readonly string $key,
        public readonly string $label,
    ) {}

    /** The field of a refusal, or null when the module named none or named it wrongly. */
    public static function from(?string $key, ?string $label): ?self
    {
        if ($key === null && $label === null) {
            return null;
        }

        $label = $label === null ? '' : trim($label);

        if ($key === null || preg_match(self::KEY_PATTERN, $key) !== 1) {
            return self::ignored('key_invalid');
        }

        if ($label === '' || mb_strlen($label) > self::MAX_LABEL || ! PlainText::passes($label)) {
            return self::ignored('label_invalid');
        }

        return new self($key, $label);
    }

    /** Does the panel's (sanitised) HTML bind this key: `wire:model[.modifiers]="voucherInput.<key>"`? */
    public function isBoundIn(?string $panelHtml): bool
    {
        return $panelHtml !== null && preg_match('/\bwire:model[a-z0-9.\-]*="voucherInput\.'.preg_quote($this->key, '/').'"/', $panelHtml) === 1;
    }

    /** The panel's HTML with `aria-invalid="true"` on the fields bound to this key (the markup is the core's own: it has just been through the sanitiser). */
    public function markIn(string $panelHtml): string
    {
        $key = preg_quote($this->key, '/');

        return (string) preg_replace_callback(
            '/<(input|select|textarea)\b[^>]*\bwire:model[a-z0-9.\-]*="voucherInput\.'.$key.'"[^>]*>/',
            static fn (array $m): string => str_contains($m[0], 'aria-invalid') ? $m[0] : preg_replace('/^<'.$m[1].'/', '<'.$m[1].' aria-invalid="true"', $m[0]),
            $panelHtml,
        );
    }

    private static function ignored(string $reason): ?self
    {
        Log::warning('Shipment refusal field ignored.', ['reason' => $reason]);

        return null;
    }
}
