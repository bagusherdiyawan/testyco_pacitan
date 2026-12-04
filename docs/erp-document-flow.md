# Document Flow ERP TestyCo Pacitan

Dokumen ini menjelaskan alur dokumen, perpindahan stok, alur kas, hak akses, dan persetujuan **end-to-end** pada sistem **ERP TestyCo** sesuai implementasi aktual di aplikasi web Filament dan API backend.

**Prinsip Pengendalian Sistem:**
1. Setiap perubahan stok wajib melalui dokumen transaksi yang tercatat di **Stock Ledger / Material Ledger** (tidak pernah mengubah saldo langsung atau menghapus histori).
2. Penilaian persediaan menggunakan **Aktual per Batch/Lot + FEFO** (barang paling dekat kedaluwarsa keluar lebih dulu).
3. Transaksi di atas **Batas Nominal Persetujuan Manager** (dapat diatur sendiri oleh Owner) otomatis memerlukan persetujuan **Owner**.

---

## 0. Peta Besar End-to-End ERP TestyCo

```mermaid
flowchart LR
    A["1. Pembelian Bahan & Perlengkapan\n(/erp?section=purchases)"] --> B["2. Gudang Bahan & QC Lot\n(/erp?section=lots)"]
    B --> C["3. Produksi Multi-Output & HPP\n(/erp?section=productions)"]
    C --> D["4. QC Hasil Produksi\n(Owner / Admin)"]
    D --> E1["5A. Distribusi ke Booth & Mitra\n(/orders)"]
    D --> E2["5B. Retail Frozen Food & CRM\n(/retail-frozen)"]
    E1 --> F["6. Operasional Booth & POS Kasir\n(/stock-control & /pos)"]
    E2 --> G["7. Rekonsiliasi & Penagihan\n(Titip Stok / Tempo / Lepas)"]
    F --> H["8. Keuangan, Laba Rugi,\nArus Kas & Audit\n(/accounting, /reports, /audit)"]
    G --> H
    A --> H
```

---

## 1. Alur Pembelian, Landed Cost & Batas Persetujuan

Digunakan oleh **Purchasing / Admin / Owner** di menu **Dapur Pusat & ERP → Bahan, Beli & Produksi** (`/erp?section=purchases`).

```mermaid
flowchart TD
    S0["Master Barang\nKategori: Bahan Baku / Kemasan /\nAlat Produksi / Perlengkapan"] --> S1["Buat Draft Pembelian (PO)\n- Supplier opsional (bisa beli pasar)\n- Jumlah & Total Harga per item\n- Biaya Tambahan (Ongkir / Bongkar Muat)\n- Pilih Sumber Dana (Kas Besar / Kas Kecil / Bank)"]
    S1 --> S2["Alokasi Landed Cost Otomatis\nNilai Persediaan = Harga Barang + Alokasi Ongkir\nContoh: Rp500.000 + Rp10.000 / 10kg = Rp51.000/kg"]
    S2 --> S3{"Total Nominal <= Batas\nPersetujuan Manager?"}
    S3 -->|Ya| S4A["Disetujui Manager / Admin\natau Owner"]
    S3 -->|Tidak| S4B["Wajib Disetujui Owner\n(Admin/Manager ditolak 403)"]
    S4A --> S5["Penerimaan Fisik Barang (Receive)\n- Input qty aktual & kode lot\n- Harga faktur aktual (opsional)\n- Tanggal terima & kedaluwarsa"]
    S4B --> S5
    S5 --> S6{"Bahan Wajib QC\n(qc_required)?"}
    S6 -->|Ya| S7A["Masuk Karantina Lot\n-> Loloskan / Tolak / Retur di QC Lot"]
    S6 -->|Tidak| S7B["Langsung Siap Pakai\n(Usable Lot)"]
    S7A --> S8["Pembayaran ke Supplier\n- Tunai / Transfer Manual\n- Dompet: Kas Besar / Kas Kecil / Bank\n- Tercatat di Laporan Arus Kas"]
    S7B --> S8
```

---

## 2. Alur Produksi Multi-Output, HPP Aktual & Dual-Control QC

Digunakan oleh **Tim Produksi / Gudang Pusat / Owner** di menu **Dapur Pusat & ERP** (`/erp?section=recipes` & `/erp?section=productions`).

```mermaid
flowchart TD
    P1["1. Resep / BOM\nTentukan bahan baku per proses\n(Output: Produk Jadi atau Setengah Jadi)"] --> P2["2. Rencana Produksi (Planned)\nPilih Gudang, Resep & Jumlah Proses\nSistem hitung kebutuhan bahan di Planning"]
    P2 --> P3["3. Catat Pelaksanaan & Hasil Aktual\n- Pemakaian aktual lot bahan (wajib FEFO)\n- Biaya Tenaga Kerja & Overhead (gas/listrik)\n- Input hasil produk utama (pack)\n- Input hasil tambahan multi-produk (opsional):\n  mis. Isi 12 (10 pack) + Isi 28 (10 pack) + Curah (10 pcs)\n- Input jumlah gagal / susut (pcs)"]
    P3 --> P4["4. Perhitungan HPP Otomatis\nTotal Biaya = Bahan Aktual + Tenaga Kerja + Overhead\nDialokasikan proporsional ke seluruh batch hasil (per pcs)"]
    P4 --> P5["5. Status: Menunggu QC (Karantina)\nSeluruh batch hasil terkunci di Karantina\n(Belum bisa dijual atau dikirim)"]
    P5 --> P6{"6. Pemeriksaan QC Produksi\n(Wajib Owner / Admin)"}
    P6 -->|Lolos QC| P7A["Semua Batch Hasil Rilis Atomik\nke Stok Utuh Siap Distribusi"]
    P6 -->|Ditolak| P7B["Semua Batch Masuk Susut (Waste)\n& Tercatat di Jejak Produksi"]
```

---

## 3. Alur Distribusi ke Booth & Pesanan Mitra Resmi

Digunakan oleh **Mitra Booth / Gudang Pusat** di menu **Pesanan & Kiriman** (`/orders`).

```mermaid
flowchart LR
    O1["Booth / Mitra Buat Pesanan\n(Preview Harga Server)"] --> O2["Persetujuan Pimpinan\n(Approved)"]
    O2 --> O3["Gudang Pusat Proses\n& Kirim Fisik (Dispatch)\nPilih Batch -> Potong Stok Gudang"]
    O3 --> O4["Booth / Mitra Terima Fisik\nInput Baik (Pack) & Rusak (Pack)\n+ Catatan Kondisi"]
    O4 --> O5A["Barang Baik -> Masuk Stok Utuh Booth"]
    O4 --> O5B["Barang Rusak -> Masuk Karantina\n& Buka Kasus Selisih (Discrepancy)"]
    O5B --> O6["Kesepakatan Penyelesaian:\nKirim Pengganti / Retur Fisik / Kredit Tagihan"]
```

---

## 4. Alur Retail Frozen Food (CRM Non-Login: Titip Stok, Jual Lepas, Cash Tempo)

Digunakan oleh **Sales / Admin / Owner Pusat** untuk warung, toko frozen food, & reseller tanpa akun login di menu **Retail Frozen & CRM** (`/retail-frozen`).

```mermaid
flowchart TD
    R0["Daftar Pelanggan / Reseller di CRM\nNama Toko, WA, Alamat, Skema Utama & Tempo"] --> R1["Buat Transaksi Pengiriman / Penjualan\nPilih Gudang, Pelanggan, Batch & Harga/Pack\nStok Utuh Gudang langsung terpotong"]
    R1 --> R2{"Skema Transaksi"}

    R2 -->|1. Titip Stok / Konsinyasi| C1["Status: Open\nPiutang awal Rp0 (barang masih titipan)"]
    C1 --> C2["Rekonsiliasi Berkala (Mingguan)\nPetugas cek kulkas toko:\n- Input Sisa di Toko (pack)\n- Input Retur Fisik ditarik (pack)"]
    C2 --> C3["Sistem Hitung Otomatis\nTerjual = Awal - Sisa - Retur\nContoh: 10 - 5 - 0 = 5 pack x Rp10.000 = Rp50.000\nRetur fisik otomatis kembali ke Karantina Gudang"]
    C3 --> C4["Tarik Uang Sekarang (Tunai/Transfer)\natau Biarkan Jadi Piutang"]

    R2 -->|2. Jual Lepas| B1["Langsung Tercatat Terjual Penuh\nInput Pembayaran Awal (Lunas / Sebagian)"]
    R2 -->|3. Cash Tempo| T1["Tercatat Terjual Penuh + Tanggal Jatuh Tempo\nMasuk Daftar Piutang Pelanggan"]

    C4 --> R3["Catat Pelunasan Piutang\nPilih Dompet: Kas Besar / Kas Kecil / Bank\nOtomatis masuk Laporan Arus Kas"]
    B1 --> R3
    T1 --> R3
```

---

## 5. Alur Operasional Harian Booth, Stock Kukus, POS & Tutup Hari

Digunakan oleh **Manajer Toko & Kasir Booth** di menu **Buka, Kukus & Opname** (`/stock-control`) dan **Kasir POS** (`/pos`).

```mermaid
flowchart TD
    K1["Stok Utuh Booth (Pack Segel)"] -->|Buka Kemasan| K2["Beku Terbuka (Pcs)\n1 pack isi 28 -> 28 pcs"]
    K2 -->|Kukus Siap Jual| K3["Stock Kukus / Siap Jual (Pcs)\nSumber stok otomatis POS\n(Bisa dijual per porsi isi 4 / 6 / 10 pcs)"]

    K3 --> P1["Kasir Buka Shift + Modal Awal\n(/pos)"]
    P1 --> P2["Transaksi Penjualan POS\n- Tunai / QRIS / Transfer Manual\n- Voucher Promo\n- Potong Stock Kukus (pcs) & Kemasan\n- Cetak Struk Thermal 58/80mm"]
    P2 --> P3["Kas Masuk / Keluar Shift\n(mis. belanja es/plastik pakai persetujuan)"]
    P2 -.-> P4["Refund Manager\n(Jika ada pembatalan -> stok retur ke Karantina)"]

    K3 --> EOD["Tutup Hari: Kembalikan Sisa Kukus\n(/stock-control -> Kembalikan Sisa Kukus)"]
    EOD -->|Layak Simpan Chiller| EOD1["Kembali ke Stock Booth (Terbuka / pcs)\nTanda: Prioritas Jual Pertama Besok"]
    EOD -->|Rusak / Basi| EOD2["Masuk Susut (Waste)\nTercatat sebagai kerugian harian"]

    P3 --> CL["Tutup Shift Kasir (Blind-Close)\nHitung Kas Fisik -> Sistem Hitung Selisih\n+ Stock Opname Fisik (Dual-Control Approval)"]
```

---

## 6. Alur Keuangan, Pembukuan, Batas Persetujuan & Arus Kas

Digunakan oleh **Owner / Admin Keuangan** di menu **Keuangan & Laporan** (`/reports`, `/expenses`, `/accounting`).

```mermaid
flowchart LR
    S1["Penjualan POS\n(Tunai & Non-Tunai)"] --> CF["Laporan Arus Kas\n(/accounting?section=cash_flow)"]
    S2["Penarikan Retail Frozen\n(Kas Besar / Kecil / Bank)"] --> CF
    S3["Pembayaran Pembelian Bahan\n(Kas Besar / Kecil / Bank)"] --> CF
    S4["Biaya Operasional & Jurnal\n(/expenses & /accounting)"] --> LIM{"Nominal > Batas\nManager?"}
    LIM -->|Ya| OWN["Wajib Posting oleh Owner"]
    LIM -->|Tidak| MGR["Posting oleh Pengelola Berbeda\n(Dual-Control)"]
    OWN --> GL["Buku Besar & Laporan Keuangan\n- Neraca Saldo (Trial Balance)\n- Laba Rugi (Income Statement)\n- Posisi Keuangan (Balance Sheet)\n- Tutup Buku Formal (Closing)"]
    MGR --> GL
    GL --> CF
    GL --> AUD["Jejak Audit & Ekspor CSV\n(/audit)"]
```

---

## 7. Matriks Ringkas Menu, Peran & Dampak Sistem

| Dokumen / Aktivitas | URL Aplikasi | Peran Berwenang | Dampak Stok | Dampak Keuangan / Kas |
| :--- | :--- | :--- | :--- | :--- |
| **Master Bahan/Alat & Resep** | `/erp` | Owner, Admin | — | — |
| **Pembelian + Landed Cost** | `/erp?section=purchases` | Owner, Admin (sesuai batas nominal) | Terima barang -> Lot Bahan (Karantina/Usable) | Utang Supplier & Kas Keluar (`Kas Besar`/`Kas Kecil`/`Bank`) |
| **Produksi Multi-Output** | `/erp?section=productions` | Owner, Admin, Operator Produksi | Potong Lot Bahan (FEFO) -> Buat Batch Jadi (Karantina) | HPP Aktual per batch & per pcs |
| **QC Hasil Produksi** | `/erp?section=productions` | **Owner / Admin saja** | Rilis Karantina -> Stok Utuh (atau Susut) | Nilai persediaan barang jadi siap jual |
| **Retail Frozen & CRM** | `/retail-frozen` | Owner, Admin, Gudang, Manajer | Kirim -> Potong Stok Utuh; Retur -> Karantina | Piutang Retail & Kas Masuk (`Kas Besar`/`Kas Kecil`/`Bank`) |
| **Buka, Kukus & Sisa Kukus** | `/stock-control` | Manajer Toko, Staf Stok | Utuh → Terbuka → Siap Jual → Kembali Chiller / Susut | Catatan efisiensi & susut harian |
| **Stock Opname / Adjustment** | `/stock-control` & `/erp?section=counts` | Pengusul + Peninjau Berbeda (+ cek batas Owner) | Penyesuaian saldo via ledger tanpa hapus histori | Nilai koreksi persediaan |
| **Kasir POS & Shift** | `/pos` & `/receipts` | Kasir, Manajer Toko | Potong Stock Kukus (pcs) & Kemasan | Kas Masuk Shift & Laporan Penjualan |
| **Biaya Operasional & Jurnal** | `/expenses` & `/accounting` | Owner, Admin (cek batas nominal) | — | Jurnal Double-Entry, Laba Rugi & Arus Kas |
| **Pengaturan Batas Nominal** | `/accounting?section=approval_policies` | **Owner saja** | — | Mengatur ambang persetujuan Manager vs Owner |
| **Laporan Arus Kas & Audit** | `/accounting?section=cash_flow` & `/audit` | Owner, Admin | — | Ringkasan arus kas masuk/keluar per dompet & audit CSV |
