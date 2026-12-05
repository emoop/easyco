{{-- One section of the «Начална» list (or of a container's list). $node; $is, $invalid come from the schema. A container that holds components asks before it goes. --}}
@php($on = $is('node', $node['id']))
<li class="ds-chip @if ($on) ds-sel @endif @if (in_array($node['id'], $invalid, true)) ds-bad @endif" data-ds-component="{{ $node['type'] }}">
    <button type="button" class="ds-chip-main" aria-pressed="{{ $on ? 'true' : 'false' }}" wire:click="selectNode('{{ $node['id'] }}')">
        {{ $this->typeLabel($node['type']) }}
        @if (($summary = $this->summary($node)) !== '')<small>{{ $summary }}</small>@endif
    </button>
    @if ($on)
        <span class="ds-moves">
            <button type="button" class="ds-icon-btn" aria-label="{{ __('design.actions.move_up') }}" title="{{ __('design.actions.move_up') }}" wire:click="moveNode('{{ $node['id'] }}', 'up')" @disabled(! $this->canMove($node['id'], 'up'))>↑</button>
            <button type="button" class="ds-icon-btn" aria-label="{{ __('design.actions.move_down') }}" title="{{ __('design.actions.move_down') }}" wire:click="moveNode('{{ $node['id'] }}', 'down')" @disabled(! $this->canMove($node['id'], 'down'))>↓</button>
            <button type="button" class="ds-icon-btn ds-danger" aria-label="{{ __('design.actions.remove') }}" title="{{ __('design.actions.remove') }}" wire:click="{{ ($node['children'] ?? []) === [] ? "removeNode('".$node['id']."')" : "mountAction('removeContainer', { id: '".$node['id']."' })" }}">×</button>
        </span>
    @endif
</li>
