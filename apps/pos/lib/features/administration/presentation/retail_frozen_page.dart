import 'package:flutter/material.dart';
import '../../../core/network/api_client.dart';
import '../application/admin_mutation.dart';
import 'admin_form.dart';
import 'admin_widgets.dart';

class RetailFrozenPage extends StatefulWidget {
  const RetailFrozenPage({
    required this.api,
    required this.organization,
    super.key,
  });
  final ApiClient api;
  final String organization;

  @override
  State<RetailFrozenPage> createState() => _RetailFrozenPageState();
}

class _RetailFrozenPageState extends State<RetailFrozenPage> {
  static const schemes = <String, String>{
    'consignment': 'Titip Stok (Konsinyasi)',
    'buyout': 'Jual Lepas',
    'credit': 'Cash Tempo',
  };

  static const wallets = <String, String>{
    'kas_besar': 'Kas Besar Pusat',
    'kas_kecil': 'Kas Kecil Pusat',
    'bank': 'Rekening Bank',
  };

  late Future<Map<String, dynamic>> future;
  String tab = 'transactions';

  @override
  void initState() {
    super.initState();
    reload();
  }

  String get _base => 'organizations/${widget.organization}/retail-frozen';

  void reload() {
    setState(() {
      future = _load();
    });
  }

  Future<Map<String, dynamic>> _load() async {
    final res = await widget.api.request('GET', '$_base/context');
    if (res['organization_id'] != widget.organization) {
      throw const FormatException('Cakupan Retail Frozen tidak cocok.');
    }
    return res;
  }

  String _today() {
    final now = DateTime.now();
    final m = now.month.toString().padLeft(2, '0');
    final d = now.day.toString().padLeft(2, '0');
    return '${now.year}-$m-$d';
  }

  String _rp(Object? value) {
    final n = value is int ? value : int.tryParse('$value') ?? 0;
    final s = n.abs().toString();
    final buf = StringBuffer();
    for (var i = 0; i < s.length; i++) {
      if (i > 0 && (s.length - i) % 3 == 0) {
        buf.write('.');
      }
      buf.write(s[i]);
    }
    return '${n < 0 ? '-Rp ' : 'Rp '}$buf';
  }

  Future<void> _addCustomer() async {
    if (await openForm(
      context,
      widget.api,
      'Tambah Pelanggan / Reseller Frozen',
      '$_base/customers',
      [
        textField('name', 'Nama Toko / Warung / Reseller'),
        const AdminField('phone', 'No. WhatsApp / Telepon', optional: true),
        choiceField('default_scheme', 'Skema Utama', schemes),
        numberField('credit_days', 'Tempo Default (hari)'),
        const AdminField('address', 'Alamat Pengiriman', optional: true),
        const AdminField('notes', 'Catatan Kunjungan', optional: true),
      ],
      (r) => documentAck(
        r,
        scopeKey: 'organization_id',
        scope: widget.organization,
        version: 1,
      ),
      contextText:
          'Pelanggan retail/reseller dikelola langsung oleh admin atau sales tanpa akun login sendiri.',
    )) {
      reload();
    }
  }

  Future<void> _createTransaction(Map<String, dynamic> data) async {
    final stores = <String, String>{};
    for (final s in (data['stores'] as List? ?? const [])) {
      stores['${s['id']}'] = '${s['name']}';
    }
    final customers = <String, String>{};
    for (final c in (data['customers'] as List? ?? const [])) {
      if (c['active'] == true) {
        customers['${c['id']}'] = '${c['name']}';
      }
    }
    final batches = <String, String>{};
    for (final b in (data['batches'] as List? ?? const [])) {
      batches['${b['id']}'] =
          '${b['name']} · ${b['batch_code']} (sisa ${b['usable_packs']} pack · ${_rp(b['suggested_price'])})';
    }
    if (customers.isEmpty || batches.isEmpty) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(
          content: Text(
            'Pastikan sudah ada pelanggan aktif dan stok batch utuh di gudang.',
          ),
        ),
      );
      return;
    }

    if (await openForm(
      context,
      widget.api,
      'Kirim / Jual Retail Frozen',
      '$_base/transactions',
      [
        textField('number', 'Nomor Nota / Surat Jalan'),
        choiceField('scheme', 'Skema Transaksi', schemes),
        choiceField('store_id', 'Gudang Asal', stores),
        choiceField('customer_id', 'Pelanggan / Toko Retail', customers),
        dateField('sent_on', 'Tanggal Kirim'),
        const AdminField(
          'due_on',
          'Jatuh Tempo (YYYY-MM-DD, opsional)',
          kind: 'date',
          optional: true,
        ),
        choiceField('batch_id', 'Batch Produk (Stok Utuh)', batches),
        numberField('packs', 'Jumlah Dikirim (Pack)'),
        numberField('unit_price', 'Harga per Pack (Rp)'),
        const AdminField(
          'initial_paid_amount',
          'Pembayaran Awal (Rp, 0 untuk Titip Stok)',
          kind: 'integer',
          optional: true,
        ),
        choiceField(
          'payment_method',
          'Metode Pembayaran Awal',
          const {'cash': 'Tunai', 'bank_transfer': 'Transfer Bank'},
          optional: true,
        ),
        choiceField(
          'cash_account',
          'Dompet Kas / Bank',
          wallets,
          optional: true,
        ),
        const AdminField(
          'payment_reference',
          'Referensi Pembayaran (opsional)',
          optional: true,
        ),
        const AdminField('note', 'Catatan Pengiriman', optional: true),
      ],
      (r) => documentAck(
        r,
        scopeKey: 'organization_id',
        scope: widget.organization,
        version: 1,
      ),
      transform: (body) {
        final next = Map<String, dynamic>.from(body);
        final batchId = next.remove('batch_id');
        final packs = next.remove('packs');
        final unitPrice = next.remove('unit_price');
        next['lines'] = [
          {'batch_id': batchId, 'packs': packs, 'unit_price': unitPrice},
        ];
        next['initial_paid_amount'] ??= 0;
        return next;
      },
      contextText:
          'Pengiriman langsung memotong stok utuh gudang berdasarkan batch yang dipilih.',
    )) {
      reload();
    }
  }

  Future<void> _reconcile(Map<String, dynamic> tx) async {
    final activeLines = (tx['lines'] as List? ?? const [])
        .where((l) => ((l['remaining_packs'] as num?)?.toInt() ?? 0) > 0)
        .cast<Map<String, dynamic>>()
        .toList();
    if (activeLines.isEmpty) return;

    final fields = <AdminField>[
      dateField('reconciled_on', 'Tanggal Rekonsiliasi'),
      for (final line in activeLines) ...[
        numberField(
          'rem_${line['batch_id']}',
          '${line['name']} (${line['batch_code']}) — Sisa di Toko (maks ${line['remaining_packs']} pack)',
        ),
        numberField(
          'ret_${line['batch_id']}',
          '${line['name']} — Retur Fisik Ditarik (pack, boleh 0)',
        ),
      ],
      const AdminField(
        'collected_amount',
        'Uang Penjualan Ditarik Sekarang (Rp, boleh 0)',
        kind: 'integer',
        optional: true,
      ),
      choiceField(
        'method',
        'Metode Penarikan',
        const {'cash': 'Tunai', 'bank_transfer': 'Transfer Bank'},
        optional: true,
      ),
      choiceField('cash_account', 'Dompet Kas / Bank', wallets, optional: true),
      const AdminField(
        'reference',
        'Referensi Kwitansi / Transfer',
        optional: true,
      ),
      const AdminField('note', 'Catatan Kunjungan', optional: true),
    ];

    if (await openForm(
      context,
      widget.api,
      'Rekonsiliasi Sisa Stok · ${tx['customer_name']}',
      '$_base/transactions/${tx['id']}/reconcile',
      fields,
      (r) => documentAck(
        r,
        scopeKey: 'organization_id',
        scope: widget.organization,
        id: '${tx['id']}',
        version: ((tx['version'] as num?)?.toInt() ?? 1) + 1,
      ),
      fixed: {'version': tx['version']},
      transform: (body) {
        final next = Map<String, dynamic>.from(body);
        final lines = <Map<String, dynamic>>[];
        for (final line in activeLines) {
          final bid = '${line['batch_id']}';
          lines.add({
            'batch_id': bid,
            'remaining_packs': next.remove('rem_$bid') ?? 0,
            'returned_packs': next.remove('ret_$bid') ?? 0,
          });
        }
        next['lines'] = lines;
        next['collected_amount'] ??= 0;
        next['reconciled_on'] ??= _today();
        return next;
      },
      contextText:
          'Sistem otomatis menghitung pack terjual = awal - sisa - retur, lalu mengembalikan retur fisik ke karantina gudang.',
    )) {
      reload();
    }
  }

  Future<void> _recordPayment(Map<String, dynamic> tx) async {
    if (await openForm(
      context,
      widget.api,
      'Catat Pembayaran Piutang · ${tx['customer_name']}',
      '$_base/transactions/${tx['id']}/payments',
      [
        numberField(
          'amount',
          'Nominal Diterima (maks ${_rp(tx['outstanding_amount'])})',
        ),
        dateField('paid_on', 'Tanggal Bayar'),
        choiceField('method', 'Metode', const {
          'cash': 'Tunai',
          'bank_transfer': 'Transfer Bank',
        }),
        choiceField('cash_account', 'Dompet Kas / Bank', wallets),
        textField('reference', 'Referensi Bukti / Transfer'),
        const AdminField('note', 'Catatan', optional: true),
      ],
      (r) => documentAck(
        r,
        scopeKey: 'organization_id',
        scope: widget.organization,
        id: '${tx['id']}',
        version: ((tx['version'] as num?)?.toInt() ?? 1) + 1,
      ),
      fixed: {'version': tx['version']},
      contextText:
          'Nota ${tx['number']} · Sisa piutang saat ini ${_rp(tx['outstanding_amount'])}.',
    )) {
      reload();
    }
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(
      title: const Text('Retail Frozen & CRM'),
      actions: [
        IconButton(onPressed: reload, icon: const Icon(Icons.refresh)),
      ],
    ),
    body: FutureBuilder<Map<String, dynamic>>(
      future: future,
      builder: (context, snapshot) {
        if (snapshot.connectionState != ConnectionState.done) {
          return const Center(child: CircularProgressIndicator());
        }
        if (snapshot.hasError || !snapshot.hasData) {
          return Center(
            child: Padding(
              padding: const EdgeInsets.all(16),
              child: Column(
                mainAxisSize: MainAxisSize.min,
                children: [
                  Text('${snapshot.error}'),
                  const SizedBox(height: 12),
                  FilledButton(
                    onPressed: reload,
                    child: const Text('Muat ulang'),
                  ),
                ],
              ),
            ),
          );
        }

        final data = snapshot.data!;
        final summary = (data['summary'] as Map?) ?? const {};
        final customers = (data['customers'] as List? ?? const [])
            .cast<Map<String, dynamic>>();
        final txs = (data['transactions'] as List? ?? const [])
            .cast<Map<String, dynamic>>();

        return ListView(
          padding: const EdgeInsets.all(16),
          children: [
            Card(
              child: Padding(
                padding: const EdgeInsets.all(14),
                child: Wrap(
                  spacing: 16,
                  runSpacing: 8,
                  children: [
                    Text('Pelanggan: ${summary['customer_count'] ?? 0}'),
                    Text(
                      'Titip Stok Aktif: ${_rp(summary['active_consignment_value'])}',
                    ),
                    Text(
                      'Piutang: ${_rp(summary['total_outstanding'])}',
                      style: const TextStyle(fontWeight: FontWeight.bold),
                    ),
                    Text('Tertagih: ${_rp(summary['total_collected'])}'),
                  ],
                ),
              ),
            ),
            const SizedBox(height: 10),
            Wrap(
              spacing: 8,
              runSpacing: 8,
              children: [
                FilledButton(
                  onPressed: () => _createTransaction(data),
                  child: const Text('+ Kirim / Jual Retail'),
                ),
                OutlinedButton(
                  onPressed: _addCustomer,
                  child: const Text('+ Pelanggan CRM'),
                ),
              ],
            ),
            const SizedBox(height: 12),
            SegmentedButton<String>(
              segments: [
                ButtonSegment(
                  value: 'transactions',
                  label: Text('Transaksi (${txs.length})'),
                ),
                ButtonSegment(
                  value: 'customers',
                  label: Text('Pelanggan (${customers.length})'),
                ),
              ],
              selected: {tab},
              onSelectionChanged: (v) => setState(() => tab = v.first),
            ),
            const SizedBox(height: 12),
            if (tab == 'customers') ...[
              if (customers.isEmpty)
                const Padding(
                  padding: EdgeInsets.all(16),
                  child: Text('Belum ada pelanggan retail frozen.'),
                ),
              for (final c in customers)
                Card(
                  child: ListTile(
                    title: Text('${c['name']}'),
                    subtitle: Text(
                      '${schemes[c['default_scheme']] ?? c['default_scheme']} · ${c['phone'] ?? '-'}\n${c['address'] ?? '-'}',
                    ),
                    isThreeLine: true,
                  ),
                ),
            ] else ...[
              if (txs.isEmpty)
                const Padding(
                  padding: EdgeInsets.all(16),
                  child: Text('Belum ada transaksi retail frozen.'),
                ),
              for (final tx in txs)
                _transactionCard(tx),
            ],
          ],
        );
      },
    ),
  );

  Widget _transactionCard(Map<String, dynamic> tx) {
    final lines = (tx['lines'] as List? ?? const []);
    final remPacks = lines.fold<int>(
      0,
      (sum, l) => sum + ((l['remaining_packs'] as num?)?.toInt() ?? 0),
    );
    final soldPacks = lines.fold<int>(
      0,
      (sum, l) => sum + ((l['sold_packs'] as num?)?.toInt() ?? 0),
    );
    final outstanding = (tx['outstanding_amount'] as num?)?.toInt() ?? 0;

    return Card(
      child: Padding(
        padding: const EdgeInsets.all(14),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              '${tx['number']} · ${tx['customer_name']}',
              style: const TextStyle(fontWeight: FontWeight.bold),
            ),
            const SizedBox(height: 4),
            Text(
              '${schemes[tx['scheme']] ?? tx['scheme']} · Kirim ${tx['sent_on']} · Status ${tx['status']}',
            ),
            Text(
              'Terjual $soldPacks pack · Sisa di toko $remPacks pack · Nilai terjual ${_rp(tx['total_sold_value'])}',
            ),
            Text(
              'Masuk ${_rp(tx['total_paid_amount'])} · Sisa piutang ${_rp(outstanding)}',
            ),
            const SizedBox(height: 8),
            Wrap(
              spacing: 8,
              runSpacing: 8,
              children: [
                if (tx['scheme'] == 'consignment' && remPacks > 0)
                  FilledButton.tonal(
                    onPressed: () => _reconcile(tx),
                    child: const Text('Rekonsiliasi Sisa'),
                  ),
                if (outstanding > 0)
                  FilledButton(
                    onPressed: () => _recordPayment(tx),
                    child: const Text('Tarik / Bayar Piutang'),
                  ),
              ],
            ),
          ],
        ),
      ),
    );
  }
}
