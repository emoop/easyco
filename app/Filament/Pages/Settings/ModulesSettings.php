<?php

namespace App\Filament\Pages\Settings;

use App\Filament\Concerns\AuthorizesViaStaffPermission;
use App\Filament\NavigationGroup;
use App\Modules\ModuleConflictLines;
use App\Modules\ModuleHints;
use App\Services\ActivityLogger;
use BackedEnum;
use EasyCo\Modules\LicenceChecker;
use EasyCo\Modules\LicenceResult;
use EasyCo\Modules\LicenceState;
use EasyCo\Modules\ModuleInfo;
use EasyCo\Modules\ModuleRegistry;
use EasyCo\Modules\ModuleSettings;
use EasyCo\Modules\ModuleState;
use EasyCo\Staff\Enums\Permission;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Artisan;
use Illuminate\View\View;

/**
 * MOD-3: «Настройки → Модули» (paid-modules-design.md §3.5, §3.6, §8.6). One card per INSTALLED module, read from ModuleRegistry; the page names no module.
 * Permission MODULES_MANAGE: checked on open, on every Livewire request and again in every write.
 *
 * What a card can do: switch the module on or off (off asks first), enter or remove its licence key, and (once for the page) hide the hints about modules.
 * A switch change signals the queue workers to restart (the same effect as `php artisan queue:restart`): the module list is read once per process.
 *
 * THE KEY IS WRITE-ONLY, like the other secrets in the settings: the field is never filled, and a typed key lives only in the browser until «Запази» sends it as the argument of
 * one call: it is never a property of the component, so it never rides in a snapshot; the page shows only the NON-secret facts of the stored key (id, edition, domains, date) and the last 6 characters, and the journal records THAT
 * the key changed or was removed, never a character of it. NOTHING HERE IS ON A CUSTOMER PATH.
 */
class ModulesSettings extends Page
{
    use AuthorizesViaStaffPermission;

    /** The longest licence key text accepted (MOD-4). A real key is a few hundred characters. */
    public const KEY_MAX_LENGTH = 4096;

    protected string $view = 'filament.pages.settings.modules';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-puzzle-piece';

    protected static ?string $slug = 'modules';

    public bool $hintsHidden = false;

    public function getTitle(): string
    {
        return __('modules.page.title');
    }

    public static function getNavigationLabel(): string
    {
        return __('modules.page.navigation_label');
    }

    public static function getNavigationGroup(): NavigationGroup
    {
        return NavigationGroup::ADMIN;
    }

    public static function getNavigationSort(): ?int
    {
        return 36;
    }

    protected static function accessPermission(): ?Permission
    {
        return Permission::MODULES_MANAGE;
    }

    public static function canAccess(): bool
    {
        return static::staffCanForAction(static::accessPermission());
    }

    private function guard(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function mount(): void
    {
        $this->guard();
        $this->hintsHidden = app(ModuleHints::class)->hidden();
    }

    // --- the cards ------------------------------------------------------------------------------------------------------

    /**
     * What the view shows, one entry per installed module. The registry is read once per process, so «switched on» is asked of the setting itself: it is what
     * the next request will see.
     *
     * @return list<array<string, mixed>>
     */
    public function cards(): array
    {
        $registry = app(ModuleRegistry::class);
        $settings = app(ModuleSettings::class);
        $checker = app(LicenceChecker::class);
        $conflicts = app(ModuleConflictLines::class);

        return array_map(function (ModuleInfo $info) use ($registry, $settings, $checker, $conflicts): array {
            $usable = $info->manifest !== null && $info->state !== ModuleState::INVALID;
            $licence = $usable ? $checker->check($info) : null;
            $api = $info->state === ModuleState::INCOMPATIBLE
                ? __('modules.card.api_bad', ['required' => $info->manifest?->requiresModuleApi() ?? '', 'core' => $registry->moduleApi()])
                : __('modules.card.api_ok');

            return [
                'code' => $info->code,
                'name' => $info->name,
                'version' => $info->version,
                'released' => $info->releasedOn,
                'package' => $info->package,
                'usable' => $usable,
                'compatible' => $info->isCompatible(),
                'api' => $usable ? $api : null,
                'refusal' => $usable ? null : ($info->reasons[0]->detail ?? ''),
                'enabled' => $info->isCompatible() && $settings->isEnabled($info->code),
                'conflicts' => $conflicts->of($info->code),
                'licence' => $licence === null || ! $info->isCompatible() ? null : [
                    'sentence' => $this->sentence($licence, $info),
                    'ok' => $licence->isLicensed(),
                    'kid' => $licence->kid,
                    'edition' => $licence->edition === null ? null : __('modules.licence.edition_names.'.$licence->edition),
                    'domains' => $licence->domains,
                    'until' => $licence->updatesUntil,
                    'tail' => $licence->state === LicenceState::MISSING ? null : $checker->tail($info->code),
                    'stored' => $licence->state !== LicenceState::MISSING,
                ],
            ];
        }, $registry->modules());
    }

    /** One plain sentence per state (the page never shows the checker's English detail). */
    private function sentence(LicenceResult $licence, ModuleInfo $info): string
    {
        return match ($licence->state) {
            LicenceState::LICENSED => __('modules.licence.state.licensed', ['until' => $licence->updatesUntil]),
            LicenceState::MISSING => match ($licence->detail) {
                LicenceChecker::UNREADABLE => __('modules.licence.state.unreadable'),
                LicenceChecker::UNAVAILABLE => __('modules.licence.state.unavailable'),
                default => __('modules.licence.state.missing'),
            },
            LicenceState::INVALID => __('modules.licence.state.invalid'),
            LicenceState::DOMAIN_MISMATCH => __('modules.licence.state.domain_mismatch', ['expected' => implode(', ', $licence->domains), 'actual' => app(\EasyCo\Modules\LicenceVerifier::class)->shopHost()]),
            LicenceState::EXPIRED_FOR_VERSION => __('modules.licence.state.expired_for_version', ['released' => $info->releasedOn, 'until' => (string) $licence->updatesUntil]),
        };
    }

    // --- the switch -------------------------------------------------------------------------------------------------------

    public function switchOffAction(): Action
    {
        return Action::make('switchOff')
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments): string => __('modules.switch.off_heading', ['name' => $this->nameOf((string) ($arguments['code'] ?? ''))]))
            ->modalDescription(__('modules.switch.off_body'))
            ->modalSubmitActionLabel(__('modules.switch.off_confirm'))
            ->action(function (array $arguments): void {
                $this->setEnabled((string) ($arguments['code'] ?? ''), false);
            });
    }

    public function removeKeyAction(): Action
    {
        return Action::make('removeKey')
            ->requiresConfirmation()
            ->modalHeading(__('modules.licence.remove_heading'))
            ->modalDescription(__('modules.licence.remove_body'))
            ->modalSubmitActionLabel(__('modules.licence.remove'))
            ->color('danger')
            ->action(function (array $arguments): void {
                $this->removeKey((string) ($arguments['code'] ?? ''));
            });
    }

    public function turnOn(string $code): void
    {
        $this->setEnabled($code, true);
    }

    /** Called only by the confirmed action (off) or turnOn(): the permission and the module are checked here, whoever calls. */
    private function setEnabled(string $code, bool $enabled): void
    {
        $this->guard();
        $info = $this->installed($code);

        if (! $info->isCompatible()) {
            return;
        }

        $settings = app(ModuleSettings::class);
        if ($settings->isEnabled($code) === $enabled) {
            return;
        }

        $settings->setEnabled($code, $enabled);
        app(ActivityLogger::class)->logFieldChanged('module', $code, 'state', $enabled ? 'disabled' : 'enabled', $enabled ? 'enabled' : 'disabled');

        // The module list is read once per process: tell the queue workers to restart (what `php artisan queue:restart` does).
        Artisan::call('queue:restart');

        Notification::make()->title(__($enabled ? 'modules.switch.on_done' : 'modules.switch.off_done'))->success()->send();
    }

    // --- the key ----------------------------------------------------------------------------------------------------------

    /** The typed key arrives as the argument of this call (the field lives in the browser only): it is never a property of the component, so no snapshot can hold it. */
    public function saveKey(string $code, string $key = ''): void
    {
        $this->guard();
        $this->installed($code);

        $text = trim($key);

        if ($text === '') {
            Notification::make()->title(__('modules.licence.empty_field'))->warning()->send();

            return;
        }

        // A real key is a few hundred characters; anything past this is a mistake (a pasted file) and is never stored or decoded.
        if (mb_strlen($text) > self::KEY_MAX_LENGTH) {
            Notification::make()->title(__('modules.licence.too_long', ['max' => self::KEY_MAX_LENGTH]))->warning()->send();

            return;
        }

        app(LicenceChecker::class)->save($code, $text);
        app(ActivityLogger::class)->logFieldChanged('module', $code, 'licence', null, 'changed');

        Notification::make()->title(__('modules.licence.saved'))->success()->send();
    }

    private function removeKey(string $code): void
    {
        $this->guard();
        $this->installed($code);

        app(LicenceChecker::class)->forget($code);
        app(ActivityLogger::class)->logFieldChanged('module', $code, 'licence', null, 'removed');

        Notification::make()->title(__('modules.licence.removed'))->success()->send();
    }

    // --- the hints switch -------------------------------------------------------------------------------------------------

    public function updatedHintsHidden(): void
    {
        $this->guard();

        app(ModuleHints::class)->setHidden($this->hintsHidden);
        app(ActivityLogger::class)->logFieldChanged('module_hints', 'hidden', 'hidden', $this->hintsHidden ? '0' : '1', $this->hintsHidden ? '1' : '0');

        Notification::make()->title(__('modules.hints.saved'))->success()->send();
    }

    // --- helpers ----------------------------------------------------------------------------------------------------------

    /** A module that is installed (404 otherwise: a made-up code from a hand-made request does nothing). */
    private function installed(string $code): ModuleInfo
    {
        $info = app(ModuleRegistry::class)->find($code);
        abort_if($info === null || $info->manifest === null, 404);

        return $info;
    }

    private function nameOf(string $code): string
    {
        return app(ModuleRegistry::class)->find($code)?->name ?? $code;
    }
}
