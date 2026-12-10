<x-filament-panels::page>
    <div class="ty-stack">
        @if($loadError)
            <div class="ty-alert ty-alert--warn">{{ $loadError }}</div>
        @elseif($canPropose && $partnerStores === [])
            <div class="ty-alert ty-alert--warn">Belum ada toko mitra aktif yang dapat Anda ajukan.</div>
        @endif

        {{ $this->table }}
    </div>
</x-filament-panels::page>
