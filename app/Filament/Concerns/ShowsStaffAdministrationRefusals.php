<?php

namespace App\Filament\Concerns;

use App\Services\Staff\StaffAdministrationRefused;
use Filament\Notifications\Notification;
use Illuminate\Validation\ValidationException;

/**
 * SEC-5c: a page that writes through StaffAdministration shows its refusal where it belongs: as an error on the form field the refusal names,
 * or, when it names none, as a notification that stops the save. Nothing was written either way.
 */
trait ShowsStaffAdministrationRefusals
{
    protected function showRefusal(StaffAdministrationRefused $refusal): never
    {
        if ($refusal->field !== null) {
            throw ValidationException::withMessages(['data.'.$refusal->field => $refusal->getMessage()]);
        }

        Notification::make()->title($refusal->getMessage())->danger()->send();

        $this->halt();
    }
}
