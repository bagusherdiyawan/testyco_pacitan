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
                    <label>Dari (WIB)</label>
                    <input type="date" wire:model="from_day" class="ty-input">
                </div>
                <div class="ty-field">
                    <label>Sampai (WIB)</label>
                    <input type="date" wire:model="to_day" class="ty-input">
                </div>
                <div class="ty-field">
                    <label>Jenis Stok</label>
                    <select wire:model="bucket" class="ty-select">
                        <option value="">Semua Jenis</option>
                        @foreach(\App\Filament\Pages\StockLedgerPage::BUCKETS as $k => $v)
                            <option value="{{ $k }}">{{ $v }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="ty-field">
                    <label>Aktivitas</label>
                    <select wire:model="source_type" class="ty-select">
                        <option value="">Semua Aktivitas</option>
                        @foreach(\App\Filament\Pages\StockLedgerPage::SOURCES as $k => $v)
                            <option value="{{ $k }}">{{ $v }}</option>
                        @endforeach
                    </select>
                </div>
                <x-filament::button type="submit" size="sm">Tampilkan</x-filament::button>
                @if($batch_id)
                    <x-filament::button type="button" size="sm" color="gray" wire:click="clearBatchFilter">
                        Lihat Semua Batch
                    </x-filament::button>
                @endif
            </form>
            @if($observedAt)
                <p class="ty-muted" style="margin-top: 0.6rem;">Diperbarui {{ $observedAt }} · Perubahan per jenis stok dalam biji (bukan saldo akhir).</p>
            @endif
        </div>

        @if($loadError)
            <div class="ty-alert ty-alert--warn">{{ $loadError }}</div>
        @endif

        {{ $this->table }}
    </div>
</x-filament-panels::page>
