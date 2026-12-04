<x-filament-panels::page>
    <div class="ty-stack">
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

        @if($pendingMutation)
            <div class="ty-alert ty-alert--warn">
                <div>
                    <strong>Permintaan Voucher Belum Pasti ({{ $pendingMutation['label'] ?? '' }})</strong>
                    <span>UUID terkunci: <code>{{ $pendingMutation['body']['operation_id'] ?? '' }}</code>. Ulangi permintaan yang sama agar tidak dobel.</span>
                </div>
                <x-filament::button size="sm" color="warning" wire:click="retryPending">
                    Ulangi Request (UUID Sama)
                </x-filament::button>
            </div>
        @endif

        @if($loadError)
            <div class="ty-alert ty-alert--warn">{{ $loadError }}</div>
        @endif

        {{ $this->table }}
    </div>
</x-filament-panels::page>
