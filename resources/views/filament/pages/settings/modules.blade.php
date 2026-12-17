{{-- MOD-3: «Настройки → Модули». Generic: one card per installed module; the page names none. A typed licence key is write-only (never rendered back). --}}
<x-filament-panels::page>
    @php($cards = $this->cards())

    <p class="text-sm text-gray-600 dark:text-gray-400">{{ __('modules.page.intro') }}</p>

    @if ($cards === [])
        <x-filament::section>
            <p class="font-medium">{{ __('modules.page.empty') }}</p>
            <p class="text-sm text-gray-600 dark:text-gray-400">{{ __('modules.page.empty_help') }}</p>
        </x-filament::section>
    @endif

    @foreach ($cards as $card)
        <x-filament::section :heading="$card['name']" wire:key="module-{{ $card['code'] }}">
            <dl class="grid gap-x-6 gap-y-1 text-sm sm:grid-cols-2">
                <div><dt class="inline text-gray-500">{{ __('modules.card.version') }}:</dt> <dd class="inline">{{ $card['version'] }}</dd></div>
                <div><dt class="inline text-gray-500">{{ __('modules.card.released') }}:</dt> <dd class="inline">{{ $card['released'] }}</dd></div>
                <div><dt class="inline text-gray-500">{{ __('modules.card.package') }}:</dt> <dd class="inline">{{ $card['package'] }}</dd></div>
                @if ($card['usable'])
                    <div><dt class="inline text-gray-500">{{ __('modules.card.api') }}:</dt> <dd class="inline">{{ $card['api'] }}</dd></div>
                @endif
            </dl>

            @foreach ($card['conflicts'] as $conflict)
                <p class="mt-3 text-sm text-warning-600" data-module-conflict>{{ $conflict }}</p>
            @endforeach

            @if (! $card['usable'])
                <p class="mt-3 text-sm text-danger-600">{{ __('modules.card.refused', ['reason' => $card['refusal']]) }}</p>
            @elseif (! $card['compatible'])
                <p class="mt-3 text-sm text-gray-600 dark:text-gray-400">{{ __('modules.card.incompatible_note') }}</p>
            @else
                <div class="mt-4 flex flex-wrap items-center gap-3">
                    <span class="text-sm font-medium">{{ __('modules.card.enabled') }}:
                        <x-filament::badge :color="$card['enabled'] ? 'success' : 'gray'" class="inline-flex">{{ __($card['enabled'] ? 'modules.card.yes' : 'modules.card.no') }}</x-filament::badge>
                    </span>
                    @if ($card['enabled'])
                        <x-filament::button color="gray" size="sm" wire:click="mountAction('switchOff', { code: '{{ $card['code'] }}' })">{{ __('modules.card.turn_off') }}</x-filament::button>
                    @else
                        <x-filament::button size="sm" wire:click="turnOn('{{ $card['code'] }}')">{{ __('modules.card.turn_on') }}</x-filament::button>
                    @endif
                </div>

                @php($licence = $card['licence'])
                <div class="mt-5 border-t border-gray-200 pt-4 dark:border-white/10">
                    <h3 class="text-sm font-semibold">{{ __('modules.licence.heading') }}</h3>
                    <p class="mt-1 text-sm {{ $licence['ok'] ? 'text-success-600' : 'text-warning-600' }}">{{ $licence['sentence'] }}</p>

                    @if ($licence['kid'] !== null)
                        <dl class="mt-2 grid gap-x-6 gap-y-1 text-sm sm:grid-cols-2">
                            <div><dt class="inline text-gray-500">{{ __('modules.licence.key_id') }}:</dt> <dd class="inline">{{ $licence['kid'] }}</dd></div>
                            <div><dt class="inline text-gray-500">{{ __('modules.licence.edition') }}:</dt> <dd class="inline">{{ $licence['edition'] }}</dd></div>
                            <div><dt class="inline text-gray-500">{{ __('modules.licence.domains') }}:</dt> <dd class="inline">{{ implode(', ', $licence['domains']) }}</dd></div>
                            <div><dt class="inline text-gray-500">{{ __('modules.licence.updates_until') }}:</dt> <dd class="inline">{{ $licence['until'] }}</dd></div>
                        </dl>
                    @endif
                    @if ($licence['tail'] !== null)
                        <p class="mt-1 text-sm"><span class="text-gray-500">{{ __('modules.licence.tail') }}:</span> <span class="font-mono">…{{ $licence['tail'] }}</span></p>
                    @endif

                    <div x-data="{ key: '' }">
                    <div class="mt-3 max-w-xl">
                        <label class="text-sm font-medium" for="key-{{ $card['code'] }}">{{ __('modules.licence.field') }}</label>
                        <x-filament::input.wrapper>
                            <x-filament::input id="key-{{ $card['code'] }}" type="password" autocomplete="off" spellcheck="false" x-model="key" :placeholder="__('modules.licence.field_placeholder')" />
                        </x-filament::input.wrapper>
                        <p class="mt-1 text-xs text-gray-500">{{ __('modules.licence.field_help') }}</p>
                    </div>
                    <div class="mt-3 flex flex-wrap gap-3">
                        <x-filament::button size="sm" x-on:click="$wire.saveKey('{{ $card['code'] }}', key).then(() => key = '')">{{ __('modules.licence.save') }}</x-filament::button>
                        @if ($licence['stored'])
                            <x-filament::button size="sm" color="danger" outlined wire:click="mountAction('removeKey', { code: '{{ $card['code'] }}' })">{{ __('modules.licence.remove') }}</x-filament::button>
                        @endif
                    </div>
                    </div>
                </div>
            @endif
        </x-filament::section>
    @endforeach

    <x-filament::section>
        <label class="flex items-start gap-3">
            <x-filament::input.checkbox wire:model.live="hintsHidden" />
            <span>
                <span class="text-sm font-medium">{{ __('modules.hints.label') }}</span>
                <span class="block text-xs text-gray-500">{{ __('modules.hints.help') }}</span>
            </span>
        </label>
    </x-filament::section>
</x-filament-panels::page>
