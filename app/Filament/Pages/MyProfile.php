<?php

namespace App\Filament\Pages;

use App\Services\Staff\StaffAdministration;
use App\Services\Staff\StaffAdministrationRefused;
use App\Rules\PasswordRule;
use Filament\Auth\Pages\EditProfile;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Exposed;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * STAFF-2: «Моят профил», the panel's profile page (`->profile()` in AdminPanelProvider: the user menu links to it). Every ACTIVE staff member reaches it, with
 * no permission: it is behind the panel's own login only (StaffPanelUser::canAccessPanel() lets an inactive member out) and shows nothing but their own data.
 *
 * Name, email and role are shown, read-only (no mutator for name or email exists in the domain; the role is changed by another person through
 * StaffResource). The one form changes the member's OWN password through StaffAdministration::changeOwnPassword(), which checks the current password, counts
 * the wrong ones, applies the staff password policy and ends the member's other sessions. Filament's own EditProfile::save() is replaced: it writes the model.
 */
class MyProfile extends EditProfile
{
    #[Unexposed]
    public static function getLabel(): string
    {
        return __('profile.title');
    }

    protected function fillForm(): void
    {
        $user = $this->getUser();

        $this->form->fill([
            'name' => $user->getAttributeValue('name'),
            'email' => $user->getAttributeValue('email'),
            'role' => $user->role?->name,
            'current_password' => null,
            'new_password' => null,
            'new_password_confirmation' => null,
        ]);
    }

    #[Unexposed]
    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('profile.sections.account'))
                ->schema([
                    TextInput::make('name')->label(__('profile.fields.name'))->disabled()->dehydrated(false),
                    TextInput::make('email')->label(__('profile.fields.email'))->disabled()->dehydrated(false),
                    TextInput::make('role')->label(__('profile.fields.role'))->disabled()->dehydrated(false),
                ]),
            Section::make(__('profile.sections.password'))
                ->description(__('profile.sections.password_help'))
                ->schema([
                    TextInput::make('current_password')
                        ->label(__('profile.fields.current_password'))
                        ->password()
                        ->revealable()
                        ->autocomplete('current-password')
                        ->required(),
                    TextInput::make('new_password')
                        ->label(__('profile.fields.new_password'))
                        ->password()
                        ->revealable()
                        ->autocomplete('new-password')
                        // the shared PasswordPolicy, staff audience: the same rule as the staff form; the service checks it again
                        ->rule(fn (Get $get): PasswordRule => PasswordRule::staff((string) $get('email')))
                        ->confirmed()
                        ->required(),
                    TextInput::make('new_password_confirmation')
                        ->label(__('profile.fields.new_password_confirmation'))
                        ->password()
                        ->revealable()
                        ->autocomplete('new-password')
                        ->dehydrated(false)
                        ->required(),
                ]),
        ]);
    }

    #[Exposed]
    public function save(): void
    {
        $data = $this->form->getState();

        try {
            app(StaffAdministration::class)->changeOwnPassword((string) ($data['current_password'] ?? ''), (string) ($data['new_password'] ?? ''));
        } catch (StaffAdministrationRefused $refusal) {
            $this->data['new_password'] = null;
            $this->data['new_password_confirmation'] = null;

            if ($refusal->field !== null) {
                throw ValidationException::withMessages(['data.'.$refusal->field => $refusal->getMessage()]);
            }

            Notification::make()->title($refusal->getMessage())->danger()->send();

            return;
        }

        $this->data['current_password'] = null;
        $this->data['new_password'] = null;
        $this->data['new_password_confirmation'] = null;

        Notification::make()->title(__('profile.saved'))->success()->send();
    }

    protected function getSaveFormAction(): \Filament\Actions\Action
    {
        return parent::getSaveFormAction()->label(__('profile.save'));
    }
}
