import 'package:flutter/material.dart';
import '../../core/modules/feature_module.dart';

class ModuleNavigation extends StatelessWidget {
  const ModuleNavigation({
    required this.modules,
    required this.selected,
    required this.onSelected,
    super.key,
  });
  final List<FeatureModule> modules;
  final int selected;
  final ValueChanged<int> onSelected;
  static String? _hintFor(String label) => switch (label) {
    'POS' => 'Layani pembeli, keranjang & cetak struk',
    'Katalog' => 'Lihat daftar menu dan harga jual toko',
    'Stok' => 'Buka kemasan, kukus cepat FEFO & tutup hari',
    'Kas shift' => 'Uang laci kasir, setor kas & riwayat shift',
    'Pesanan' => 'Minta stok ke pusat & konfirmasi barang datang',
    'Gudang' => 'Proses pesanan & kirim stok ke booth/mitra',
    'Laporan' => 'Ringkasan omzet harian & laporan komersial',
    'Produksi ERP' => 'Belanja bahan 1 klik & masak produksi FEFO',
    'Administrasi' => 'Titip frozen CRM, belanja/masak pusat & keuangan',
    'Audit' => 'Riwayat aktivitas keamanan (lanjutan)',
    _ => null,
  };

  @override
  Widget build(BuildContext context) {
    final overflow = modules.length > 5;
    final visible = overflow ? modules.take(4).toList() : modules;
    return NavigationBar(
      selectedIndex: overflow && selected >= 4 ? 4 : selected,
      onDestinationSelected: (index) async {
        if (!overflow || index < 4) {
          onSelected(index);
          return;
        }
        final chosen = await showModalBottomSheet<int>(
          context: context,
          builder: (context) => SafeArea(
            child: ListView(
              shrinkWrap: true,
              children: [
                Padding(
                  padding: const EdgeInsets.fromLTRB(16, 14, 16, 6),
                  child: Text(
                    'Menu lainnya',
                    style: Theme.of(context).textTheme.titleMedium?.copyWith(
                      fontWeight: FontWeight.w700,
                    ),
                  ),
                ),
                for (var i = 4; i < modules.length; i++)
                  ListTile(
                    leading: Icon(modules[i].icon),
                    title: Text(modules[i].label),
                    subtitle: _hintFor(modules[i].label) != null
                        ? Text(_hintFor(modules[i].label)!)
                        : null,
                    selected: i == selected,
                    onTap: () => Navigator.pop(context, i),
                  ),
              ],
            ),
          ),
        );
        if (chosen != null && context.mounted) onSelected(chosen);
      },
      destinations: [
        for (final module in visible)
          NavigationDestination(icon: Icon(module.icon), label: module.label),
        if (overflow)
          NavigationDestination(
            icon: const Icon(Icons.more_horiz),
            label: selected >= 4 ? modules[selected].label : 'Lainnya',
          ),
      ],
    );
  }
}
