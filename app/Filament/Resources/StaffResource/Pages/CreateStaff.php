<?php

namespace App\Filament\Resources\StaffResource\Pages;

use App\Filament\Concerns\ShowsStaffAdministrationRefusals;
use App\Filament\Resources\StaffResource;
use App\Services\Staff\StaffAdministration;
use App\Services\Staff\StaffAdministrationRefused;
use EasyCo\Staff\Persistence\Eloquent\StaffModel;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

/** Write-interception per admin-panel-design.md §5: the write is StaffAdministration's (SEC-5c), which checks the actor's rights. */
class CreateStaff extends CreateRecord
{
    use ShowsStaffAdministrationRefusals;

    protected static string $resource = StaffResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        try {
            $staff = app(StaffAdministration::class)->createStaff((string) $data['email'], (string) $data['name'], (string) $data['password'], (string) $data['role_id']);
        } catch (StaffAdministrationRefused $refusal) {
            $this->showRefusal($refusal);
        }

        return StaffModel::find($staff->id());
    }
}
