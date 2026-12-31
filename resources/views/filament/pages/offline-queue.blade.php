<x-filament-panels::page>
    <div class="space-y-6">
        {{-- Filament's callout renders its heading as <h4> (out of order under the page's <h1>) and ignores the default slot, so the text goes in the description. --}}
        <x-filament::callout icon="heroicon-o-information-circle" color="info">
            <x-slot name="description">
                <strong class="font-semibold">{{ __('Scan while offline') }}</strong>
                {{ __('Open DevTools, switch the Network tab to Offline, then scan PRD-1001 three times. The scans are held, not applied: the table below does not change. Go back online and they are sent in order, exactly once each.') }}
            </x-slot>
        </x-filament::callout>

        <form wire:submit="submit" class="space-y-4">
            {{ $this->form }}

            <p class="text-xs text-gray-500 dark:text-gray-400">
                {{ __('Saving while scans are still held is blocked by the submit guard. Wait for “All sent”, then finish.') }}
            </p>

            <div class="flex flex-wrap items-center gap-3">
                <x-filament::button type="submit" icon="heroicon-o-check-circle">
                    {{ __('Finish receiving') }}
                </x-filament::button>

                <x-filament::button
                    type="button"
                    color="gray"
                    wire:click="submit"
                    data-qr-guard-submit
                >
                    {{ __('Finish (Livewire action guard)') }}
                </x-filament::button>
            </div>
        </form>

        <x-filament::section heading="{{ __('Stock the server applied') }}" description="{{ __('Read from the products table on every render. “Added here” counts units since you opened this page.') }}" compact>
            <table class="w-full text-sm" data-testid="offline-queue-stock">
                <thead>
                    <tr class="text-left text-xs text-gray-500 dark:text-gray-400">
                        <th class="py-1 pe-4 font-medium">{{ __('SKU') }}</th>
                        <th class="py-1 pe-4 font-medium">{{ __('Product') }}</th>
                        <th class="py-1 pe-4 text-end font-medium">{{ __('Stock') }}</th>
                        <th class="py-1 text-end font-medium">{{ __('Added here') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($this->getStockRows() as $row)
                        <tr class="border-t border-gray-100 dark:border-gray-800" wire:key="stock-{{ $row['sku'] }}">
                            <td class="py-2 pe-4 font-mono">{{ $row['sku'] }}</td>
                            <td class="py-2 pe-4">{{ $row['name'] }}</td>
                            <td class="py-2 pe-4 text-end tabular-nums" data-stock="{{ $row['sku'] }}">{{ $row['stock'] }}</td>
                            <td class="py-2 text-end font-semibold tabular-nums" data-added="{{ $row['sku'] }}">+{{ $row['added'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </x-filament::section>
    </div>
</x-filament-panels::page>
