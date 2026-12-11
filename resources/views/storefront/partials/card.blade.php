{{-- CARD-2: «Размери върху картата» (default ON). OFF: no size list and no product id (the id is only the sizes script's), so the page never asks for the sizes. With a badge at the bottom of the photo the badge and the sizes share ONE bottom row (badge left, sizes right), so the sizes can never cover it. --}}@php($sizesOn = app(\App\Storefront\Appearance\StorefrontAppearance::class)->catalogCardSizes())
<article class="sf-card"@if ($sizesOn) data-product-id="{{ $card->id }}"@endif>
    <a class="sf-card-link" href="{{ $card->url }}">
        @if ($card->image !== null)
            <div class="sf-card-image">@include('storefront.partials.image', ['image' => $card->image, 'eager' => $eager])@if ($card->secondImage !== null)<img class="sf-card-image-hover" alt="" width="{{ $card->secondImage->width }}" height="{{ $card->secondImage->height }}" decoding="async" hidden data-src="{{ $card->secondImage->src }}" data-srcset="{{ collect($card->secondImage->srcset)->map(fn ($source) => $source['url'].' '.$source['width'].'w')->implode(', ') }}" data-sizes="{{ $card->secondImage->sizesHint }}">@endif@if ($sizesOn && $card->badgesAt('image_bottom') === [])<ul class="sf-card-sizes" hidden aria-hidden="true"></ul>@endif@if ($card->badgesAt('top') !== [])@include('storefront.partials.badges', ['badges' => $card->badgesAt('top'), 'position' => 'top'])@endif@if ($card->badgesAt('image_bottom') !== [])@if ($sizesOn)<div class="sf-card-photo-bottom">@endif@include('storefront.partials.badges', ['badges' => $card->badgesAt('image_bottom'), 'position' => 'image_bottom'])@if ($sizesOn)<ul class="sf-card-sizes" hidden aria-hidden="true"></ul></div>@endif@endif</div>
        @else
            <div class="sf-card-image sf-image-placeholder"@if ($card->badgesAt('top') === [] && $card->badgesAt('image_bottom') === []) aria-hidden="true" role="presentation"@endif>@if ($card->badgesAt('top') !== [])@include('storefront.partials.badges', ['badges' => $card->badgesAt('top'), 'position' => 'top'])@endif@if ($card->badgesAt('image_bottom') !== [])@include('storefront.partials.badges', ['badges' => $card->badgesAt('image_bottom'), 'position' => 'image_bottom'])@endif</div>
        @endif
        @if ($card->brand !== null)
            <p class="sf-card-brand">{{ $card->brand['name'] }}</p>
        @endif
        <h3 class="sf-card-name{{ app(\App\Storefront\Appearance\StorefrontAppearance::class)->catalogCardNameLines() === 2 ? ' sf-card-name-2' : '' }}">{{ $card->name }}</h3>
    </a>
    @if ($card->price !== null || ! $card->inStock || $card->badgesAt('bottom') !== [])
        <div class="sf-card-footer">
            @if ($card->price !== null)
                @include('storefront.partials.price', ['price' => $card->price])
            @endif@if ($card->badgesAt('bottom') !== [])@include('storefront.partials.badges', ['badges' => $card->badgesAt('bottom'), 'position' => 'bottom'])@endif
            @if (! $card->inStock)
                <p class="sf-stock sf-stock-out">{{ __('storefront.out_of_stock') }}</p>
            @endif
        </div>
    @endif
</article>

