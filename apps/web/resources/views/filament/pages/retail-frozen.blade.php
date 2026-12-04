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
                    <x-filament::button size="sm" :color="$tab === 'transactions' ? 'primary' : 'gray'" wire:click="selectTab('transactions')">
                        Transaksi &amp; Rekonsiliasi ({{ count($ctx['transactions'] ?? []) }})
                    </x-filament::button>
                    <x-filament::button size="sm" :color="$tab === 'customers' ? 'primary' : 'gray'" wire:click="selectTab('customers')">
                        Pelanggan / Reseller CRM ({{ count($ctx['customers'] ?? []) }})
                    </x-filament::button>
                </div>
            </div>
        </div>

        @if($ctx && is_array($ctx['summary'] ?? null))
            @php
                $sum = $ctx['summary'];
            @endphp
            <div class="ty-kpi-grid" style="margin-top: 0;">
                <div class="ty-kpi">
                    <span class="ty-kpi-label">Pelanggan / Reseller</span>
                    <span class="ty-kpi-val">{{ number_format((int) ($sum['customer_count'] ?? 0), 0, ',', '.') }}</span>
                </div>
                <div class="ty-kpi">
                    <span class="ty-kpi-label">Nilai Titip Stok Aktif</span>
                    <span class="ty-kpi-val ty-kpi-val--warn">Rp {{ number_format((int) ($sum['active_consignment_value'] ?? 0), 0, ',', '.') }}</span>
                </div>
                <div class="ty-kpi">
                    <span class="ty-kpi-label">Piutang Belum Dibayar</span>
                    <span class="ty-kpi-val ty-kpi-val--brand">Rp {{ number_format((int) ($sum['total_outstanding'] ?? 0), 0, ',', '.') }}</span>
                </div>
                <div class="ty-kpi">
                    <span class="ty-kpi-label">Total Uang Tertagih</span>
                    <span class="ty-kpi-val ty-kpi-val--ok">Rp {{ number_format((int) ($sum['total_collected'] ?? 0), 0, ',', '.') }}</span>
                </div>
            </div>
        @endif

        @if($loadError)
            <div class="ty-alert ty-alert--warn">{{ $loadError }}</div>
        @endif

        {{ $this->table }}
    </div>
</x-filament-panels::page>
