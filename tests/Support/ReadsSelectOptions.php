<?php

namespace Tests\Support;

use Filament\Forms\Components\Select;
use Livewire\Features\SupportTesting\Testable;

/**
 * What a searchable Filament select offers, read the way the browser reads it: since Filament 5.12 the options of a
 * closure-backed select are no longer embedded in the page, they are fetched when the dropdown is opened.
 */
trait ReadsSelectOptions
{
    /** The key of the VISIBLE select with this name in the given schema of the component. */
    private function selectKey(Testable $screen, string $schema, string $name): string
    {
        $select = $screen->instance()->getSchema($schema)?->getComponent(
            static fn ($component): bool => $component instanceof Select && $component->getName() === $name,
        );

        $this->assertNotNull($select, "No visible select «{$name}» in «{$schema}».");

        return $select->getKey();
    }

    /** @return array<int, array<string, mixed>> */
    private function fetchedOptions(Testable $screen, string $key): array
    {
        $options = $screen->instance()->callSchemaComponentMethod($key, 'getOptionsForJs');

        $this->assertIsArray($options, "The select «{$key}» did not answer with options.");

        return $options;
    }

    /** @return array<int, string> the labels of an ungrouped select */
    private function offeredOptions(Testable $screen, string $key): array
    {
        return array_column($this->fetchedOptions($screen, $key), 'label');
    }

    /** @return array<string, array<int, string>> group label => option labels */
    private function offeredGroups(Testable $screen, string $key): array
    {
        $groups = [];

        foreach ($this->fetchedOptions($screen, $key) as $group) {
            $groups[$group['label']] = array_column($group['options'], 'label');
        }

        return $groups;
    }
}
