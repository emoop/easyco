<?php

namespace App\Filament\Design\Zones;

/**
 * DES-PICK.2: a tree zone of rows and cells (the header, the footer) whose every cell has its own «+ Добави компонент». What a cell offers is what the zone's palette() says for that cell (its own rules
 * and limits, with the reason for a component at its most); this only gives a tile its look.
 */
interface HasCellComponentPicker
{
    /** @return array{group?: string, icon?: string, description?: string} the component's own metadata ([] = «Други») */
    public function pickerMeta(string $type): array;
}
