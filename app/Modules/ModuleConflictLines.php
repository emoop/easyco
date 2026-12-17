<?php

namespace App\Modules;

use App\Couriers\CourierDirectory;
use EasyCo\Modules\ModulePoints;
use EasyCo\Modules\ModuleRegistry;

/**
 * VAL-2e: the sentences «Модули» shows on the card of a module that was refused a seat («one module per point», module-api.md §13): what the seat is, the courier, the module that
 * holds it. The words live in `couriers.module_conflict` (the page itself names no courier). Nothing a module wrote reaches the screen but the NAME of the module that holds the
 * seat (which is the holder's own manifest name, shown on its own card too): the point and the courier are looked up in the core's words, and anything else is shown as `?`.
 */
final class ModuleConflictLines
{
    public function __construct(
        private readonly ModulePoints $points,
        private readonly ModuleRegistry $registry,
        private readonly CourierDirectory $couriers,
    ) {}

    /** @return list<string> */
    public function of(string $module): array
    {
        return array_map(function (array $conflict): string {
            $key = 'couriers.module_conflict.points.'.$conflict['point'];
            $point = preg_match('/^[a-z_]{1,32}$/D', $conflict['point']) === 1 && __($key) !== $key ? (string) __($key) : '?';

            return (string) __('couriers.module_conflict.line', [
                'point' => $point,
                'courier' => $this->couriers->displayName($conflict['subject']) ?? '?',
                'holder' => $this->registry->find($conflict['heldBy'])?->name ?? $conflict['heldBy'],
            ]);
        }, $this->points->conflictsOf($module));
    }
}
