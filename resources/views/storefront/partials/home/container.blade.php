{{-- DES-CONT, home section `container`: the sections inside it, printed as the page prints its own (the same classes and partials). The colours, padding and lines are classes on the wrapping <section>. --}}
<div class="sf-hp sf-hp-gap-{{ $item['gap'] }}">
    @foreach ($item['children'] as $child)
@if ($child['type'] === 'spacer')
        @include($child['view'], ['item' => $child])
@else
        <section class="{{ $child['class'] }}">
            @include($child['view'], ['item' => $child])
        </section>
@endif
    @endforeach
</div>
