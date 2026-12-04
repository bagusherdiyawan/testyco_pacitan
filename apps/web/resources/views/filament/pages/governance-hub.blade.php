<x-filament-panels::page>
    <div class="ty-stack">
        <div class="ty-card">
            <div class="ty-bar">
                @if(count($organizations) > 1)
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
                @endif

                <div class="ty-bar-group">
                    @foreach(\App\Filament\Pages\GovernanceHubPage::TABS as $k => $label)
                        <x-filament::button
                            size="sm"
                            :color="$tab === $k ? 'primary' : 'gray'"
                            wire:click="selectTab('{{ $k }}')"
                        >
                            {{ $label }}
                        </x-filament::button>
                    @endforeach
                </div>
            </div>
        </div>

        @if($tab === 'food_safety' && $foodPolicy)
            <div class="ty-kpi-grid" style="margin-top: 0;">
                <div class="ty-kpi">
                    <span class="ty-kpi-label">Status SOP Food Safety</span>
                    <span class="ty-kpi-val {{ ($foodPolicy['enabled'] ?? false) ? 'ty-kpi-val--ok' : '' }}">
                        {{ ($foodPolicy['enabled'] ?? false) ? 'Aktif' : 'Nonaktif' }}
                    </span>
                </div>
                <div class="ty-kpi">
                    <span class="ty-kpi-label">Blokir Kedaluwarsa</span>
                    <span class="ty-kpi-val">{{ ($foodPolicy['block_expired'] ?? false) ? 'Diblokir' : 'Diizinkan' }}</span>
                </div>
                <div class="ty-kpi">
                    <span class="ty-kpi-label">Mode FEFO</span>
                    <span class="ty-kpi-val">{{ strtoupper((string) ($foodPolicy['fefo'] ?? 'off')) }}</span>
                </div>
                <div class="ty-kpi">
                    <span class="ty-kpi-label">Umur Dimsum Siap Jual</span>
                    <span class="ty-kpi-val">
                        {{ $foodPolicy['ready_life_minutes'] ? $foodPolicy['ready_life_minutes'].' menit' : 'Tidak dibatasi' }}
                    </span>
                </div>
            </div>
        @endif

        @if($loadError)
            <div class="ty-alert ty-alert--warn">{{ $loadError }}</div>
        @endif

        {{ $this->table }}
    </div>
</x-filament-panels::page>
