<x-filament-panels::page>
    <div class="ty-stack">
        @if(count($stores) > 1)
            <div class="ty-card">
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
            </div>
        @endif

        @if($refundPending)
            <div class="ty-alert ty-alert--warn">
                <div>
                    <strong>Permintaan Refund Belum Pasti ({{ $refundPending['receipt_number'] ?? '' }})</strong>
                    <span>UUID terkunci: <code>{{ $refundPending['body']['operation_id'] ?? '' }}</code>. Jangan buat permintaan baru agar refund tidak ganda.</span>
                </div>
                <x-filament::button size="sm" color="warning" wire:click="retryRefund">
                    Ulangi Request (UUID Sama)
                </x-filament::button>
            </div>
        @endif

        @if($refundReview && ! $refundPending)
            @php($rev = $refundReview['review'] ?? [])
            <div class="ty-card" style="border-color: #fcd34d; background: #fffbeb;">
                <div class="ty-bar">
                    <div>
                        <span class="ty-eyebrow">Konfirmasi Preview Refund</span>
                        <h3 class="ty-h3">Struk {{ $refundReview['receipt_number'] ?? '' }} — Total Refund Rp {{ number_format((int) ($rev['amount'] ?? 0), 0, ',', '.') }}</h3>
                        <p class="ty-muted">Metode: {{ strtoupper((string) ($rev['payment_method'] ?? 'cash')) }} · Perlakuan stok: {{ ($rev['stock_disposition'] ?? '') === 'quarantine' ? 'Masuk Karantina' : 'Tanpa Ubah Stok' }}</p>
                    </div>
                    <div class="ty-bar-group">
                        <label style="display:inline-flex;align-items:center;gap:0.45rem;font-size:0.82rem;font-weight:700;color:#78350f;">
                            <input type="checkbox" wire:model="refundVerified">
                            Saya sudah memeriksa barang & uang refund
                        </label>
                        <x-filament::button size="sm" color="danger" wire:click="confirmRefund">
                            Konfirmasi & Simpan Refund
                        </x-filament::button>
                        <x-filament::button size="sm" color="gray" wire:click="discardRefundReview">
                            Batalkan
                        </x-filament::button>
                    </div>
                </div>
            </div>
        @endif

        <div class="ty-card">
            <form wire:submit.prevent="applyFilters" class="ty-period-form">
                <div class="ty-field">
                    <label>Dari (WIB, opsional)</label>
                    <input type="date" wire:model="from_day" class="ty-input">
                </div>
                <div class="ty-field">
                    <label>Sampai (WIB, opsional)</label>
                    <input type="date" wire:model="to_day" class="ty-input">
                </div>
                <div class="ty-field">
                    <label>Cari No. Struk / Catatan</label>
                    <input type="text" wire:model="q" placeholder="Contoh: INV-..." class="ty-input">
                </div>
                <x-filament::button type="submit" size="sm">Tampilkan</x-filament::button>
                @if($from_day || $to_day || $q !== '')
                    <x-filament::button type="button" size="sm" color="gray" wire:click="clearDates">
                        Reset Filter
                    </x-filament::button>
                @endif
            </form>
            @if($scopeLabel)
                <p class="ty-muted" style="margin-top: 0.6rem;">Cakupan: <strong>{{ $scopeLabel }}</strong> · Total tercatat: {{ number_format($totalSales, 0, ',', '.') }} struk.</p>
            @endif
        </div>

        @if($loadError)
            <div class="ty-alert ty-alert--warn">{{ $loadError }}</div>
        @endif

        {{ $this->table }}
    </div>
</x-filament-panels::page>
