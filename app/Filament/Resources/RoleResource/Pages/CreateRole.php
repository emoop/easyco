<?php

namespace App\Filament\Resources\RoleResource\Pages;

use App\Filament\Concerns\ShowsStaffAdministrationRefusals;
use App\Filament\Resources\RoleResource;
use App\Services\Staff\StaffAdministration;
use App\Services\Staff\StaffAdministrationRefused;
use EasyCo\Staff\Persistence\Eloquent\RoleModel;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

/**
 * Write-interception per admin-panel-design.md §5: the write is StaffAdministration's (SEC-5c), which accepts only permissions the actor holds
 * themself. Always a non-system role: Role::create() has no isSystem parameter, so nothing a user submits can influence it.
 */
class CreateRole extends CreateRecord
{
    use ShowsStaffAdministrationRefusals;

    protected static string $resource = RoleResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        try {
            $role = app(StaffAdministration::class)->createRole((string) $data['name'], array_values($data['permissions'] ?? []));
        } catch (StaffAdministrationRefused $refusal) {
            $this->showRefusal($refusal);
        }

        return RoleModel::find($role->id());
    }
}
