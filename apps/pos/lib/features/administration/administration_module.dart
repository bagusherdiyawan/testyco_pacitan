import 'package:flutter/material.dart';
import '../manufacturing/data/erp_repository.dart';
import '../manufacturing/presentation/erp_page.dart';
import '../../core/modules/feature_module.dart';
import '../../core/network/api_client.dart';
import 'data/admin_repository.dart';
import 'presentation/admin_widgets.dart';
import 'presentation/assets_page.dart';
import 'presentation/billing_page.dart';
import 'presentation/commercial_report_page.dart';
import 'presentation/contracts_page.dart';
import 'presentation/preorders_page.dart';
import 'presentation/retail_frozen_page.dart';
import 'presentation/vouchers_page.dart';

class AdministrationModule implements FeatureModule {
  const AdministrationModule(this.api);
  final ApiClient api;
  @override
  String get id => 'administration';
  @override
  String get label => 'Administrasi';
  @override
  IconData get icon => Icons.business_center_outlined;
  @override
  Widget buildPage() => AdministrationOrganizations(api: api);
}

class AdministrationAction extends StatelessWidget {
  const AdministrationAction({required this.api, super.key});
  final ApiClient api;
  @override
  Widget build(BuildContext context) => IconButton(
    tooltip: 'Administrasi organisasi',
    icon: const Icon(Icons.business_center_outlined),
    onPressed: () => Navigator.of(context).push(
      MaterialPageRoute(builder: (_) => AdministrationOrganizations(api: api)),
    ),
  );
}

class AdministrationOrganizations extends StatelessWidget {
  const AdministrationOrganizations({required this.api, super.key});
  final ApiClient api;
  @override
  Widget build(BuildContext context) => AdminList(
    title: 'Administrasi organisasi',
    load: (page) async {
      final r = await api.request('GET', 'organizations?page=$page');
      AdminRepository.pageRows(r, page);
      return r;
    },
    body: (context, data, reload) => [
      const Text(
        'Pilih organisasi dengan keanggotaan pengelola aktif. Setiap tindakan diperiksa kembali oleh server.',
      ),
      for (final org in data['data'])
        if (AdminRepository.manages(org))
          ListTile(
            title: Text(org['name']),
            subtitle: Text('${org['role']}'),
            trailing: const Icon(Icons.chevron_right),
            onTap: () => Navigator.of(context).push(
              MaterialPageRoute(
                builder: (_) => AdministrationHome(
                  api: api,
                  organization: Map<String, dynamic>.from(org),
                ),
              ),
            ),
          ),
      if (!(data['data'] as List).any((row) => AdminRepository.manages(row)))
        const Text(
          'Tidak ada organisasi yang dapat dikelola pada halaman ini.',
        ),
    ],
  );
}

class AdministrationHome extends StatelessWidget {
  const AdministrationHome({
    required this.api,
    required this.organization,
    super.key,
  });
  final ApiClient api;
  final Map<String, dynamic> organization;
  @override
  Widget build(BuildContext context) {
    final id = organization['id'] as String;
    final isCenterManager =
        organization['type'] == 'center' &&
        ['owner', 'admin'].contains(organization['role']);
    final canBookkeep =
        isCenterManager ||
        (organization['type'] == 'partner' &&
            organization['role'] == 'partner_lead');
    final groups = <String, List<(String, String, IconData, Widget)>>{
      'Operasional & Distribusi Harian': [
        if (isCenterManager &&
            const bool.fromEnvironment(
              'FEATURE_MANUFACTURING',
              defaultValue: true,
            ))
          (
            'Bahan baku dan produksi',
            'Belanja cepat 1 klik, masak FEFO & stok bahan',
            Icons.soup_kitchen_outlined,
            ErpPage(repository: ErpRepository(api, id)),
          ),
        (
          'Retail Frozen Food & CRM',
          'Titip jual reseller frozen, rekonsiliasi sisa & tagihan',
          Icons.ac_unit_outlined,
          RetailFrozenPage(api: api, organization: id),
        ),
        (
          'Pre-Order, Transfer & Alert ED',
          'Catat PO acara & DP, pantau transfer antar booth & stok mendekati ED',
          Icons.event_available_outlined,
          PreordersPage(api: api, organization: id),
        ),
        (
          'Invoice dan konsinyasi',
          'Tagihan pengiriman mitra & rekonsiliasi konsinyasi',
          Icons.receipt_long_outlined,
          BillingOrdersPage(
            api: api,
            organization: id,
            center: organization['type'] == 'center',
          ),
        ),
      ],
      'Laporan & Keuangan': [
        (
          'Laporan komersial',
          'Pantau omzet, margin & performa penjualan',
          Icons.bar_chart_outlined,
          CommercialReportPage(api: api, organization: id),
        ),
        if (canBookkeep)
          (
            'Pembukuan dan jurnal otomatis',
            'Arus kas, laba rugi, batas persetujuan & jurnal',
            Icons.account_balance_outlined,
            ErpPage(
              repository: ErpRepository(api, id),
              initialSection: 'posting',
              financeOnly: organization['type'] != 'center',
            ),
          ),
        (
          'Konfigurasi voucher',
          'Atur kupon diskon dan promo penjualan',
          Icons.confirmation_num_outlined,
          VouchersPage(api: api, organization: id),
        ),
      ],
      'Tata Kelola & Lanjutan': [
        (
          'Kontrak kemitraan',
          'Persetujuan dokumen kerja sama resmi',
          Icons.handshake_outlined,
          ContractsPage(api: api, organization: id),
        ),
        (
          'Administrasi aset',
          'Catatan freezer, booth & peralatan',
          Icons.inventory_2_outlined,
          AssetsPage(api: api, organization: id),
        ),
      ],
    };
    return Scaffold(
      appBar: AppBar(title: Text('Administrasi ${organization['name']}')),
      body: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          for (final group in groups.entries) ...[
            if (group.value.isNotEmpty) ...[
              Padding(
                padding: const EdgeInsets.only(top: 8, bottom: 6, left: 4),
                child: Text(
                  group.key,
                  style: Theme.of(context).textTheme.titleSmall?.copyWith(
                    fontWeight: FontWeight.w700,
                    color: Theme.of(context).colorScheme.primary,
                  ),
                ),
              ),
              for (final item in group.value)
                Card(
                  margin: const EdgeInsets.only(bottom: 8),
                  child: ListTile(
                    leading: Icon(item.$3),
                    title: Text(
                      item.$1,
                      style: const TextStyle(fontWeight: FontWeight.w600),
                    ),
                    subtitle: Text(item.$2),
                    trailing: const Icon(Icons.chevron_right),
                    onTap: () => Navigator.of(
                      context,
                    ).push(MaterialPageRoute(builder: (_) => item.$4)),
                  ),
                ),
            ],
          ],
        ],
      ),
    );
  }
}
