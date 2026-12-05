<?php

namespace App\Filament\Design\Zones;

/** DES-PICK: a tree zone whose ONE list takes new components from the «+ Добави компонент» picker: what its palette offers is what the picker offers; this only gives a tile its look. */
interface HasComponentPicker extends HasOneCell
{
    /** @return array{group?: string, icon?: string, description?: string} the component's own metadata ([] = «Други») */
    public function pickerMeta(string $type): array;
}
