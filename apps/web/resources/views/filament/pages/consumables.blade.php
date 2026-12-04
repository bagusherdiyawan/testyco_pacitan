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

        @php
            $short = collect($items)->where('short', true);
        @endphp
        @if($short->isNotEmpty())
            <div class="ty-alert ty-alert--warn">
                <div>
                    <strong>Stok Kemasan Kurang: {{ $short->pluck('name')->implode(', ') }}</strong>
                    <span>Klik tombol "+ Catat Belanja Kemasan" atau "Hitung Fisik Harian" di kanan atas untuk memperbarui saldo.</span>
                </div>
            </div>
        @endif

        @if($loadError)
            <div class="ty-alert ty-alert--warn">{{ $loadError }}</div>
        @endif

        {{ $this->table }}

        @if(count($recent))
            @php
                $names = array_column($items, 'name', 'id');
                $labels = ['purchase' => 'Pembelian', 'sale' => 'Penjualan POS', 'count' => 'Hitung Fisik', 'shipment_in' => 'Kiriman Masuk', 'shipment_out' => 'Kiriman Keluar'];
            @endphp
            <div class="ty-card">
                <h3 class="ty-h3">Riwayat Pergerakan Kemasan Terbaru</h3>
                <div class="ty-table-wrap">
                    <table class="ty-table">
                        <thead>
                            <tr>
                                <th>Waktu (WIB)</th>
                                <th>Perlengkapan</th>
                                <th>Perubahan</th>
                                <th>Aktivitas</th>
                                <th>Catatan</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($recent as $e)
                                <tr>
                                    <td>{{ \Carbon\Carbon::parse($e['created_at'])->timezone('Asia/Jakarta')->format('d M Y H:i') }} WIB</td>
                                    <td><strong>{{ $names[$e['consumable_item_id']] ?? 'Barang nonaktif' }}</strong></td>
                                    <td><strong>{{ ($e['delta'] ?? 0) > 0 ? '+' : '' }}{{ $e['delta'] ?? 0 }}</strong></td>
                                    <td>{{ $labels[$e['reason_type']] ?? $e['reason_type'] }}</td>
                                    <td>{{ $e['note'] ?? '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif
    </div>
</x-filament-panels::page>
