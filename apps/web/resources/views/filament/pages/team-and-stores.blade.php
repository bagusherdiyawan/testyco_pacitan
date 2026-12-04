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

        @if($orgInfo)
            <div class="ty-hero-strip">
                <div class="ty-hero-head">
                    <div>
                        <span class="ty-eyebrow">{{ ($orgInfo['type'] ?? '') === 'center' ? 'Organisasi Pusat' : 'Organisasi Mitra' }}</span>
                        <h2 class="ty-h2">{{ $orgInfo['name'] ?? '-' }}</h2>
                        <p class="ty-muted">{{ $orgInfo['contact'] ?? '' }} {{ ($orgInfo['address'] ?? '') !== '' ? '· '.$orgInfo['address'] : '' }}</p>
                    </div>
                    <div class="ty-bar-group">
                        <x-filament::button size="sm" :color="$tab === 'users' ? 'primary' : 'gray'" wire:click="switchTab('users')">
                            Anggota Tim ({{ count($users) }})
                        </x-filament::button>
                        <x-filament::button size="sm" :color="$tab === 'stores' ? 'primary' : 'gray'" wire:click="switchTab('stores')">
                            Toko / Booth ({{ count($stores) }})
                        </x-filament::button>
                    </div>
                </div>
            </div>
        @endif

        @if($loadError)
            <div class="ty-alert ty-alert--warn">{{ $loadError }}</div>
        @endif

        {{ $this->table }}
    </div>
</x-filament-panels::page>
