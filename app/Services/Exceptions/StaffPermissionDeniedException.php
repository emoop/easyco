<?php

namespace App\Services\Exceptions;

use EasyCo\Staff\Enums\Permission;
use RuntimeException;

/**
 * SEC-4b: a service refused an action because the acting staff member does not hold $permission, or there is no acting
 * staff member at all (fail closed) — StaffPermissionPolicy. Thrown before anything is written. The message is a
 * translated sentence (orders.staff_permission_denied.{permission}), shown by the panel as the refusal's body.
 */
final class StaffPermissionDeniedException extends RuntimeException
{
    public function __construct(public readonly Permission $permission)
    {
        parent::__construct(__('orders.staff_permission_denied.'.$permission->value));
    }
}
