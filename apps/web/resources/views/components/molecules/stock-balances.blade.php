@props(['batch'])
<div class="balance-chips">
    <span class="balance-chip is-info">Utuh (biji di kemasan): <strong>{{ $batch['usable_pieces'] }}</strong></span>
    <span class="balance-chip is-warning">Beku terbuka: <strong>{{ $batch['opened_pieces'] ?? 0 }}</strong></span>
    <span class="balance-chip is-success">Siap jual: <strong>{{ $batch['ready_pieces'] ?? 0 }}</strong></span>
    @if(($batch['quarantined_pieces'] ?? 0) > 0)
        <span class="balance-chip is-danger">Karantina: <strong>{{ $batch['quarantined_pieces'] }}</strong></span>
    @else
        <span class="balance-chip">Karantina: <strong>0</strong></span>
    @endif
    <span class="balance-chip">Susut kumulatif: <strong>{{ $batch['waste_pieces'] ?? 0 }}</strong></span>
    <span class="balance-chip">Revisi stok: <strong>{{ $batch['stock_revision'] ?? 0 }}</strong></span>
</div>
