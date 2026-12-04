<x-filament-panels::page>
    <div class="ty-stack">
        <div class="ty-card">
            <div class="ty-bar">
                <div class="ty-bar-group">
                    <x-filament::button size="sm" :color="$tab === 'cash' ? 'primary' : 'gray'" wire:click="selectTab('cash')">
                        Penjualan Tunai POS
                    </x-filament::button>
                    <x-filament::button size="sm" :color="$tab === 'commercial' ? 'primary' : 'gray'" wire:click="selectTab('commercial')">
                        Laporan Komersial (Omzet, HPP & Laba)
                    </x-filament::button>
                </div>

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

                <form wire:submit.prevent="applyPeriod" class="ty-period-form">
                    <div class="ty-field">
                        <label>Dari (WIB)</label>
                        <input type="date" wire:model="from_day" class="ty-input">
                    </div>
                    <div class="ty-field">
                        <label>Sampai (WIB)</label>
                        <input type="date" wire:model="to_day" class="ty-input">
                    </div>
                    <x-filament::button type="submit" size="sm">Tampilkan</x-filament::button>
                </form>
            </div>
        </div>

        @if($loadError)
            <div class="ty-alert ty-alert--warn">{{ $loadError }}</div>
        @endif

        @if($tab === 'cash' && $summary)
            <div class="ty-kpi-grid" style="margin-top: 0;">
                <div class="ty-kpi">
                    <span class="ty-kpi-label">Total Transaksi Tunai</span>
                    <span class="ty-kpi-val">{{ number_format((int) ($summary['transactions'] ?? $summary['sale_count'] ?? 0), 0, ',', '.') }}</span>
                </div>
                <div class="ty-kpi">
                    <span class="ty-kpi-label">Total Omzet Tunai</span>
                    <span class="ty-kpi-val ty-kpi-val--brand">Rp {{ number_format((int) ($summary['total_sales'] ?? $summary['gross_sales'] ?? $summary['revenue'] ?? 0), 0, ',', '.') }}</span>
                </div>
                <div class="ty-kpi">
                    <span class="ty-kpi-label">Total Biji Terjual</span>
                    <span class="ty-kpi-val ty-kpi-val--ok">{{ number_format((int) ($summary['sold_pieces'] ?? $summary['total_pieces'] ?? 0), 0, ',', '.') }}</span>
                </div>
            </div>
        @endif

        @if($tab === 'commercial' && $commercial)
            @php($m = $commercial['metrics'] ?? [])
            <div class="ty-kpi-grid" style="margin-top: 0;">
                <div class="ty-kpi">
                    <span class="ty-kpi-label">Nilai Barang Bersih</span>
                    <span class="ty-kpi-val ty-kpi-val--brand">Rp {{ number_format((int) ($m['net_goods_amount'] ?? $m['pos_net_goods'] ?? 0), 0, ',', '.') }}</span>
                </div>
                <div class="ty-kpi">
                    <span class="ty-kpi-label">HPP Tercatat</span>
                    <span class="ty-kpi-val">Rp {{ number_format((int) ($m['evidenced_goods_cost'] ?? 0), 0, ',', '.') }}</span>
                </div>
                <div class="ty-kpi">
                    <span class="ty-kpi-label">Biaya Operasional</span>
                    <span class="ty-kpi-val">Rp {{ number_format((int) ($m['evidenced_operating_cost'] ?? 0), 0, ',', '.') }}</span>
                </div>
                <div class="ty-kpi">
                    <span class="ty-kpi-label">Laba Dengan Bukti</span>
                    <span class="ty-kpi-val ty-kpi-val--ok">
                        {{ isset($m['evidenced_profit_amount']) && $m['evidenced_profit_amount'] !== null ? 'Rp '.number_format((int) $m['evidenced_profit_amount'], 0, ',', '.') : 'Belum lengkap' }}
                    </span>
                </div>
            </div>
        @endif

        {{ $this->table }}
    </div>
</x-filament-panels::page>
