<x-filament-panels::page>
    <div class="ty-stack">
        @if(count($stores) > 1)
            <div class="ty-card">
                <div class="ty-bar-group">
                    <span class="ty-bar-label">Toko / Booth Kasir:</span>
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

        @if($pendingPayment)
            <div class="ty-alert ty-alert--warn">
                <div>
                    <strong>Hasil pembayaran Rp {{ number_format((int) ($pendingPayment['total'] ?? 0), 0, ',', '.') }} belum pasti</strong>
                    <span>Ulangi dengan permintaan yang sama; penjualan tidak akan tercatat dua kali.</span>
                </div>
                <x-filament::button size="sm" color="warning" wire:click="retryPayment">Ulangi Pembayaran</x-filament::button>
                <x-filament::button size="sm" color="gray" wire:click="cancelDraft('{{ $pendingPayment['intent_id'] }}')">Batalkan Draft</x-filament::button>
            </div>
        @endif

        @foreach($posContext['pending_intents'] ?? [] as $draft)
            @if(($pendingPayment['intent_id'] ?? null) !== $draft['id'])
                <div class="ty-alert ty-alert--warn">
                    <div>
                        <strong>Draft pembayaran belum selesai · Rp {{ number_format((int) ($draft['total_amount'] ?? 0), 0, ',', '.') }}</strong>
                        <span>Shift tidak dapat ditutup sebelum draft ini dibatalkan atau dibayar.</span>
                    </div>
                    <x-filament::button size="sm" color="gray" wire:click="cancelDraft('{{ $draft['id'] }}')">Batalkan Draft</x-filament::button>
                </div>
            @endif
        @endforeach

        @if($lastSale)
            <div class="ty-alert ty-alert--ok">
                <div>
                    <strong>Transaksi Berhasil · Struk #{{ $lastSale['number'] ?? '-' }}</strong>
                    <span>
                        Total: Rp {{ number_format((int) ($lastSale['total_amount'] ?? 0), 0, ',', '.') }}
                        @if(isset($lastSale['change_amount']))
                            · Kembalian: Rp {{ number_format((int) $lastSale['change_amount'], 0, ',', '.') }}
                        @endif
                    </span>
                </div>
                <a href="/app/pos/sales/{{ $lastSale['id'] }}" target="_blank" class="ty-btn-emerald">
                    Cetak Struk Thermal 58/80mm →
                </a>
            </div>
        @endif

        @if($posContext && empty($posContext['shift']))
            <div class="ty-hero-strip" style="text-align: center; padding: 2.2rem 1.5rem;">
                <span class="ty-eyebrow">Kasir Belum Aktif</span>
                <h2 class="ty-h2">Shift Kasir Belum Dibuka</h2>
                <p class="ty-muted">Klik tombol <strong>Buka Shift Kasir</strong> di kanan atas untuk mengisi modal awal laci dan mulai melayani pembeli.</p>
            </div>
        @elseif($posContext && ! empty($posContext['shift']))
            <div class="ty-pos-layout">
                {{-- Left: Product Catalog Grid --}}
                <div class="ty-card">
                    <div class="ty-bar">
                        <h3 class="ty-h3">Menu Produk Siap Jual</h3>
                        <input
                            type="search"
                            wire:model.live.debounce.250ms="search"
                            placeholder="Cari nama produk atau SKU..."
                            class="ty-input"
                            style="min-width: 220px;"
                        >
                    </div>
                    <div class="ty-pos-grid">
                        @php
                            $q = mb_strtolower(trim($search));
                            $filtered = array_filter($products, fn ($p) => ($p['active'] ?? true) && ($q === '' || str_contains(mb_strtolower(($p['name'] ?? '').' '.($p['sku'] ?? '')), $q)));
                        @endphp
                        @forelse($filtered as $p)
                            @php($avail = $this->availableStockForProduct($p['id']))
                            <button
                                type="button"
                                wire:click="addToCart('{{ $p['id'] }}')"
                                class="ty-pos-item {{ $avail ? '' : 'is-empty' }}"
                            >
                                <div class="ty-pos-item__top">
                                    <span class="ty-pos-item__name">{{ $p['name'] }}</span>
                                    <span class="ty-pos-item__stock">
                                        {{ $avail ? $avail['available'].' biji' : 'Kosong' }}
                                    </span>
                                </div>
                                <div class="ty-pos-item__bottom">
                                    <span class="ty-pos-item__sku">{{ $p['sku'] ?? '' }}</span>
                                    <span class="ty-pos-item__price">Rp {{ number_format($this->effectivePriceForProduct($p), 0, ',', '.') }}</span>
                                </div>
                            </button>
                        @empty
                            <div class="ty-empty">Produk tidak ditemukan.</div>
                        @endforelse
                    </div>
                </div>

                {{-- Right: Cart & Payment --}}
                <div class="ty-card ty-pos-cart">
                    <div class="ty-bar" style="padding-bottom: 0.7rem; border-bottom: 1px solid #f1ece7;">
                        <div>
                            <h3 class="ty-h3">Keranjang Belanja</h3>
                            <p class="ty-muted">Shift aktif · {{ $posContext['shift']['device_name'] ?? 'Kasir' }}</p>
                        </div>
                        @if(count($cart))
                            <button type="button" wire:click="clearCart" class="ty-link" style="background:none;border:0;cursor:pointer;font-size:0.78rem;">Kosongkan</button>
                        @endif
                    </div>

                    @if(count($cart))
                        <div class="ty-pos-cart-list">
                            @foreach($cart as $pid => $item)
                                <div class="ty-pos-cart-row">
                                    <div>
                                        <div class="ty-pos-item__name">{{ $item['name'] }}</div>
                                        <div class="ty-muted">Rp {{ number_format($item['price'], 0, ',', '.') }} × {{ $item['qty'] }}</div>
                                    </div>
                                    <div class="ty-pos-qty">
                                        <button type="button" wire:click="decrementCart('{{ $pid }}')">-</button>
                                        <span>{{ $item['qty'] }}</span>
                                        <button type="button" wire:click="incrementCart('{{ $pid }}')">+</button>
                                    </div>
                                </div>
                            @endforeach
                        </div>

                        <div class="ty-pos-total">
                            <span>Total Tagihan</span>
                            <strong>Rp {{ number_format($this->cartTotal, 0, ',', '.') }}</strong>
                        </div>

                        <div class="ty-field-grid">
                            <div class="ty-field">
                                <label>Channel Penjualan</label>
                                <select wire:model.live="channel" class="ty-select ty-input--full">
                                    <option value="direct">Langsung / Walk-in</option>
                                    <option value="gofood">GoFood</option>
                                    <option value="grabfood">GrabFood</option>
                                    <option value="shopeefood">ShopeeFood</option>
                                </select>
                            </div>
                            <div class="ty-field">
                                <label>Layanan</label>
                                <select wire:model="serviceType" class="ty-select ty-input--full">
                                    <option value="takeaway">Bawa Pulang</option>
                                    <option value="dine_in">Makan di Tempat</option>
                                </select>
                            </div>
                        </div>

                        @if($channel !== 'direct')
                            <div class="ty-field">
                                <label>Komisi Platform Ojol (%)</label>
                                <input type="number" step="0.5" min="0" max="50" wire:model="commissionPercent" placeholder="Mis. 20" class="ty-input ty-input--full">
                            </div>
                        @endif

                        <div class="ty-field-grid">
                            <div class="ty-field">
                                <label>Metode Bayar</label>
                                <select wire:model.live="paymentMethod" class="ty-select ty-input--full">
                                    <option value="cash">Tunai (Laci Kas)</option>
                                    <option value="qris_manual">QRIS (Terverifikasi)</option>
                                    <option value="bank_transfer">Transfer Bank</option>
                                    <option value="split">Split (Tunai + QRIS/Transfer)</option>
                                </select>
                            </div>
                            <div class="ty-field">
                                <label>Kode Voucher (Opsional)</label>
                                <input type="text" wire:model="voucherCode" placeholder="Contoh: PROMO10" class="ty-input ty-input--full">
                            </div>
                        </div>

                        @if($paymentMethod === 'cash')
                            <div class="ty-field">
                                <label>Uang Tunai Diterima (Rp)</label>
                                <input type="number" wire:model="cashReceived" min="0" placeholder="0" class="ty-input ty-input--full">
                                <div class="ty-quick-cash">
                                    <button type="button" wire:click="setExactCash">Uang Pas</button>
                                    <button type="button" wire:click="$set('cashReceived', '20000')">20rb</button>
                                    <button type="button" wire:click="$set('cashReceived', '50000')">50rb</button>
                                    <button type="button" wire:click="$set('cashReceived', '100000')">100rb</button>
                                </div>
                            </div>
                        @elseif($paymentMethod === 'split')
                            <div class="ty-field-grid">
                                <div class="ty-field">
                                    <label>Bagian Tunai (Rp)</label>
                                    <input type="number" wire:model="splitCashAmount" min="1" placeholder="Mis. 20000" class="ty-input ty-input--full">
                                </div>
                                <div class="ty-field">
                                    <label>Bagian Non-Tunai (Rp)</label>
                                    <input type="number" wire:model="splitNoncashAmount" min="1" placeholder="Mis. 30000" class="ty-input ty-input--full">
                                </div>
                            </div>
                            <div class="ty-field-grid">
                                <div class="ty-field">
                                    <label>Metode Non-Tunai</label>
                                    <select wire:model="splitNoncashMethod" class="ty-select ty-input--full">
                                        <option value="qris_manual">QRIS</option>
                                        <option value="bank_transfer">Transfer Bank</option>
                                    </select>
                                </div>
                                <div class="ty-field">
                                    <label>Referensi Non-Tunai</label>
                                    <input type="text" wire:model="paymentReference" placeholder="Ref QRIS/Transfer" class="ty-input ty-input--full">
                                </div>
                            </div>
                        @else
                            <div class="ty-field">
                                <label>Referensi Bukti QRIS / Transfer</label>
                                <input type="text" wire:model="paymentReference" placeholder="Nomor referensi / bukti bayar" class="ty-input ty-input--full">
                            </div>
                        @endif

                        <x-filament::button wire:click="checkout" size="lg">
                            Proses Bayar Sekarang
                        </x-filament::button>
                    @else
                        <div class="ty-empty">
                            Klik kartu produk di sebelah kiri untuk menambahkan ke keranjang belanja.
                        </div>
                    @endif
                </div>
            </div>
        @endif
    </div>
</x-filament-panels::page>
