import 'package:flutter/material.dart';
import '../../../design_system/molecules/document_summary.dart';
import '../../administration/presentation/admin_form.dart';
import '../../administration/presentation/admin_widgets.dart';
import '../data/erp_repository.dart';

class ErpPage extends StatefulWidget {
  const ErpPage({
    required this.repository,
    this.operatorStore,
    this.initialSection = 'materials',
    this.financeOnly = false,
    super.key,
  });
  final ErpRepository repository;
  final String? operatorStore;
  final String initialSection;
  final bool financeOnly;
  @override
  State<ErpPage> createState() => _ErpPageState();
}

class _ErpPageState extends State<ErpPage> {
  String section = 'materials';
  String? store;
  int page = 1;
  final from = TextEditingController(), to = TextEditingController();
  Map<String, String> filters = {};
  late Future<Map<String, dynamic>> future;
  @override
  void initState() {
    super.initState();
    section = widget.initialSection;
    if (widget.operatorStore != null) {
      section = "productions";
      store = widget.operatorStore;
      filters = {"store_id": store!};
    }
    reload();
  }

  @override
  void dispose() {
    from.dispose();
    to.dispose();
    super.dispose();
  }

  void reload() {
    setState(() {
      future = widget.repository.load(section, page, filters);
    });
  }

  Future<void> _openQuickPurchase(Map<String, String> stores) async {
    final repo = widget.repository;
    try {
      final matCtx = await repo.load('materials', 1, {});
      final supCtx = await repo.load('suppliers', 1, {});
      final materials = <String, String>{};
      for (final row in (matCtx['data'] as List)) {
        if (row is Map && row['active'] != false) {
          materials['${row['id']}'] =
              '${row['name'] ?? row['summary']} (${row['unit'] ?? ''})';
        }
      }
      final suppliers = <String, String>{};
      for (final row in (supCtx['data'] as List)) {
        if (row is Map) {
          suppliers['${row['id']}'] = '${row['name'] ?? row['summary']}';
        }
      }
      if (!mounted) return;
      if (stores.isEmpty || materials.isEmpty) {
        ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(
            content: Text(
              'Tambahkan minimal 1 gudang & 1 bahan baku sebelum Belanja Cepat.',
            ),
          ),
        );
        return;
      }
      if (await openForm(
        context,
        repo.api,
        'Belanja Bahan & Bumbu Cepat (1 Klik)',
        'organizations/${repo.organization}/erp/quick_purchase',
        [
          choiceField('store_id', 'Gudang Tujuan', stores),
          if (suppliers.isNotEmpty)
            choiceField(
              'supplier_id',
              'Pemasok (opsional)',
              suppliers,
              optional: true,
            ),
          AdminField(
            'quantities',
            'Jumlah Beli per Bahan/Bumbu (kosong = tidak dibeli)',
            kind: 'quantity_map',
            options: materials,
          ),
          AdminField(
            'amounts',
            'Total Harga (Rp) per Bahan/Bumbu yang Dibeli',
            kind: 'money_map',
            options: materials,
          ),
          const AdminField(
            'default_expires_on',
            'Tanggal Kedaluwarsa Bahan (YYYY-MM-DD, opsional)',
            kind: 'date',
            optional: true,
          ),
          const AdminField(
            'additional_cost',
            'Ongkir / Biaya Tambahan Total (Rp, opsional)',
            kind: 'integer',
            optional: true,
          ),
          choiceField('cash_account', 'Sumber Kas', const {
            'kas_kecil': 'Kas Kecil (Belanja Harian)',
            'kas_besar': 'Kas Besar',
            'bank': 'Rekening Bank',
          }),
          const AdminField(
            'note',
            'Catatan Belanja (opsional)',
            optional: true,
          ),
        ],
        (r) {
          final d = r['data'];
          return d is Map &&
              d['organization_id'] == repo.organization &&
              d['id'] is String;
        },
        transform: (raw) {
          final exp = (raw['default_expires_on'] ?? '').toString().trim();
          return {
            'store_id': raw['store_id'],
            if (raw['supplier_id'] != null && '${raw['supplier_id']}'.isNotEmpty)
              'supplier_id': raw['supplier_id'],
            'quantities': raw['quantities'],
            'amounts': raw['amounts'],
            if (exp.isNotEmpty) 'default_expires_on': exp,
            'additional_cost': raw['additional_cost'] ?? 0,
            'cash_account': raw['cash_account'] ?? 'kas_kecil',
            'paid_now': true,
            'note': (raw['note'] ?? '').toString().trim().isEmpty
                ? 'Belanja cepat bahan & bumbu harian'
                : '${raw['note']}'.trim(),
          };
        },
        contextText:
            'Bisa input banyak bahan sekaligus (ayam, tuna, bawang putih/merah, kecap, tahu, dll.). Ongkir otomatis dibagi proporsional.',
      )) {
        reload();
      }
    } catch (e) {
      if (!mounted) return;
      ScaffoldMessenger.of(
        context,
      ).showSnackBar(SnackBar(content: Text('Gagal memuat form cepat: $e')));
    }
  }

  Future<void> _openQuickProduction(
    Map<String, String> stores,
    bool canManage,
  ) async {
    final repo = widget.repository;
    try {
      final recCtx = await repo.load('recipes', 1, {});
      final recipes = <String, String>{};
      for (final row in (recCtx['data'] as List)) {
        if (row is Map && row['active'] != false) {
          recipes['${row['id']}'] = '${row['title'] ?? row['summary']}';
        }
      }
      final extraProducts = <String, String>{};
      try {
        final prodRes = await repo.api.request(
          'GET',
          'organizations/${repo.organization}/products?page=1',
        );
        for (final row in (prodRes['data'] as List? ?? const [])) {
          if (row is Map && row['active'] != false) {
            extraProducts['${row['id']}'] =
                '${row['name']} (isi ${row['pack_size']} biji/pack)';
          }
        }
      } catch (_) {}
      if (!mounted) return;
      if (stores.isEmpty || recipes.isEmpty) {
        ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(
            content: Text(
              'Tambahkan minimal 1 gudang & 1 resep sebelum Masak Cepat.',
            ),
          ),
        );
        return;
      }
      if (await openForm(
        context,
        repo.api,
        'Masak / Produksi Cepat (1 Klik)',
        'organizations/${repo.organization}/erp/quick_production',
        [
          choiceField('store_id', 'Dapur / Gudang', stores),
          choiceField('recipe_id', 'Resep Masakan', recipes),
          numberField('runs', 'Jumlah Kali Masak (runs)'),
          const AdminField(
            'good_packs',
            'Hasil Utama (pack, kosong = sesuai resep)',
            kind: 'integer',
            optional: true,
          ),
          const AdminField(
            'good_quantity',
            'Hasil Bahan Setengah Jadi (mis. 2.5 L Chili Oil, opsional)',
            optional: true,
          ),
          if (extraProducts.isNotEmpty)
            AdminField(
              'extra_outputs',
              'Hasil Kemasan Tambahan / Multi-Output (pack, opsional)',
              kind: 'quantity_map',
              options: extraProducts,
              optional: true,
            ),
          dateField('expires_on', 'Tanggal Kedaluwarsa Hasil'),
          const AdminField(
            'failed_pieces',
            'Gagal / Rusak (biji, opsional)',
            kind: 'integer',
            optional: true,
          ),
          const AdminField(
            'labor_cost',
            'Biaya Tenaga Kerja (Rp, opsional)',
            kind: 'integer',
            optional: true,
          ),
          const AdminField(
            'overhead_cost',
            'Biaya Gas / Listrik (Rp, opsional)',
            kind: 'integer',
            optional: true,
          ),
          const AdminField('note', 'Catatan Masak (opsional)', optional: true),
        ],
        (r) {
          final d = r['data'];
          return d is Map &&
              d['organization_id'] == repo.organization &&
              d['id'] is String;
        },
        transform: (raw) {
          final extras = <String, int>{};
          if (raw['extra_outputs'] is Map) {
            for (final e in (raw['extra_outputs'] as Map).entries) {
              final n = int.tryParse('${e.value}'.trim());
              if (n != null && n > 0) extras['${e.key}'] = n;
            }
          }
          final goodQty = (raw['good_quantity'] ?? '').toString().trim();
          return {
            'store_id': raw['store_id'],
            'recipe_id': raw['recipe_id'],
            'runs': raw['runs'],
            if (raw['good_packs'] != null) 'good_packs': raw['good_packs'],
            if (goodQty.isNotEmpty) 'good_quantity': goodQty,
            if (extras.isNotEmpty) 'extra_outputs': extras,
            'expires_on': raw['expires_on'],
            'failed_pieces': raw['failed_pieces'] ?? 0,
            'labor_cost': raw['labor_cost'] ?? 0,
            'overhead_cost': raw['overhead_cost'] ?? 0,
            'auto_release': canManage,
            'note': (raw['note'] ?? '').toString().trim().isEmpty
                ? 'Produksi cepat harian'
                : '${raw['note']}'.trim(),
          };
        },
        contextText: canManage
            ? 'Bahan baku dipotong otomatis (FEFO), HPP dihitung, dan hasil langsung lulus QC ke stok siap kirim.'
            : 'Bahan baku dipotong otomatis (FEFO) dan hasil masuk antrean QC Owner/Admin.',
      )) {
        reload();
      }
    } catch (e) {
      if (!mounted) return;
      ScaffoldMessenger.of(
        context,
      ).showSnackBar(SnackBar(content: Text('Gagal memuat resep cepat: $e')));
    }
  }

  Future<void> _syncJournals() async {
    final repo = widget.repository;
    try {
      final res = await repo.api.request(
        'POST',
        'organizations/${repo.organization}/erp/sync_journals',
        {'limit': 500},
      );
      if (!mounted) return;
      final d = res['data'] is Map ? res['data'] as Map : const {};
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text(
            'Sinkronisasi jurnal selesai (${d['posted'] ?? 0} jurnal baru terposting).',
          ),
        ),
      );
      reload();
    } catch (e) {
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(content: Text('Gagal menyinkronkan jurnal: $e')),
      );
    }
  }

  Future<void> edit(Map<String, dynamic> form, String snapshot) async {
    final repo = widget.repository;
    if (await openForm(
      context,
      repo.api,
      form['label'],
      'organizations/${repo.organization}/erp/${form['operation']}',
      ErpRepository.fields(form),
      (r) {
        final d = r['data'];
        return d is Map &&
            d['organization_id'] == repo.organization &&
            d['id'] is String &&
            d['version'] is int &&
            (form['expected_id'] == null || d['id'] == form['expected_id']) &&
            (form['expected_version'] == null ||
                d['version'] == form['expected_version']);
      },
      fixed: ErpRepository.object(form['fixed']),
      contextText: snapshot,
    )) {
      reload();
    }
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(
      title: Text(
        ErpRepository.financeSections.contains(section)
            ? 'Pembukuan dan jurnal'
            : 'Bahan baku dan produksi',
      ),
      actions: [
        IconButton(
          onPressed: reload,
          icon: const Icon(Icons.refresh),
          tooltip: 'Muat ulang',
        ),
      ],
    ),
    body: Center(
      child: ConstrainedBox(
        constraints: const BoxConstraints(maxWidth: 1000),
        child: ListView(
          padding: const EdgeInsets.all(16),
          children: [
            Text(
              ErpRepository.financeSections.contains(section)
                  ? 'Pemetaan akun disetujui pengelola lain. Periksa antrean dan tanggal sumber sebelum menutup periode. Pembelian wholesale ditampung sebelum rekonsiliasi persediaan.'
                  : 'Hasil produksi masuk karantina sampai diperiksa owner/admin pusat. Jumlah sesuai satuan bahan; biaya rupiah diisi eksplisit.',
            ),
            DropdownButtonFormField<String>(
              initialValue: section,
              isExpanded: true,
              decoration: const InputDecoration(labelText: 'Bagian ERP'),
              items: ErpRepository.sections.entries
                  .where(
                    (e) =>
                        (widget.operatorStore == null ||
                            {
                              'productions',
                              'lots',
                              'recipes',
                            }.contains(e.key)) &&
                        (!widget.financeOnly ||
                            ErpRepository.financeSections.contains(e.key)),
                  )
                  .map(
                    (e) => DropdownMenuItem(
                      value: e.key,
                      child: Text(e.value, overflow: TextOverflow.ellipsis),
                    ),
                  )
                  .toList(),
              onChanged: (v) {
                section = v!;
                page = 1;
                filters = widget.operatorStore == null
                    ? {}
                    : {'store_id': widget.operatorStore!};
                store = widget.operatorStore;
                reload();
              },
            ),
            FutureBuilder<Map<String, dynamic>>(
              future: future,
              builder: (context, s) {
                if (s.connectionState != ConnectionState.done) {
                  return const LinearProgressIndicator();
                }
                if (s.hasError) return Text('${s.error}');
                final c = s.data!,
                    stores = ErpRepository.object(s.data!['filter_stores']),
                    storeChoices = stores.map((k, v) => MapEntry(k, '$v'));
                return Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    if (ErpRepository.financeSections.contains(section) &&
                        c['can_manage'] == true)
                      Padding(
                        padding: const EdgeInsets.only(top: 10, bottom: 6),
                        child: Align(
                          alignment: Alignment.centerLeft,
                          child: FilledButton.icon(
                            key: const Key('erp-sync-journals-btn'),
                            onPressed: _syncJournals,
                            icon: const Icon(Icons.sync),
                            label: const Text('Sinkronkan Jurnal Sekarang'),
                          ),
                        ),
                      ),
                    if (!widget.financeOnly &&
                        !ErpRepository.financeSections.contains(section))
                      Card(
                        key: const Key('erp-quick-mode-card'),
                        margin: const EdgeInsets.only(top: 10, bottom: 8),
                        child: Padding(
                          padding: const EdgeInsets.all(12),
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Text(
                                'Mode Cepat Dapur Pusat',
                                style: Theme.of(context).textTheme.titleSmall
                                    ?.copyWith(fontWeight: FontWeight.w700),
                              ),
                              const SizedBox(height: 6),
                              Wrap(
                                spacing: 8,
                                runSpacing: 8,
                                children: [
                                  if (c['can_manage'] == true)
                                    FilledButton.icon(
                                      key: const Key('erp-quick-purchase-btn'),
                                      onPressed: () =>
                                          _openQuickPurchase(storeChoices),
                                      icon: const Icon(
                                        Icons.shopping_bag_outlined,
                                      ),
                                      label: const Text(
                                        'Belanja Cepat (1 Klik)',
                                      ),
                                    ),
                                  if (c['can_manage'] == true ||
                                      c['can_operate'] == true)
                                    FilledButton.tonalIcon(
                                      key: const Key(
                                        'erp-quick-production-btn',
                                      ),
                                      onPressed: () => _openQuickProduction(
                                        storeChoices,
                                        c['can_manage'] == true,
                                      ),
                                      icon: const Icon(
                                        Icons.local_fire_department_outlined,
                                      ),
                                      label: const Text('Masak Cepat (1 Klik)'),
                                    ),
                                ],
                              ),
                            ],
                          ),
                        ),
                      ),
                    if (!ErpRepository.financeSections.contains(section))
                      DropdownButtonFormField<String>(
                        key: ValueKey('$section:$store'),
                        initialValue: store,
                        isExpanded: true,
                        decoration: const InputDecoration(labelText: 'Gudang'),
                        items: [
                          if (widget.operatorStore == null)
                            const DropdownMenuItem(
                              value: '',
                              child: Text('Semua gudang'),
                            ),
                          ...stores.entries.map(
                            (e) => DropdownMenuItem(
                              value: e.key,
                              child: Text('${e.value}'),
                            ),
                          ),
                        ],
                        onChanged: (v) {
                          store = v == '' ? null : v;
                          filters = {...filters};
                          filters.remove('store_id');
                          if (store != null) filters['store_id'] = store!;
                          page = 1;
                          reload();
                        },
                      ),
                    if ({
                      'journals',
                      'trial_balance',
                      'closings',
                      'income_statement',
                      'balance_sheet',
                    }.contains(section))
                      DropdownButtonFormField<String>(
                        initialValue: filters['period_id'],
                        isExpanded: true,
                        decoration: const InputDecoration(
                          labelText: 'Periode pembukuan',
                        ),
                        items:
                            ErpRepository.object(
                                  c['filter_periods'] ?? <String, dynamic>{},
                                ).entries
                                .map(
                                  (e) => DropdownMenuItem(
                                    value: e.key,
                                    child: Text('${e.value}'),
                                  ),
                                )
                                .toList(),
                        onChanged: (v) {
                          filters = {...filters, 'period_id': v!};
                          page = 1;
                          reload();
                        },
                      ),
                    if (section == 'report') ...[
                      TextField(
                        controller: from,
                        decoration: const InputDecoration(
                          labelText: 'Dari WIB (YYYY-MM-DD)',
                        ),
                      ),
                      TextField(
                        controller: to,
                        decoration: const InputDecoration(
                          labelText: 'Sampai inklusif WIB (YYYY-MM-DD)',
                        ),
                      ),
                      TextButton(
                        onPressed: () {
                          filters = {
                            ...filters,
                            'from': from.text.trim(),
                            'to': to.text.trim(),
                          };
                          page = 1;
                          reload();
                        },
                        child: const Text('Terapkan periode'),
                      ),
                    ],
                    if (c['notice'] is String) Text(c['notice']),
                    for (final f in c['forms'])
                      Padding(
                        padding: const EdgeInsets.symmetric(vertical: 6),
                        child: FilledButton(
                          onPressed: () => edit(ErpRepository.object(f), ''),
                          child: Text(f['label']),
                        ),
                      ),
                    for (final row in c['data'])
                      DocumentSummary(
                        text: row['summary'],
                        actions: [
                          if (section == 'lots' &&
                              widget.operatorStore == null) ...[
                            TextButton(
                              onPressed: () {
                                section = 'trace';
                                page = 1;
                                filters = {'lot_id': row['id']};
                                reload();
                              },
                              child: const Text('Jejak pemakaian'),
                            ),
                            TextButton(
                              onPressed: () {
                                section = 'ledger';
                                page = 1;
                                filters = {'lot_id': row['id']};
                                reload();
                              },
                              child: const Text('Pergerakan lot'),
                            ),
                          ],
                          for (final f in row['forms'])
                            TextButton(
                              onPressed: () =>
                                  edit(ErpRepository.object(f), row['summary']),
                              child: Text(f['label']),
                            ),
                        ],
                      ),
                    Wrap(
                      children: [
                        TextButton(
                          onPressed: page > 1
                              ? () {
                                  page--;
                                  reload();
                                }
                              : null,
                          child: const Text('Sebelumnya'),
                        ),
                        Text('Halaman $page'),
                        TextButton(
                          onPressed: c['next_page_url'] != null
                              ? () {
                                  page++;
                                  reload();
                                }
                              : null,
                          child: const Text('Berikutnya'),
                        ),
                      ],
                    ),
                  ],
                );
              },
            ),
          ],
        ),
      ),
    ),
  );
}
