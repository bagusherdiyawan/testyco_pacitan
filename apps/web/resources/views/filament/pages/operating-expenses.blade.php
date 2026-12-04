<x-filament-panels::page>
    @php($pendingState = $this->getPendingState())

    <div class="ty-stack">
        @if($pendingState)
            <div class="ty-alert ty-alert--warn">
                <div>
                    <strong>Hasil Belum Pasti · {{ $pendingState['form']['label'] ?? 'Permintaan Pembukuan' }}</strong>
                    <span>Gunakan tombol di kanan untuk mengulangi permintaan dengan UUID yang sama.</span>
                </div>
                <x-filament::button color="warning" wire:click="retryPending">
                    Ulangi Permintaan yang Sama
                </x-filament::button>
            </div>
        @endif

        @if(count($organizations) > 1)
            <div class="ty-card">
                <div class="ty-bar-group">
                    <span class="ty-bar-label">Organisasi:</span>
                    @foreach($organizations as $org)
                        <x-filament::button
                            size="sm"
                            :color="$organization === $org['id'] ? 'primary' : 'gray'"
                            wire:click="selectOrganization('{{ $org['id'] }}')"
                        >
                            {{ $org['name'] }}
                        </x-filament::button>
                    @endforeach
                </div>
            </div>
        @endif

        @if($loadError)
            <div class="ty-alert ty-alert--warn">{{ $loadError }}</div>
        @endif

        {{ $this->table }}
    </div>
</x-filament-panels::page>
