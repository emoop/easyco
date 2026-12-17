<?php

namespace App\Shipments;

use App\Couriers\CourierDirectory;
use Illuminate\Support\Facades\Log;

/**
 * THE ONE MAPPING of a closed code to a sentence for a shop assistant (COUR-3a.5): the refusal reasons of ShipmentResult, the gateway's closed error codes
 * (ShipmentError) and the few codes the service adds (`not_found`, `parcel_count_mismatch`, `conflict`, `gateway_exception`). Every code has a bg and an en text
 * under `shipments.reason.<code>` (a test lists them from the code). A code that is not in the list is shown as the generic text and ONLY its code is logged:
 * never a payload, a courier's text, a name or a phone number.
 *
 * module_api 1.3: a text that names the courier says `:courier` and is filled with the NAME of the order's courier (`$courier` = its code); with no courier
 * it says «the courier». Only what is BOX NOW's alone (the locker order, the SMS line) is not a placeholder, and the order block shows it only for `boxnow`.
 */
final class VoucherMessages
{
    /** A lang text of `shipments.*` with `:courier` filled in. */
    public static function text(string $key, ?string $courier = null, array $replace = []): string
    {
        $name = $courier !== null && preg_match('/^[a-z0-9_-]{1,64}$/D', $courier) === 1 ? CourierDirectory::label($courier) : (string) __('shipments.courier_generic');

        return (string) __($key, $replace + ['courier' => $name]);
    }

    public static function reason(?string $code, ?string $courier = null): string
    {
        $code = (string) $code;
        $key = 'shipments.reason.'.$code;

        if ($code !== '' && preg_match('/^[a-z0-9_]{1,64}$/D', $code) === 1 && __($key) !== $key) {
            return self::text($key, $courier);
        }

        Log::warning('Shipment block: a code with no text.', ['code' => preg_match('/^[a-z0-9_]{1,64}$/D', $code) === 1 ? $code : 'malformed']);

        return (string) __('shipments.reason.generic');
    }

    /**
     * «Check the field “Weight (grams)”.»: the core's wording around the module's label. The label is plain text that passed RefusedField, and it is ESCAPED here:
     * Filament prints a notification's title as sanitised HTML, not as text, so a label with `<b>` would otherwise become markup.
     */
    public static function fieldNotice(RefusedField $field): string
    {
        return (string) __('shipments.notify.field', ['field' => e($field->label)]);
    }

    /** What a result of the service says, as one sentence: the code's text, or the text of the kind when it carries no code. */
    public static function forResult(ShipmentResult $result, ?string $courier = null): string
    {
        // VAL-2d: a refusal that names a field of the module's panel says only that: the core's sentence around the module's label
        if ($result->isRefused() && $result->field !== null) {
            return self::fieldNotice($result->field);
        }

        return match ($result->kind) {
            ShipmentResult::CREATED => self::text('shipments.notify.created', $courier),
            ShipmentResult::CANCELLED, ShipmentResult::ALREADY_CANCELLED => self::text('shipments.notify.cancelled', $courier),
            ShipmentResult::CANCEL_PENDING => self::text('shipments.notify.cancel_pending', $courier),
            ShipmentResult::CANCEL_REFUSED => self::text('shipments.notify.cancel_refused', $courier, ['reason' => self::reason($result->code, $courier)]),
            ShipmentResult::STILL_UNKNOWN => self::text('shipments.notify.still_unknown', $courier),
            ShipmentResult::UNKNOWN => self::text('shipments.notify.unknown', $courier),
            ShipmentResult::FAILED => self::text('shipments.notify.failed', $courier, ['reason' => self::reason($result->code, $courier)]),
            ShipmentResult::LABEL_UNAVAILABLE => self::text('shipments.notify.label_unavailable', $courier, ['reason' => self::reason($result->code, $courier)]),
            default => self::reason($result->code, $courier),
        };
    }

    /**
     * What the person is told after an order was refused and its voucher was cancelled automatically (COUR-3a.6 part E): the level and one sentence.
     * The order IS refused in every case; the sentence says what became of the voucher and what to do.
     *
     * @return array{0: string, 1: string} `success` | `warning` | `danger`, and the text
     */
    public static function forAutoCancel(ShipmentResult $result, bool $unclear, ?string $courier = null): array
    {
        if ($result->kind === ShipmentResult::CANCELLED || $result->kind === ShipmentResult::ALREADY_CANCELLED) {
            return ['success', self::text('shipments.notify.cancelled', $courier)];
        }

        if ($unclear || ($result->isRefused() && $result->code === ShipmentResult::REFUSAL_NOT_CANCELLABLE)) {
            return ['warning', self::text('shipments.auto_cancel.unclear', $courier)];
        }

        return match ($result->kind) {
            ShipmentResult::CANCEL_PENDING => ['warning', self::text('shipments.auto_cancel.pending', $courier)],
            ShipmentResult::CANCEL_REFUSED => ['danger', self::text('shipments.auto_cancel.refused', $courier, ['reason' => self::reason($result->code, $courier)])],
            default => ['danger', self::text('shipments.auto_cancel.not_done', $courier, ['reason' => self::reason($result->code, $courier)])],
        };
    }

    /** `still_requesting` is not a mistake: the first call may still be running. Shown as a calm notice, not as an error. */
    public static function isFriendly(ShipmentResult $result): bool
    {
        return $result->isRefused() && $result->field !== null
            || $result->isRefused() && in_array($result->code, [ShipmentResult::REFUSAL_STILL_REQUESTING, ShipmentResult::REFUSAL_ALREADY_LIVE], true)
            || $result->kind === ShipmentResult::STILL_UNKNOWN;
    }
}
