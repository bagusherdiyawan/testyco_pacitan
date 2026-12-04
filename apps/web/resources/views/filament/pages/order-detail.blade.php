<x-filament-panels::page>
    <div class="ty-stack">
        @if($loadError)
            <div class="ty-alert ty-alert--warn">{{ $loadError }}</div>
        @endif

        @if($record)
            <div class="ty-hero-strip">
                <div class="ty-hero-head">
                    <div>
                        <span class="ty-eyebrow">{{ ($record['kind'] ?? '') === 'internal_transfer' ? 'Transfer Internal' : 'Pembelian Mitra' }}</span>
                        <h2 class="ty-h2">{{ $record['destination_name'] ?? '-' }}</h2>
                        <p class="ty-muted">ID: <code>{{ $record['id'] }}</code> · Status: <strong>{{ $record['status'] ?? '-' }}</strong> · Versi {{ $record['version'] ?? 1 }}</p>
                    </div>
                    <div class="ty-text-right">
                        <span class="ty-kpi-label">Total Nominal</span>
                        <strong class="ty-kpi-val ty-kpi-val--brand">Rp {{ number_format((int) ($record['total_amount'] ?? 0), 0, ',', '.') }}</strong>
                    </div>
                </div>
            </div>

            <div class="ty-card">
                <h3 class="ty-h3">Rincian Item Pesanan</h3>
                <div class="ty-table-wrap">
                    <table class="ty-table">
                        <thead>
                            <tr>
                                <th>Produk</th>
                                <th>Jumlah Kemasan</th>
                                <th>Harga Satuan</th>
                                <th class="ty-text-right">Subtotal</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($record['lines'] ?? [] as $line)
                                <tr>
                                    <td><strong>{{ $line['product_name'] ?? $line['name'] ?? '-' }}</strong></td>
                                    <td>{{ $line['quantity_packs'] ?? 0 }} pack</td>
                                    <td>Rp {{ number_format((int) ($line['unit_price'] ?? 0), 0, ',', '.') }}</td>
                                    <td class="ty-text-right"><strong>Rp {{ number_format((int) ($line['subtotal_amount'] ?? $line['line_total'] ?? 0), 0, ',', '.') }}</strong></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="ty-card">
                <div class="ty-bar">
                    <h3 class="ty-h3">Riwayat Pengiriman &amp; Penerimaan</h3>
                    <span class="ty-muted">{{ count($shipments) }} pengiriman</span>
                </div>
                @forelse($shipments as $s)
                    <div class="ty-shipment-box">
                        <div class="ty-bar">
                            <strong>Kiriman {{ $s['id'] }} · Status: {{ $s['status'] ?? '-' }}</strong>
                            <span class="ty-muted">{{ $s['dispatched_at'] ?? '' }}</span>
                        </div>
                        <ul>
                            @foreach($s['lines'] ?? [] as $sl)
                                <li>{{ $sl['product_name'] ?? '-' }} · Batch {{ $sl['batch_code'] ?? '-' }} · Kirim {{ $sl['quantity_packs'] ?? 0 }} pack @if(isset($sl['good_packs'])) (Baik: {{ $sl['good_packs'] }}, Rusak: {{ $sl['damaged_packs'] ?? 0 }}) @endif</li>
                            @endforeach
                        </ul>
                    </div>
                @empty
                    <p class="ty-muted" style="margin-top: 0.6rem;">Belum ada pengiriman untuk pesanan ini.</p>
                @endforelse
            </div>
        @endif
    </div>
</x-filament-panels::page>
