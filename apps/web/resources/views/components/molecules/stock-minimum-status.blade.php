@props(['row'])
<div class="min-status-block">
    <div class="min-status-head">
        <strong class="cell-title">{{ $row['name'] }}</strong>
        <span class="sku-tag">{{ $row['sku'] }}</span>
        @if($row['is_low'])
            <span role="status" class="erp-status-badge is-danger">Stok rendah · Kekurangan {{ $row['shortfall_pieces'] }} biji</span>
        @elseif($row['minimum_pieces'] !== null)
            <span class="erp-status-badge is-success">Stok aman</span>
        @else
            <span class="erp-status-badge is-neutral">Pengingat nonaktif</span>
        @endif
    </div>
    <div class="balance-chips mt-2">
        <span class="balance-chip is-info">Tersedia <strong>{{ $row['available_pieces'] }}</strong> biji</span>
        <span class="balance-chip">Utuh {{ $row['usable_pieces'] }}</span>
        <span class="balance-chip">Terbuka {{ $row['opened_pieces'] }}</span>
        <span class="balance-chip is-success">Siap {{ $row['ready_pieces'] }}</span>
        <span class="balance-chip">Ambang: <strong>{{ $row['minimum_pieces'] === null ? 'belum diaktifkan' : $row['minimum_pieces'].' biji' }}</strong></span>
    </div>
</div>
