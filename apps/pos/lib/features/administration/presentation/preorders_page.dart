import 'package:flutter/material.dart';
import 'package:uuid/uuid.dart';
import '../../../core/network/api_client.dart';
import 'admin_form.dart';
import 'admin_widgets.dart';

class PreordersPage extends StatefulWidget {
  const PreordersPage({
    required this.api,
    required this.organization,
    super.key,
  });
  final ApiClient api;
  final String organization;

  @override
  State<PreordersPage> createState() => _PreordersPageState();
}

class _PreordersPageState extends State<PreordersPage> {
  late Future<Map<String, dynamic>> future;
  String tab = 'preorders';

  @override
  void initState() {
    super.initState();
    reload();
  }

  void reload() {
    setState(() {
      future = _load();
    });
  }

  Future<Map<String, dynamic>> _load() async {
    final preorders = await widget.api.request(
      'GET',
      'organizations/${widget.organization}/preorders',
    );
    List expiring = const [];
    try {
      final exp = await widget.api.request(
        'GET',
        'organizations/${widget.organization}/inventory/expiring-soon?days=7',
      );
      if (exp['data'] is List) expiring = exp['data'] as List;
    } catch (_) {}
    List transfers = const [];
    try {
      final tr = await widget.api.request(
        'GET',
        'organizations/${widget.organization}/inventory/transfers',
      );
      if (tr['data'] is List) transfers = tr['data'] as List;
    } catch (_) {}
    return {
      'preorders': (preorders['data'] is List)
          ? preorders['data'] as List
          : const [],
      'expiring': expiring,
      'transfers': transfers,
    };
  }

  String _rp(Object? value) {
    final n = value is int ? value : int.tryParse('$value') ?? 0;
    final s = n.abs().toString();
    final buf = StringBuffer();
    for (var i = 0; i < s.length; i++) {
      if (i > 0 && (s.length - i) % 3 == 0) buf.write('.');
      buf.write(s[i]);
    }
    return '${n < 0 ? '-Rp ' : 'Rp '}$buf';
  }

  Future<void> _createPreorder() async {
    if (await openForm(
      context,
      widget.api,
      'Buat Pre-Order / PO Acara',
      'organizations/${widget.organization}/preorders',
      [
        textField('customer_name', 'Nama Pemesan / Acara'),
        const AdminField('customer_phone', 'No. WhatsApp / HP', optional: true),
        textField('pickup_at', 'Jadwal Ambil (YYYY-MM-DD HH:MM)'),
        textField('item_name', 'Nama Paket / Menu Pesanan'),
        numberField('item_qty', 'Jumlah (Box / Pack)'),
        numberField('item_price', 'Harga Satuan (Rp)'),
        const AdminField(
          'dp_amount',
          'Nominal DP Awal (Rp, isi 0 jika belum DP)',
          kind: 'integer',
          optional: true,
        ),
        choiceField('payment_method', 'Metode DP', const {
          'cash': 'Tunai',
          'bank_transfer': 'Transfer Bank',
          'qris': 'QRIS',
        }),
        choiceField('cash_account', 'Masuk ke Kas', const {
          'kas_besar': 'Kas Besar',
          'kas_kecil': 'Kas Kecil',
          'bank': 'Rekening Bank',
        }),
        const AdminField('note', 'Catatan Pesanan', optional: true),
      ],
      (r) => r['data'] is Map && r['data']['id'] is String,
      transform: (raw) => {
        'customer_name': raw['customer_name'],
        if (raw['customer_phone'] != null &&
            '${raw['customer_phone']}'.trim().isNotEmpty)
          'customer_phone': '${raw['customer_phone']}'.trim(),
        'pickup_at': raw['pickup_at'],
        'items': [
          {
            'name': raw['item_name'],
            'qty': raw['item_qty'],
            'unit_price': raw['item_price'],
          },
        ],
        'dp_amount': raw['dp_amount'] ?? 0,
        'payment_method': raw['payment_method'] ?? 'cash',
        'cash_account': raw['cash_account'] ?? 'kas_besar',
        if (raw['note'] != null && '${raw['note']}'.trim().isNotEmpty)
          'note': '${raw['note']}'.trim(),
      },
      contextText:
          'DP langsung dicatat sebagai Kewajiban DP Pelanggan di Arus Kas & Jurnal Akuntansi.',
    )) {
      reload();
    }
  }

  Future<void> _payPreorder(Map<String, dynamic> po) async {
    if (await openForm(
      context,
      widget.api,
      'Bayar / Lunasi PO ${po['number'] ?? ''}',
      'preorders/${po['id']}/payments',
      [
        numberField('amount', 'Nominal Pembayaran (Rp)'),
        choiceField('payment_method', 'Metode', const {
          'cash': 'Tunai',
          'bank_transfer': 'Transfer Bank',
          'qris': 'QRIS',
        }),
        choiceField('cash_account', 'Masuk ke Kas', const {
          'kas_besar': 'Kas Besar',
          'kas_kecil': 'Kas Kecil',
          'bank': 'Rekening Bank',
        }),
        const AdminField('reference', 'Referensi Bukti (opsional)', optional: true),
      ],
      (r) => r['data'] is Map && r['data']['id'] == po['id'],
      fixed: {'version': po['version'] ?? 1},
      contextText:
          'Pemesan: ${po['customer_name']} · Sisa tagihan: ${_rp(po['remaining_amount'])}',
    )) {
      reload();
    }
  }

  Future<void> _markCompleted(Map<String, dynamic> po) async {
    try {
      await widget.api.request('POST', 'preorders/${po['id']}/status', {
        'operation_id': const Uuid().v4(),
        'version': po['version'] ?? 1,
        'status': 'completed',
      });
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(
          content: Text('Pre-Order ditandai selesai & pendapatan diakui.'),
        ),
      );
      reload();
    } catch (e) {
      if (!mounted) return;
      ScaffoldMessenger.of(
        context,
      ).showSnackBar(SnackBar(content: Text('Gagal menyelesaikan PO: $e')));
    }
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(
      title: const Text('Pre-Order, Transfer & Alert ED'),
      actions: [
        IconButton(
          key: const Key('preorders-add-btn'),
          tooltip: 'Buat Pre-Order Baru',
          onPressed: _createPreorder,
          icon: const Icon(Icons.add),
        ),
        IconButton(
          tooltip: 'Muat ulang',
          onPressed: reload,
          icon: const Icon(Icons.refresh),
        ),
      ],
    ),
    body: FutureBuilder<Map<String, dynamic>>(
      future: future,
      builder: (context, snap) {
        if (snap.connectionState != ConnectionState.done) {
          return const LinearProgressIndicator();
        }
        if (snap.hasError) {
          return Center(child: Text('${snap.error}'));
        }
        final data = snap.data!;
        final preorders = data['preorders'] as List;
        final expiring = data['expiring'] as List;
        final transfers = data['transfers'] as List;
        return ListView(
          padding: const EdgeInsets.all(16),
          children: [
            SegmentedButton<String>(
              segments: [
                ButtonSegment(
                  value: 'preorders',
                  label: Text('Pre-Order (${preorders.length})'),
                ),
                ButtonSegment(
                  value: 'expiring',
                  label: Text('ED ≤7 Hari (${expiring.length})'),
                ),
                ButtonSegment(
                  value: 'transfers',
                  label: Text('Transfer (${transfers.length})'),
                ),
              ],
              selected: {tab},
              onSelectionChanged: (v) => setState(() => tab = v.first),
            ),
            const SizedBox(height: 12),
            if (tab == 'preorders') ...[
              if (preorders.isEmpty)
                const Text('Belum ada Pre-Order / PO Acara.'),
              for (final raw in preorders)
                if (raw is Map)
                  Card(
                    margin: const EdgeInsets.only(bottom: 10),
                    child: Padding(
                      padding: const EdgeInsets.all(12),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(
                            '${raw['number'] ?? '-'} · ${raw['customer_name'] ?? '-'}',
                            style: const TextStyle(fontWeight: FontWeight.w700),
                          ),
                          const SizedBox(height: 4),
                          Text(
                            'Ambil: ${raw['pickup_at'] ?? '-'} · Status: ${raw['status'] ?? '-'}',
                          ),
                          Text(
                            'Total: ${_rp(raw['total_amount'])} · Terbayar: ${_rp(raw['paid_amount'])} · Sisa: ${_rp(raw['remaining_amount'])}',
                          ),
                          const SizedBox(height: 8),
                          Wrap(
                            spacing: 8,
                            children: [
                              if ((raw['remaining_amount'] ?? 0) > 0 &&
                                  raw['status'] != 'cancelled')
                                FilledButton.tonal(
                                  onPressed: () => _payPreorder(
                                    Map<String, dynamic>.from(raw),
                                  ),
                                  child: const Text('Terima DP / Pelunasan'),
                                ),
                              if ((raw['remaining_amount'] ?? 0) == 0 &&
                                  raw['status'] != 'completed' &&
                                  raw['status'] != 'cancelled')
                                FilledButton(
                                  onPressed: () => _markCompleted(
                                    Map<String, dynamic>.from(raw),
                                  ),
                                  child: const Text('Tandai Selesai'),
                                ),
                            ],
                          ),
                        ],
                      ),
                    ),
                  ),
            ] else if (tab == 'expiring') ...[
              if (expiring.isEmpty)
                const Text('Semua stok aman — tidak ada batch ED ≤7 hari.'),
              for (final raw in expiring)
                if (raw is Map)
                  Card(
                    margin: const EdgeInsets.only(bottom: 8),
                    child: ListTile(
                      leading: const Icon(Icons.warning_amber_rounded),
                      title: Text(
                        '${raw['product_name'] ?? '-'} · ${raw['batch_code'] ?? '-'}',
                      ),
                      subtitle: Text(
                        '${raw['store_name'] ?? '-'} · ED ${raw['expires_on'] ?? '-'} (${raw['days_left'] ?? 0} hari) · ${raw['total_pieces'] ?? 0} biji',
                      ),
                    ),
                  ),
            ] else ...[
              if (transfers.isEmpty)
                const Text('Belum ada riwayat transfer stok antar booth.'),
              for (final raw in transfers)
                if (raw is Map)
                  Card(
                    margin: const EdgeInsets.only(bottom: 8),
                    child: ListTile(
                      leading: const Icon(Icons.compare_arrows),
                      title: Text(
                        '${raw['number'] ?? '-'} · ${raw['quantity_pieces'] ?? 0} biji',
                      ),
                      subtitle: Text(
                        'Status: ${raw['status'] ?? '-'} · HPP: ${_rp(raw['transferred_cost_idr'])}',
                      ),
                    ),
                  ),
            ],
          ],
        );
      },
    ),
  );
}
