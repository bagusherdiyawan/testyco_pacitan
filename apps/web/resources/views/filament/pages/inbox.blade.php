<x-filament-panels::page>
    <div class="ty-stack">
        <div class="ty-card">
            <div class="ty-bar">
                <div>
                    <h3 class="ty-h3">Preferensi Pemberitahuan Email</h3>
                    <p class="ty-muted">Pengingat stok minimum dan kontrak penting dapat dikirim juga ke email Anda bila SMTP server aktif.</p>
                </div>
                <x-filament::button
                    size="sm"
                    :color="$emailEnabled ? 'success' : 'gray'"
                    wire:click="toggleEmailNotifications"
                >
                    {{ $emailEnabled ? 'Notifikasi Email: Aktif' : 'Notifikasi Email: Nonaktif' }}
                </x-filament::button>
            </div>
        </div>

        @if($loadError)
            <div class="ty-alert ty-alert--warn">{{ $loadError }}</div>
        @endif

        {{ $this->table }}
    </div>
</x-filament-panels::page>
