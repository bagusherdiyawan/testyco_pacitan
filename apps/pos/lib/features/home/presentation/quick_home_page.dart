import 'package:flutter/material.dart';
import '../../../core/modules/feature_module.dart';

class QuickHomePage extends StatelessWidget {
  const QuickHomePage({
    required this.storeName,
    required this.modules,
    required this.onSelectModule,
    super.key,
  });

  final String storeName;
  final List<FeatureModule> modules;
  final ValueChanged<int> onSelectModule;

  static (String title, String subtitle, Color tint) _describe(
    FeatureModule module,
  ) => switch (module.id) {
    'sales' => (
      'Kasir Jualan (POS)',
      'Buka shift, layani pembeli & cetak struk',
      const Color(0xFFB91C1C),
    ),
    'inventory' => (
      'Kukus & Stok Booth',
      'Buka kemasan, kukus cepat FEFO & tutup hari',
      const Color(0xFFD97706),
    ),
    'manufacturing' => (
      'Belanja & Masak (Dapur)',
      'Belanja bahan 1 klik & produksi otomatis FEFO',
      const Color(0xFF0F766E),
    ),
    'ordering' => (
      'Pesan & Terima Stok',
      'Minta stok ke pusat & konfirmasi barang datang',
      const Color(0xFF2563EB),
    ),
    'fulfillment' => (
      'Kirim Stok Gudang',
      'Proses pesanan cabang & kirim barang',
      const Color(0xFF4F46E5),
    ),
    'administration' => (
      'Titip Frozen & Administrasi',
      'Reseller frozen, belanja/masak pusat & keuangan',
      const Color(0xFF047857),
    ),
    'shifts' => (
      'Kas & Riwayat Shift',
      'Pantau uang laci, setor kas & tutup shift',
      const Color(0xFF7C3AED),
    ),
    'reporting' => (
      'Omzet & Laporan',
      'Lihat penjualan harian, produk terlaris & kas',
      const Color(0xFF0369A1),
    ),
    'catalog' => (
      'Produk & Harga',
      'Cek daftar menu dan harga jual toko',
      const Color(0xFF475569),
    ),
    'audit' => (
      'Riwayat Aktivitas (Lanjutan)',
      'Jejak log keamanan organisasi',
      const Color(0xFF64748B),
    ),
    _ => (module.label, 'Buka fitur ${module.label}', const Color(0xFF334155)),
  };

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Scaffold(
      appBar: AppBar(title: Text('Tugas Harian · $storeName')),
      body: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          Card(
            child: Padding(
              padding: const EdgeInsets.all(16),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(
                    'Alur Kerja Harian TestyCo',
                    style: theme.textTheme.titleMedium?.copyWith(
                      fontWeight: FontWeight.w700,
                    ),
                  ),
                  const SizedBox(height: 6),
                  Text(
                    '1. Belanja Bahan  →  2. Masak / Produksi  →  3. Kirim / Titip Frozen  →  4. Kukus & Jualan Kasir',
                    style: theme.textTheme.bodySmall?.copyWith(
                      color: theme.colorScheme.onSurfaceVariant,
                    ),
                  ),
                ],
              ),
            ),
          ),
          const SizedBox(height: 12),
          Text(
            'Pilih pekerjaan yang ingin dilakukan sekarang:',
            style: theme.textTheme.titleSmall?.copyWith(
              fontWeight: FontWeight.w700,
            ),
          ),
          const SizedBox(height: 8),
          for (var i = 0; i < modules.length; i++)
            Builder(
              builder: (context) {
                final m = modules[i];
                final (title, subtitle, tint) = _describe(m);
                return Card(
                  margin: const EdgeInsets.only(bottom: 10),
                  child: ListTile(
                    contentPadding: const EdgeInsets.symmetric(
                      horizontal: 14,
                      vertical: 6,
                    ),
                    leading: CircleAvatar(
                      backgroundColor: tint.withValues(alpha: 0.12),
                      foregroundColor: tint,
                      child: Icon(m.icon),
                    ),
                    title: Text(
                      title,
                      style: const TextStyle(fontWeight: FontWeight.w700),
                    ),
                    subtitle: Text(subtitle),
                    trailing: const Icon(Icons.chevron_right),
                    onTap: () {
                      onSelectModule(i);
                      Navigator.of(context).pop();
                    },
                  ),
                );
              },
            ),
        ],
      ),
    );
  }
}
