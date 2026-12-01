<?php

namespace App\Shipments;

use Illuminate\Support\Facades\Log;

/**
 * THE ONE MAPPING of a closed code to a sentence for a shop assistant (COUR-3a.5): the refusal reasons of ShipmentResult, the gateway's closed error codes
 * (ShipmentError) and the few codes the service adds (`not_found`, `parcel_count_mismatch`, `conflict`, `gateway_exception`). Every code has a bg and an en text
 * under `shipments.reason.<code>` (a test lists them from the code). A code that is not in the list is shown as the generic text and ONLY its code is logged:
 * never a payload, a courier's text, a name or a phone number.
 */
final class VoucherMessages
{
    public static function reason(?string $code): string
    {
        $code = (string) $code;
        $key = 'shipments.reason.'.$code;

        if ($code !== '' && preg_match('/^[a-z0-9_]{1,64}$/D', $code) === 1 && ($text = __($key)) !== $key) {
            return (string) $text;
        }

        Log::warning('Shipment block: a code with no text.', ['code' => preg_match('/^[a-z0-9_]{1,64}$/D', $code) === 1 ? $code : 'malformed']);

        return (string) __('shipments.reason.generic');
    }

    /** What a result of the service says, as one sentence: the code's text, or the text of the kind when it carries no code. */
    public static function forResult(ShipmentResult $result): string
    {
        return match ($result->kind) {
            ShipmentResult::CREATED => (string) __('shipments.notify.created'),
            ShipmentResult::CANCELLED, ShipmentResult::ALREADY_CANCELLED => (string) __('shipments.notify.cancelled'),
            ShipmentResult::CANCEL_PENDING => (string) __('shipments.notify.cancel_pending'),
            ShipmentResult::CANCEL_REFUSED => (string) __('shipments.notify.cancel_refused', ['reason' => self::reason($result->code)]),
            ShipmentResult::STILL_UNKNOWN => (string) __('shipments.notify.still_unknown'),
            ShipmentResult::UNKNOWN => (string) __('shipments.notify.unknown'),
            ShipmentResult::FAILED => (string) __('shipments.notify.failed', ['reason' => self::reason($result->code)]),
            ShipmentResult::LABEL_UNAVAILABLE => (string) __('shipments.notify.label_unavailable', ['reason' => self::reason($result->code)]),
            default => self::reason($result->code),
        };
    }

    /**
     * What the person is told after an order was refused and its voucher was cancelled automatically (COUR-3a.6 part E): the level and one sentence.
     * The order IS refused in every case; the sentence says what became of the voucher and what to do.
     *
     * @return array{0: string, 1: string} `success` | `warning` | `danger`, and the text
     */
    public static function forAutoCancel(ShipmentResult $result, bool $unclear): array
    {
        if ($result->kind === ShipmentResult::CANCELLED || $result->kind === ShipmentResult::ALREADY_CANCELLED) {
            return ['success', (string) __('shipments.notify.cancelled')];
        }

        if ($unclear || ($result->isRefused() && $result->code === ShipmentResult::REFUSAL_NOT_CANCELLABLE)) {
            return ['warning', (string) __('shipments.auto_cancel.unclear')];
        }

        return match ($result->kind) {
            ShipmentResult::CANCEL_PENDING => ['warning', (string) __('shipments.auto_cancel.pending')],
            ShipmentResult::CANCEL_REFUSED => ['danger', (string) __('shipments.auto_cancel.refused', ['reason' => self::reason($result->code)])],
            default => ['danger', (string) __('shipments.auto_cancel.not_done', ['reason' => self::reason($result->code)])],
        };
    }

    /** `still_requesting` is not a mistake: the first call may still be running. Shown as a calm notice, not as an error. */
    public static function isFriendly(ShipmentResult $result): bool
    {
        return $result->isRefused() && in_array($result->code, [ShipmentResult::REFUSAL_STILL_REQUESTING, ShipmentResult::REFUSAL_ALREADY_LIVE], true)
            || $result->kind === ShipmentResult::STILL_UNKNOWN;
    }
}
