<x-templates.app>
    <div class="no-print" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:1rem;margin-bottom:1.25rem;">
        <div>
            <x-atoms.badge>STRUK TRANSAKSI POS</x-atoms.badge>
            <h1 style="margin:0.35rem 0 0;">Struk Pembayaran</h1>
        </div>
        <div style="display:flex;flex-wrap:wrap;gap:0.6rem;">
            <a href="/receipts?store={{ urlencode($sale['store_id']) }}" class="button button--ghost">Riwayat Struk &amp; Refund</a>
            <a href="/pos?store={{ urlencode($sale['store_id']) }}" class="button">Kembali ke Kasir POS</a>
        </div>
    </div>

    <div class="no-print"><x-organisms.feedback /></div>

    @php($cfg = $receiptSettings ?? session('pos_receipt_settings', ['header_text' => '', 'footer_text' => 'Simpan sebagai bukti transaksi', 'show_address' => true, 'show_cashier' => true, 'show_discount' => true, 'show_logo' => false, 'logo_data_uri' => null]))

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(310px,1fr));gap:1.25rem;align-items:start;">
        <div class="panel">
            <x-organisms.sale-receipt :sale="$sale" :settings="$cfg" />
        </div>

        <div class="no-print" style="display:flex;flex-direction:column;gap:1rem;">
            <section class="panel" style="display:flex;flex-direction:column;gap:0.85rem;">
                <h2 style="margin:0;">Cetak Struk Thermal</h2>
                <label class="field">Kertas printer
                    <select data-receipt-paper required>
                        <option value="">Pilih ukuran kertas</option>
                        <option value="58">58 mm</option>
                        <option value="80">80 mm</option>
                    </select>
                </label>
                <p data-print-status role="status" style="font-size:0.84rem;color:#64748b;margin:0;">Pilih printer melalui dialog sistem. Periksa kertas sesudah mencetak; tidak ada transaksi penjualan baru.</p>
                <button class="button" type="button" data-print-receipt>Cetak melalui browser</button>
            </section>

            <details class="panel">
                <summary style="font-weight:700;cursor:pointer;">Edit Tampilan Struk Thermal (Logo, Header &amp; Footer)</summary>
                <form method="post" enctype="multipart/form-data" action="/app/pos/receipt-settings" style="margin-top:1rem;padding-top:0.85rem;border-top:1px solid #ede7e1;display:flex;flex-direction:column;gap:0.75rem;">
                    @csrf
                    @if(!empty($cfg['logo_data_uri']))
                        <div style="display:flex;align-items:center;gap:0.75rem;">
                            <img src="{{ $cfg['logo_data_uri'] }}" alt="Logo saat ini" style="height:48px;object-fit:contain;border:1px solid #e2e8f0;border-radius:6px;padding:4px;">
                            <label style="display:inline-flex;align-items:center;gap:0.35rem;font-size:0.82rem;color:#b91c1c;">
                                <input type="checkbox" name="remove_logo" value="1">
                                <span>Hapus logo</span>
                            </label>
                        </div>
                    @endif
                    <label class="field">Upload Logo Struk (PNG/JPG/WebP, maks 512 KB)
                        <input type="file" name="logo" accept="image/png,image/jpeg,image/webp">
                    </label>
                    <label style="display:inline-flex;align-items:center;gap:0.45rem;font-size:0.86rem;">
                        <input type="checkbox" name="show_logo" value="1" @checked($cfg['show_logo'] ?? false)>
                        <span>Tampilkan logo di atas struk</span>
                    </label>
                    <x-molecules.field name="header_text" label="Tagline / Header Tambahan" maxlength="160" :value="$cfg['header_text'] ?? ''" :remember="false" />
                    <x-molecules.field name="footer_text" label="Pesan Footer Struk" maxlength="240" :value="$cfg['footer_text'] ?? ''" :remember="false" />
                    <div style="display:flex;flex-wrap:wrap;gap:0.85rem;font-size:0.85rem;">
                        <label style="display:inline-flex;align-items:center;gap:0.35rem;"><input type="checkbox" name="show_address" value="1" @checked($cfg['show_address'] ?? true)> Alamat toko</label>
                        <label style="display:inline-flex;align-items:center;gap:0.35rem;"><input type="checkbox" name="show_cashier" value="1" @checked($cfg['show_cashier'] ?? true)> Nama kasir</label>
                        <label style="display:inline-flex;align-items:center;gap:0.35rem;"><input type="checkbox" name="show_discount" value="1" @checked($cfg['show_discount'] ?? true)> Baris diskon</label>
                    </div>
                    <x-atoms.button>Simpan pengaturan struk</x-atoms.button>
                </form>
            </details>
        </div>
    </div>

    <script src="/receipt.js?v={{ @filemtime(public_path('receipt.js')) }}" defer></script>
</x-templates.app>
