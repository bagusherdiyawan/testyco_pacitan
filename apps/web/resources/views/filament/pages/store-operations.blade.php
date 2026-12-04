<x-filament-panels::page>
    <div class="ty-stack">
        @if(count($stores) > 1)
            <div class="ty-card">
                <div class="ty-bar-group">
                    <span class="ty-bar-label">Pilih Toko / Gudang:</span>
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

        @if($loadError)
            <div class="ty-alert ty-alert--warn">{{ $loadError }}</div>
        @endif

        @if($context)
            @php
                $totalUsable = array_sum(array_map(fn ($b) => (int) ($b['usable_pieces'] ?? 0), $batches));
                $totalOpened = array_sum(array_map(fn ($b) => (int) ($b['opened_pieces'] ?? 0), $batches));
                $totalReady = array_sum(array_map(fn ($b) => (int) ($b['ready_pieces'] ?? 0), $batches));
                $totalQuarantine = array_sum(array_map(fn ($b) => (int) ($b['quarantined_pieces'] ?? 0), $batches));
            @endphp
            <div class="ty-hero-strip">
                <div class="ty-hero-head">
                    <div>
                        <span class="ty-eyebrow">{{ $context['region'] ?? 'Toko Operasional' }}</span>
                        <h2 class="ty-h2">{{ $context['name'] ?? '-' }}</h2>
                        <p class="ty-muted">Peran Anda: <strong>{{ $context['role'] ?? '-' }}</strong> · Status: <strong>{{ ($context['active'] ?? true) ? 'Aktif' : 'Nonaktif' }}</strong></p>
                    </div>
                </div>
                <div class="ty-kpi-grid">
                    <div class="ty-kpi">
                        <span class="ty-kpi-label">Stok Utuh (Beku)</span>
                        <span class="ty-kpi-val">{{ number_format($totalUsable, 0, ',', '.') }} <span class="ty-kpi-unit">biji</span></span>
                    </div>
                    <div class="ty-kpi">
                        <span class="ty-kpi-label">Kemasan Terbuka</span>
                        <span class="ty-kpi-val">{{ number_format($totalOpened, 0, ',', '.') }} <span class="ty-kpi-unit">biji</span></span>
                    </div>
                    <div class="ty-kpi">
                        <span class="ty-kpi-label">Siap Jual (Kukus)</span>
                        <span class="ty-kpi-val ty-kpi-val--ok">{{ number_format($totalReady, 0, ',', '.') }} <span class="ty-kpi-unit">biji</span></span>
                    </div>
                    <div class="ty-kpi">
                        <span class="ty-kpi-label">Karantina / Periksa</span>
                        <span class="ty-kpi-val ty-kpi-val--warn">{{ number_format($totalQuarantine, 0, ',', '.') }} <span class="ty-kpi-unit">biji</span></span>
                    </div>
                </div>
            </div>
        @endif

        {{ $this->table }}

        @if(count($orders))
            <div class="ty-card">
                <div class="ty-bar">
                    <h3 class="ty-h3">Pengajuan &amp; Pesanan Stok Toko Ini</h3>
                    <span class="ty-muted">{{ count($orders) }} pesanan tercatat</span>
                </div>
                <div class="ty-table-wrap">
                    <table class="ty-table">
                        <thead>
                            <tr>
                                <th>Status</th>
                                <th>Tujuan</th>
                                <th>Total</th>
                                <th class="ty-text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach(array_slice($orders, 0, 10) as $ord)
                                <tr>
                                    <td><strong>{{ $ord['status'] ?? '-' }}</strong></td>
                                    <td>{{ $ord['destination_name'] ?? '-' }}</td>
                                    <td><strong>Rp {{ number_format((int) ($ord['total_amount'] ?? 0), 0, ',', '.') }}</strong></td>
                                    <td class="ty-text-right">
                                        <a href="{{ \App\Filament\Pages\OrderDetailPage::getUrl(['order' => $ord['id']]) }}" class="ty-link">
                                            Detail Pesanan →
                                        </a>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif
    </div>
</x-filament-panels::page>
