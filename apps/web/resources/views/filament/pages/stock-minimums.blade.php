<x-filament-panels::page>
    <div class="ty-stack">
        <div class="ty-card">
            <div class="ty-bar">
                @if(count($stores) > 1)
                    <div class="ty-bar-group">
                        <span class="ty-bar-label">Toko / Booth:</span>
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
                @endif

                <x-filament::button size="sm" :color="$low_only ? 'danger' : 'gray'" wire:click="toggleLowOnly">
                    {{ $low_only ? 'Menampilkan Stok Rendah Saja' : 'Filter Hanya Stok Rendah' }}
                </x-filament::button>
            </div>
        </div>

        @if($loadError)
            <div class="ty-alert ty-alert--warn">{{ $loadError }}</div>
        @endif

        {{ $this->table }}
    </div>
</x-filament-panels::page>
