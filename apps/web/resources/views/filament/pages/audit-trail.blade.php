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
                    <label>Filter Aksi (opsional)</label>
                    <input type="text" wire:model="action_filter" placeholder="mis. user.created" class="ty-input">
                </div>
                <div class="ty-field">
                    <label>ID Subjek (opsional)</label>
                    <input type="text" wire:model="subject_id" placeholder="ULID / ID" class="ty-input">
                </div>
                <x-filament::button type="submit" size="sm">Tampilkan</x-filament::button>
            </form>
            @if($visibility !== '')
                <p class="ty-muted" style="margin-top: 0.6rem;">Cakupan audit: <strong>{{ $visibility === 'organization' ? 'Penuh (Organisasi)' : 'Onboarding Mitra' }}</strong> · Rentang maksimal 31 hari WIB.</p>
            @endif
        </div>

        @if($loadError)
            <div class="ty-alert ty-alert--warn">{{ $loadError }}</div>
        @endif

        {{ $this->table }}
    </div>
</x-filament-panels::page>
