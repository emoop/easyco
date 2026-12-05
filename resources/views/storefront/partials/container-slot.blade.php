{{-- DES-CONT: a «Контейнер» slot of «Под галерията»: its classes (closed lists, ContainerBlock) around the slots inside it. $slot = {container, slots, heading}, $n = the slot's number on the page. --}}
<div class="sf-below-container {{ $slot['container'] }}">
    @if (($slot['heading'] ?? null) !== null)
        <div class="sf-hp sf-hp-gap-0">
            <section class="sf-hp-section sf-hp-heading">
                @include('storefront.partials.home.heading', ['item' => ['settings' => ['text' => $slot['heading'], 'level' => 'h2', 'lines' => 'lines', 'thickness' => '1']]])
            </section>
        </div>
    @endif
    @foreach ($slot['slots'] as $one)
        @if (isset($one['spacer']))
            @include('storefront.partials.spacer-slot', ['slot' => $one])
        @elseif (isset($one['tabs']))
            @include('storefront.partials.product-tabs', ['slot' => $one, 'n' => $n.'-'.$loop->iteration])
        @else
            @include('storefront.partials.listing-slot', ['slot' => $one, 'where' => 'bottom', 'heading' => $one['heading']])
        @endif
    @endforeach
</div>
