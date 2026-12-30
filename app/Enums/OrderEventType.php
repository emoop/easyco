<?php

namespace App\Enums;

/**
 * The facts an order's own history records — order-lifecycle-design.md
 * §6.1's `order_events.type`, and the single vocabulary
 * App\Services\OrderEventRecorder writes and OrderAdminReader::forOrder()
 * reads back, so "which kind of fact is this" is never a stringly-typed guess
 * at either end (the same reason App\Enums\CatalogLookupKind exists).
 *
 * WHAT EACH VALUE MEANS, and what it carries in from_status/to_status:
 * - PLACED            — the order was placed (order-context-design.md §11.3, stage C2-A): the timeline's first row, written by checkout
 *                       inside the placement transaction with `occurred_at` = the order's `placed_at`. Both statuses NULL (the next
 *                       transition's `status_changed` row carries from_status = placed, so the chain is unbroken).
 * - STATUS_CHANGED    — a §5.1 transition ran. from_status and to_status are
 *                       both set; that pair is the whole point of the row.
 * - PAYMENT_CONFIRMED — the money was recorded as received (§4.3). No status
 *                       moves, so both statuses are NULL — the same shape every
 *                       "a real event, no transition" case takes (§6.1).
 * - RETURNED          — goods came back (§7.2): `transaction_id` points at the
 *                       return's own Transaction rather than copying its lines.
 * - REFUNDED          — money went back (§7.3). Both statuses NULL.
 * - REFUND_OWED / REFUND_PAID_OUT / REFUND_CANCELLED — the life of one PaymentRefund
 *                       (refunds R1a/R2a): recorded as owed, paid out, cancelled. Each
 *                       carries `payment_refund_id`; a cancellation also points
 *                       `transaction_id` at the Transaction holding its storno lines.
 * - PAYMENT_VOIDED    — a pending payment row was voided and reissued (§7.3).
 * - NOTE_ADDED        — an internal note an operator left on the order: the one
 *                       value that is not a change to the order at all. Both
 *                       statuses NULL, and `reason` holds the note itself.
 * - EDITED            — order-editing-design.md §9: an OrderEditor edit ran.
 *                       Both statuses NULL (an edit is not a transition,
 *                       §2), `transaction_id` points at the edit's own new
 *                       Transaction, `reason` holds the operator's own
 *                       optional note.
 * - TRACKING_RECORDED — order-editing-design.md §3: a courier tracking
 *                       number was entered or corrected while `shipped`.
 *                       Both statuses NULL, `reason` holds the tracking
 *                       number itself verbatim. A correction writes a
 *                       second row rather than rewriting the first
 *                       (append-only) — the admin view shows the latest one.
 *
 * - PAYMENT_RECEIPT_RECORDED — a bank transfer the merchant saw arrive was recorded
 *                       (refunds R4a-2, shipping-domain-design.md §7.2.20): `reason` is the
 *                       bank reference, `payment_id` and `payment_receipt_id` point at the
 *                       payment and the receipt, the key and hash mark the operation. Both
 *                       statuses NULL. An exact receipt is followed by `payment_confirmed`.
 * - PAYMENT_RECEIPT_CORRECTED / PAYMENT_MISMATCH_ACCEPTED — reserved for R4a-3 (a correction
 *                       of a receipt; the acceptance of a short or over transfer). Declared now so
 *                       one change serves all three; nothing writes them yet.
 *
 * - PAYMENT_CAPTURED  — a provider holds the money (PAY-3, ProviderPaymentRecorder). Both statuses NULL, `payment_id` set.
 * - PAYMENT_UNMATCHED — a provider holds money that did NOT settle the order. `payment_id` set, `reason` is a code of
 *                       EasyCo\Payment\Enums\PaymentUnmatchedReason: a screen shows its sentence, never the code.
 *
 * STORED AS A PLAIN STRING COLUMN, like every other enum column in this schema
 * (`orders.status`, `operational_sales_sale_lines.type`) — never a native DB
 * enum.
 */
enum OrderEventType: string
{
    case PLACED = 'placed';
    case STATUS_CHANGED = 'status_changed';
    case PAYMENT_CONFIRMED = 'payment_confirmed';
    case RETURNED = 'returned';
    case REFUNDED = 'refunded';
    case REFUND_OWED = 'refund_owed';
    case REFUND_PAID_OUT = 'refund_paid_out';
    case REFUND_CANCELLED = 'refund_cancelled';
    case PAYMENT_VOIDED = 'payment_voided';
    case NOTE_ADDED = 'note_added';
    case EDITED = 'edited';
    case TRACKING_RECORDED = 'tracking_recorded';
    case PAYMENT_RECEIPT_RECORDED = 'payment_receipt_recorded';
    case PAYMENT_RECEIPT_CORRECTED = 'payment_receipt_corrected';
    case PAYMENT_MISMATCH_ACCEPTED = 'payment_mismatch_accepted';
    // ACC-4b (acc-4-gdpr-design.md D8): the personal data of the order was anonymised after the retention period. Carries no reason, no status change.
    case ANONYMISED = 'anonymised';
    // COUR-2c: staff changed the delivery. No status change, no transaction; `reason` is the Bulgarian from → to line (holds personal data).
    case DELIVERY_CHANGED = 'delivery_changed';
    // VAL-4d: a guest order got its owner (the account whose verified email it was placed with, or the owner's «Добави»). No status change, no reason.
    case ACCOUNT_ATTACHED = 'account_attached';
    case PAYMENT_CAPTURED = 'payment_captured';
    case PAYMENT_UNMATCHED = 'payment_unmatched';
}
