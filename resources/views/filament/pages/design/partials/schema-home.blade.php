{{-- The «Начална» schema (HP-1): the home page as ONE ordered list of sections (the tree's one row and one cell stay hidden). The «Общи настройки» button selects the layout (the spacing between the sections); a click on a
     section selects it; the selected one has ↑ ↓ and × (a hidden section stays in the list). --}}
@php
    $selected = $this->selected;
    $is = static fn (string $kind, string $id): bool => $selected !== null && $selected['kind'] === $kind && $selected['id'] === $id;
    $invalid = $this->invalid;
    $cell = $this->tree['main']['rows'][0]['cells'][0] ?? ['id' => '', 'items' => []];
    $gap = (string) ($this->tree['main']['props']['spacing'] ?? \App\Storefront\Home\HomeCatalog::DEFAULT_SPACING);
@endphp
<section class="ds-schema" aria-labelledby="ds-schema-title">
    <h2 class="ds-h" id="ds-schema-title">{{ __('design.zones.home') }}</h2>
    <p class="ds-note">{{ __('design.home.order_hint') }}</p>

    <button type="button" class="ds-layout-head @if ($is('layout', 'main')) ds-sel @endif @if (in_array('main', $invalid, true)) ds-bad @endif" aria-pressed="{{ $is('layout', 'main') ? 'true' : 'false' }}" wire:click="selectLayout('main')">
        {{ __('design.home.general') }} <small>{{ __('design.home.gap_now', ['px' => $gap]) }}</small>
    </button>

    <ol class="ds-chips ds-chips-list">
        @foreach ($cell['items'] as $node)
            @include('filament.pages.design.partials.home-chip', ['node' => $node])
            @if ($node['type'] === \App\Storefront\Home\ContainerBlock::TYPE)
                {{-- DES-CONT: the container's own list, indented, with its own «+ Добави компонент» --}}
                <li class="ds-children">
                    <ol class="ds-chips ds-chips-list">
                        @foreach ($node['children'] ?? [] as $child)
                            @include('filament.pages.design.partials.home-chip', ['node' => $child])
                        @endforeach
                    </ol>
                    <div class="ds-add" data-ds-add="{{ $node['id'] }}">{{ ($this->addComponentAction)(['container' => $node['id']]) }}</div>
                </li>
            @endif
        @endforeach
    </ol>

    <div class="ds-add" data-ds-add>{{ $this->addComponentAction }}</div>
</section>
