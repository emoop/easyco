<?php

namespace App\Filament\Resources\StaffResource\Pages;

use App\Filament\Concerns\ShowsStaffAdministrationRefusals;
use App\Filament\Resources\StaffResource;
use App\Services\Staff\StaffAdministration;
use App\Services\Staff\StaffAdministrationRefused;
use EasyCo\Staff\Persistence\Eloquent\StaffModel;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

/**
 * Write-interception per admin-panel-design.md §5. The write is StaffAdministration's (SEC-5c): it checks the actor's rights, keeps at least one
 * active administrator (under a lock; this page used to count all active staff, without one) and refuses a change of one's own role or active flag.
 */
class EditStaff extends EditRecord
{
    use ShowsStaffAdministrationRefusals;

    protected static string $resource = StaffResource::class;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            app(StaffAdministration::class)->updateStaff(
                (string) $record->id,
                roleId: isset($data['role_id']) ? (string) $data['role_id'] : null,
                password: filled($data['password'] ?? null) ? (string) $data['password'] : null,
                isActive: array_key_exists('is_active', $data) ? (bool) $data['is_active'] : null,
            );
        } catch (StaffAdministrationRefused $refusal) {
            $this->showRefusal($refusal);
        }

        return StaffModel::find($record->id);
    }
}
