# Stok awal toko mitra

Mitra yang sudah memiliki barang di tokonya mencatatnya lewat **Stok Awal Mitra** (web).

1. Pimpinan mitra mengajukan: toko, produk dari katalog mitra, kode batch, tanggal kedaluwarsa, jumlah kemasan dan catatan.
2. Owner/admin pusat menyetujui atau menolak (alasan wajib saat menolak). Pimpinan mitra dapat membatalkan selama masih menunggu.
3. Stok baru masuk ke batch toko setelah disetujui, dengan sumber ledger `partner_opening`.

Pengajuan boleh dibuat kapan saja (keputusan pemilik produk). Pusat hanya melihat pengajuan, bukan stok toko mitra.
Seperti penerimaan awal gudang, yang dicatat hanya jumlah fisik: tidak ada nilai rupiah atau jurnal otomatis.

API: `GET partner-stock-openings`, `POST stores/{store}/partner-stock-openings`,
`POST partner-stock-openings/{opening}/{approve|reject|cancel}` (dengan `operation_id` dan `version`).
