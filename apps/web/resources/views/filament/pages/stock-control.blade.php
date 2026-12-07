<x-filament-panels::page>
    <div class="ty-stack">
        <div class="ty-card">
            <div class="ty-bar">
                <div>
                    <h3 class="ty-h3" style="margin: 0;">Alur Cepat Stok Booth (Otomatis FEFO)</h3>
                    <p class="ty-muted" style="margin: 0.15rem 0 0;">Gunakan tombol <strong>Buka Kemasan Cepat</strong>, <strong>Kukus Cepat</strong>, atau <strong>Tutup Hari (Sisa Kukus)</strong> di kanan atas — sistem otomatis memilih stok paling dekat kedaluwarsa. Tabel di bawah untuk cek rincian atau pilih batch manual.</p>
                </div>
            </div>
        </div>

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

        {{ $this->table }}

        @if(count($counts))
                        <div class="ty-card">
                <div class="ty-bar">
                    <h3 class="ty-h3">Antrean Pengajuan Opname &amp; Review (Dual-Control)</h3>
                    <span class="ty-muted">{{ count($counts) }} pengajuan</span>
                </div>
                <div class="ty-table-wrap">
                    <table class="ty-table">
                        <thead>
                            <tr>
                                <th>Status</th>
                                <th>Batch &amp; Bagian</th>
                                <th>Fisik Dihitung</th>
                                <th>Alasan</th>
                                <th class="ty-text-right">Tindakan</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($counts as $c)
                                <tr>
                                    <td><strong>{{ $c['status'] ?? '-' }}</strong></td>
                                    <td>{{ ($c['batch']['name'] ?? '') !== '' ? $c['batch']['name'].' · ' : '' }}{{ $c['batch']['batch_code'] ?? $c['inventory_batch_id'] ?? '-' }} ({{ $c['bucket'] ?? '-' }})</td>
                                    <td><strong>{{ $c['counted_pieces'] ?? 0 }} biji</strong></td>
                                    <td>{{ $c['reason'] ?? '-' }}</td>
                                    <td class="ty-text-right">
                                        @if(($c['status'] ?? '') === 'pending')
                                            @if($c['can_cancel'] ?? false)
                                                <x-filament::button size="xs" color="gray" wire:click="reviewCount('{{ $c['id'] }}', {{ (int) ($c['version'] ?? 1) }}, 'cancel')">
                                                    Batalkan Pengajuan
                                                </x-filament::button>
                                            @elseif($c['can_review'] ?? false)
                                                <div class="ty-bar-group" style="justify-content: flex-end;">
                                                    <x-filament::button size="xs" color="success" wire:click="reviewCount('{{ $c['id'] }}', {{ (int) ($c['version'] ?? 1) }}, 'approve')">
                                                        Setujui
                                                    </x-filament::button>
                                                    <x-filament::button size="xs" color="danger" wire:click="reviewCount('{{ $c['id'] }}', {{ (int) ($c['version'] ?? 1) }}, 'reject')">
                                                        Tolak
                                                    </x-filament::button>
                                                </div>
                                            @else
                                                <span class="ty-muted">Menunggu peninjau lain</span>
                                            @endif
                                        @else
                                            <span class="ty-muted">Selesai</span>
                                        @endif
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
