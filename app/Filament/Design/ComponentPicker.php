<?php

namespace App\Filament\Design;

use Closure;
use Filament\Actions\Action;
use Filament\Support\Enums\SlideOverPosition;
use Filament\Support\Enums\Width;

/**
 * DES-PICK: «+ Добави компонент» — ONE slide-over from the left (full width on a phone) with a search field and tiles by group, for every zone that adds components from a list. The zone says WHICH
 * components it offers (its own «allowed here» list, the one its validator uses); a component's own metadata (`picker` => group, icon, description lang key) only says how its tile looks. A component
 * that declares nothing, or an unknown group, is still offered: in «Други», with a default icon. A tile calls the mounted action with `type`; the action that owns the picker checks it again.
 */
final class ComponentPicker
{
    /** the groups in the order they are drawn; `other` is the last */
    public const GROUPS = ['content', 'products', 'layout', 'navigation', 'other'];

    public const DEFAULT_ICON = 'heroicon-o-puzzle-piece';

    /** @param  Closure(array<string, mixed>): list<array{type: string, label: string, picker?: array{group?: string, icon?: string, description?: string}, reason?: ?string}>  $entries  given the mounted action's arguments */
    public static function configure(Action $action, Closure $entries): Action
    {
        return $action
            ->label(static fn (): string => (string) __('design.picker.add'))
            ->icon('heroicon-m-plus')
            ->color('gray')
            ->slideOver()
            ->slideOverPosition(SlideOverPosition::Start)
            ->modalWidth(Width::Medium)
            ->modalHeading(static fn (): string => (string) __('design.picker.title'))
            ->modalSubmitAction(false)
            ->modalCancelAction(false)
            ->modalContent(static fn (array $arguments) => view('filament.pages.design.partials.picker', ['groups' => self::groups($entries($arguments))]));
    }

    /**
     * The tiles by group; a group with no tile is left out.
     *
     * @param  list<array<string, mixed>>  $entries
     * @return array<string, list<array{type: string, label: string, description: string, icon: string, reason: ?string, hint: ?string}>>
     */
    public static function groups(array $entries): array
    {
        $groups = array_fill_keys(self::GROUPS, []);

        foreach ($entries as $entry) {
            $meta = $entry['picker'] ?? [];
            $group = in_array($meta['group'] ?? null, self::GROUPS, true) ? $meta['group'] : 'other';
            $groups[$group][] = [
                'type' => $entry['type'],
                'label' => $entry['label'],
                'description' => isset($meta['description']) ? (string) __($meta['description']) : '',
                'icon' => $meta['icon'] ?? self::DEFAULT_ICON,
                'reason' => $entry['reason'] ?? null,
                'hint' => $entry['hint'] ?? null,
            ];
        }

        return array_filter($groups);
    }
}
