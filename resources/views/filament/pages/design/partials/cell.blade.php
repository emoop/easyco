<div class="ds-cell @if ($is('cell', $cell['id'])) ds-sel @endif @if (in_array($cell['id'], $invalid, true)) ds-bad @endif">
    <div class="ds-cell-head">
        <button type="button" class="ds-cell-title" aria-pressed="{{ $is('cell', $cell['id']) ? 'true' : 'false' }}" wire:click="selectCell('{{ $cell['id'] }}')">{{ $this->cellName($cell) }}</button>
    </div>
    @include('filament.pages.design.partials.chips', ['cell' => $cell])
    {{-- DES-PICK.2: the cell's own «+ Добави компонент» (aria-label: which row and cell) --}}
    <div class="ds-add" data-ds-add="{{ $cell['id'] }}">{{ ($this->addComponentAction)(['cell' => $cell['id'], 'where' => $this->cellWhere($cell['id'])]) }}</div>
</div>
