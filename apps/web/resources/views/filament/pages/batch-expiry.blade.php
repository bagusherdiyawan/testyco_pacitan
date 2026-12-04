<x-filament-panels::page>
    <div class="ty-stack">
        @if(count($stores) > 1)
            <div class="ty-card">
                <div class="ty-bar-group">
                    <span class="ty-bar-label">Toko / Gudang:</span>
                    @foreach($stores as $s)
                        <x-filament::button
                            size="sm"
                            :color="$store === $s['id'] ? 'primary' : 'gray'"
                            wire:click="selectStore('{{ $s['id'] }}')"
                        >
                            {{ $s['name'] }}
                        </x-filament::button>
                    @endforeach
                </div>
            </div>
        @endif

        <div class="ty-card">
            <form wire:submit.prevent="applyFilters" class="ty-period-form">
                <div class="ty-field">
                    <label>Kedaluwarsa Mulai</label>
                    <input type="date" wire:model="expires_from" class="ty-input">
                </div>
                <div class="ty-field">
                    <label>Kedaluwarsa Sampai</label>
                    <input type="date" wire:model="expires_to" class="ty-input">
                </div>
                <div class="ty-field">
                    <label>Filter Saldo</label>
                    <select wire:model="with_balance" class="ty-select">
                        <option value="1">Hanya yang masih ada stok</option>
                        <option value="0">Semua batch (termasuk habis)</option>
                    </select>
                </div>
                <x-filament::button type="submit" size="sm">Tampilkan</x-filament::button>
            </form>
        </div>

        @if($loadError)
            <div class="ty-alert ty-alert--warn">{{ $loadError }}</div>
        @endif

        {{ $this->table }}
    </div>
</x-filament-panels::page>
