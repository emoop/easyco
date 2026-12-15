<?php

namespace App\Filament\Resources\RoleResource\Pages;

use App\Filament\Concerns\ShowsStaffAdministrationRefusals;
use App\Filament\Resources\RoleResource;
use App\Services\Staff\StaffAdministration;
use App\Services\Staff\StaffAdministrationRefused;
use EasyCo\Staff\Persistence\Eloquent\RoleModel;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

/**
 * Write-interception per admin-panel-design.md §5. The write is StaffAdministration's (SEC-5c): a role is edited only when what it grants now and
 * what it will grant are within the actor's own permissions. RoleResource::canEdit() already keeps a system role from reaching this page; a
 * system role that gets here anyway is refused by the writer, as a field error.
 */
class EditRole extends EditRecord
{
    use ShowsStaffAdministrationRefusals;

    protected static string $resource = RoleResource::class;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            app(StaffAdministration::class)->updateRole((string) $record->id, (string) $data['name'], array_values($data['permissions'] ?? []));
        } catch (StaffAdministrationRefused $refusal) {
            $this->showRefusal($refusal);
        }

        return RoleModel::find($record->id);
    }
}
