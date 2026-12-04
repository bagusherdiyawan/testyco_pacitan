@php($batches = $this->getExpiringBatches())
<x-filament-widgets::widget>
    @if(count($batches) > 0)
        <div class="ty-card" style="border-left: 4px solid #d97706;">
            <div class="ty-bar" style="margin-bottom: 0.5rem;">
                <div>
                    <h3 class="ty-h3" style="margin: 0; color: #b45309;">Peringatan Stok Mendekati Kedaluwarsa (≤ 7 Hari)</h3>
                    <p class="ty-muted" style="margin: 0.15rem 0 0;">Prioritaskan penjualan / cuci gudang batch berikut sebelum melewati tanggal kedaluwarsa.</p>
                </div>
                <x-filament::button tag="a" size="sm" color="warning" :href="$this->getStockControlUrl()">
                    Buka Stok &amp; Kontrol
                </x-filament::button>
            </div>
            <div class="ty-table-wrap">
                <table class="ty-table">
                    <thead>
                        <tr>
                            <th>Toko / Gudang</th>
                            <th>Produk &amp; Batch</th>
                            <th>Kedaluwarsa</th>
                            <th class="ty-text-right">Sisa Stok</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($batches as $b)
                            <tr>
                                <td>{{ $b['store_name'] ?? '-' }}</td>
                                <td><strong>{{ $b['product_name'] ?? '-' }}</strong> · {{ $b['batch_code'] ?? '-' }}</td>
                                <td style="color: {{ !empty($b['expired']) ? '#b91c1c' : '#b45309' }}; font-weight: 700;">
                                    {{ $b['expires_on'] ?? '-' }} {{ !empty($b['expired']) ? '(KEDALUWARSA)' : '' }}
                                </td>
                                <td class="ty-text-right"><strong>{{ (int) ($b['total_pieces'] ?? 0) }} biji</strong></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</x-filament-widgets::widget>
