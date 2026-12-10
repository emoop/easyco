<?php

namespace App\Services;

use App\Services\Exceptions\StaffPermissionDeniedException;
use EasyCo\Staff\Enums\Permission;

/**
 * SEC-4b (security review 2026-12-09, finding 9): a right a SERVICE checks itself, so a caller that bypasses the panel's
 * visibility rules (another screen, a console command, a direct call) is stopped where the money moves. The same
 * resolution as RefundPermissionPolicy and PaymentReconcilePolicy, its twins: the staff member logged into the panel
 * (PanelStaffActor), their permissions through AuthenticatedStaffResolver — the same two collaborators the panel's
 * own visibility checks use, so the panel and the service cannot disagree.
 *
 * FAIL CLOSED: NO acting staff member (a console command, a queued job, an unauthenticated caller) is a refusal, not a pass.
 *
 * Used today for REFUND_CANCEL (RefundStatusChanger::cancelOwed) and ORDER_DISCOUNT (a manual line discount in
 * OrderEditor / OrderLineEditor, a manual delivery price in OrderDeliveryChanger).
 */
final class StaffPermissionPolicy
{
    public function __construct(
        private readonly PanelStaffActor $actor,
        private readonly AuthenticatedStaffResolver $staff,
    ) {
    }

    public function may(Permission $permission): bool
    {
        $actor = $this->actor->current();

        if ($actor === null) {
            return false;
        }

        $staff = $this->staff->resolveById((string) $actor->getAuthIdentifier());

        return $staff !== null && $staff->can($permission);
    }

    /** @throws StaffPermissionDeniedException */
    public function assert(Permission $permission): void
    {
        if (! $this->may($permission)) {
            throw new StaffPermissionDeniedException($permission);
        }
    }
}
