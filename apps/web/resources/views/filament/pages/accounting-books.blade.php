<x-filament-panels::page>
    @php($pending = $this->getPendingState())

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

        @if($pending)
            <div class="ty-alert ty-alert--warn">
                <div>
                    <strong>Permintaan Pembukuan Belum Pasti ({{ $pending['label'] ?? '' }})</strong>
                    <span>UUID terkunci: <code>{{ $pending['body']['operation_id'] ?? '' }}</code>. Ulangi request yang sama agar jurnal tidak ganda.</span>
                </div>
                <x-filament::button size="sm" color="warning" wire:click="retryPending">
                    Ulangi Request (UUID Sama)
                </x-filament::button>
            </div>
        @endif

        <div class="ty-card">
            <div class="ty-stack" style="gap: 0.7rem;">
                @foreach(\App\Filament\Pages\AccountingBooksPage::GROUPS as $groupLabel => $items)
                    <div class="ty-bar-group">
                        <span class="ty-bar-label">{{ $groupLabel }}:</span>
                        @foreach($items as $secKey => $secLabel)
                            <x-filament::button
                                size="xs"
                                :color="$section === $secKey ? 'primary' : 'gray'"
                                wire:click="selectSection('{{ $secKey }}')"
                            >
                                {{ $secLabel }}
                            </x-filament::button>
                        @endforeach
                    </div>
                @endforeach
            </div>
        </div>

        @if($loadError)
            <div class="ty-alert ty-alert--warn">{{ $loadError }}</div>
        @endif

        {{ $this->table }}
    </div>
</x-filament-panels::page>
