<?php

namespace App\Services;

use EasyCo\Staff\Contracts\StaffRepository;
use EasyCo\Staff\Enums\Permission;

/**
 * SEC-5e (F16): the one question a QUEUED job asks before it does a staff member's work: «is the member of staff who started this still active, and do they still hold the
 * right it needs?». A job runs later, possibly long after the click; the staff member may have been deactivated or lost the permission in between, and the request that
 * queued the job checked only what was true then.
 *
 * Read from storage, never from a request-scoped memo: the staff member is loaded by id on every call (a worker keeps its process, not its request). NO staff member
 * (no id, an id that no longer exists) is a refusal, never a pass. The caller skips the work, logs by CODES only (never a name, an email or a filter's text) and writes nothing.
 */
final class QueuedActorGuard
{
    /** the code a skipped job logs */
    public const CODE = 'actor_not_allowed';

    public function __construct(
        private readonly StaffRepository $staff,
    ) {
    }

    /** @param  list<Permission>  $all  every one of them is needed */
    public function mayRunAll(?string $staffId, array $all): bool
    {
        $member = $this->member($staffId);

        if ($member === null) {
            return false;
        }

        foreach ($all as $permission) {
            if (! $member->can($permission)) {
                return false;
            }
        }

        return $all !== [];
    }

    /** @param  list<Permission>  $any  at least one of them is needed */
    public function mayRunAny(?string $staffId, array $any): bool
    {
        $member = $this->member($staffId);

        if ($member === null) {
            return false;
        }

        foreach ($any as $permission) {
            if ($member->can($permission)) {
                return true;
            }
        }

        return false;
    }

    /** the staff member, only when they exist and are active (Staff::can() is false for an inactive one as well; this says it once, here) */
    private function member(?string $staffId): ?\EasyCo\Staff\Staff
    {
        if ($staffId === null || trim($staffId) === '') {
            return null;
        }

        $member = $this->staff->findById($staffId);

        return $member !== null && $member->isActive() ? $member : null;
    }
}
