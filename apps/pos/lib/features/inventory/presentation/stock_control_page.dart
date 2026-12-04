import 'package:flutter/material.dart';
import '../application/stock_control_controller.dart';
import '../data/stock_control_repository.dart';
import '../domain/stock_batch.dart';
import '../domain/stock_control.dart';
import 'stock_action_form.dart';
import '../../../design_system/molecules/stock_batch_card.dart';
import '../../../design_system/organisms/stock_count_card.dart';

class StockControlPage extends StatefulWidget {
  const StockControlPage({
    required this.repository,
    required this.storeId,
    super.key,
  });
  final StockControlRepository repository;
  final String storeId;
  @override
  State<StockControlPage> createState() => _StockControlPageState();
}

class _StockControlPageState extends State<StockControlPage> {
  late final StockControlController model;
  @override
  void initState() {
    super.initState();
    model = StockControlController(widget.repository, widget.storeId);
    model.load();
  }

  @override
  void dispose() {
    model.dispose();
    super.dispose();
  }

  Future<void> openQuickMenu() async {
    final canOpen = model.batches.any(
      (b) => b.condition == 'frozen' && b.usable >= b.packSize,
    );
    final canCook = model.batches.any(
      (b) => b.condition == 'frozen' && b.opened > 0,
    );
    final canReturn = model.batches.any((b) => b.ready > 0);
    final canRepack =
        model.context?.canRepack == true &&
        model.batches.any((b) => b.usable >= b.packSize || b.opened > 0);
    final chosen = await showModalBottomSheet<String>(
      context: context,
      isScrollControlled: true,
      builder: (ctx) => SafeArea(
        child: SingleChildScrollView(
          padding: const EdgeInsets.fromLTRB(16, 16, 16, 20),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Text(
                'Aksi Cepat Harian (Otomatis FEFO)',
                style: Theme.of(
                  ctx,
                ).textTheme.titleMedium?.copyWith(fontWeight: FontWeight.w700),
              ),
              const SizedBox(height: 4),
              Text(
                'Sistem otomatis memilih batch dengan tanggal kedaluwarsa terdekat.',
                style: Theme.of(ctx).textTheme.bodySmall,
              ),
              const SizedBox(height: 12),
              if (canOpen)
                ListTile(
                  key: const Key('quick-fefo-open'),
                  leading: const Icon(Icons.inventory_2_outlined),
                  title: const Text('Buka Kemasan Cepat (FEFO)'),
                  subtitle: const Text('Pindahkan kemasan segel ke stok dibuka'),
                  trailing: const Icon(Icons.chevron_right),
                  onTap: () => Navigator.pop(ctx, 'open'),
                ),
              if (canCook)
                ListTile(
                  key: const Key('quick-fefo-cook'),
                  leading: const Icon(Icons.local_fire_department),
                  title: const Text('Masak / Kukus / Goreng (FEFO)'),
                  subtitle: const Text(
                    'Catat dimsum kukus, sosis bakar/goreng, tahu tuna siap jual',
                  ),
                  trailing: const Icon(Icons.chevron_right),
                  onTap: () => Navigator.pop(ctx, 'cook'),
                ),
              if (canReturn)
                ListTile(
                  key: const Key('quick-fefo-return'),
                  leading: const Icon(Icons.undo),
                  title: const Text('Tutup Hari — Sisa Kukus (FEFO)'),
                  subtitle: const Text(
                    'Kembalikan sisa kukus ke chiller atau catat susut',
                  ),
                  trailing: const Icon(Icons.chevron_right),
                  onTap: () => Navigator.pop(ctx, 'return_cooked'),
                ),
              if (canRepack)
                ListTile(
                  key: const Key('quick-fefo-repack'),
                  leading: const Icon(Icons.compare_arrows),
                  title: const Text('Kemas Ulang / Repack (ED & HPP Terbawa)'),
                  subtitle: const Text(
                    'Pecah kemasan (misal isi 25 → isi 10 / ultah 16)',
                  ),
                  trailing: const Icon(Icons.chevron_right),
                  onTap: () => Navigator.pop(ctx, 'repack'),
                ),
              if (model.batches.any((b) => b.usable + b.opened + b.ready > 0))
                ListTile(
                  key: const Key('quick-fefo-release'),
                  leading: const Icon(Icons.card_giftcard_outlined),
                  title: const Text('Sample / Makan Staf / Prive'),
                  subtitle: const Text(
                    'Pisahkan tester promo, makan staf & prive dari susut (HPP dijurnal)',
                  ),
                  trailing: const Icon(Icons.chevron_right),
                  onTap: () => Navigator.pop(ctx, 'release'),
                ),
              ListTile(
                key: const Key('quick-fefo-utility'),
                leading: const Icon(Icons.local_gas_station_outlined),
                title: const Text('Catat Gas LPG / Minyak Goreng'),
                subtitle: const Text(
                  'Masuk Arus Kas & Jurnal Akuntansi booth secara otomatis',
                ),
                trailing: const Icon(Icons.chevron_right),
                onTap: () => Navigator.pop(ctx, 'utility'),
              ),
            ],
          ),
        ),
      ),
    );
    if (chosen == 'repack' && mounted) {
      await openRepackDialog();
    } else if (chosen == 'release' && mounted) {
      await openReleaseDialog();
    } else if (chosen == 'utility' && mounted) {
      await openUtilityDialog();
    } else if (chosen != null && mounted) {
      await quickAction(chosen);
    }
  }

  Future<void> openReleaseDialog() async {
    final result = await showDialog<Map<String, dynamic>>(
      context: context,
      builder: (_) => _ReleaseDialog(batches: model.batches),
    );
    if (result == null || !mounted) return;
    await model.releaseStock(
      source: result['source'] as StockBatch,
      kind: result['kind'] as String,
      bucket: result['bucket'] as String,
      quantityPieces: result['quantity'] as String,
      recipient: result['recipient'] as String,
      note: result['note'] as String,
    );
  }

  Future<void> openUtilityDialog() async {
    final result = await showDialog<Map<String, String>>(
      context: context,
      builder: (_) => const _UtilityDialog(),
    );
    if (result == null || !mounted) return;
    await model.recordUtility(
      kind: result['kind']!,
      quantity: result['quantity']!,
      unit: result['unit']!,
      amount: result['amount']!,
      cashAccount: result['cashAccount']!,
      note: result['note']!,
    );
  }

  Future<void> openRepackDialog() async {
    try {
      final products = await widget.repository.repackProducts(widget.storeId);
      if (!mounted) return;
      final result = await showDialog<Map<String, dynamic>>(
        context: context,
        builder: (_) =>
            _RepackDialog(batches: model.batches, products: products),
      );
      if (result == null || !mounted) return;
      await model.repack(
        source: result['source'] as StockBatch,
        sourceBucket: result['sourceBucket'] as String,
        sourceAmount: result['sourceAmount'] as String,
        targetProductId: result['targetProductId'] as String,
        targetPacks: result['targetPacks'] as String,
        wastePieces: result['wastePieces'] as String,
        packagingCost: result['packagingCost'] as String,
        note: result['note'] as String,
      );
    } catch (e) {
      if (!mounted) return;
      ScaffoldMessenger.of(
        context,
      ).showSnackBar(SnackBar(content: Text('Gagal memuat produk repack: $e')));
    }
  }

  Future<void> quickAction(String kind) async {
    final result = await showDialog<Map<String, dynamic>>(
      context: context,
      builder: (_) => _QuickFefoDialog(batches: model.batches, kind: kind),
    );
    if (result == null || !mounted) return;
    final batch = result['batch'] as StockBatch;
    model.select(batch);
    await model.process(
      kind: kind,
      quantity: result['quantity'] as String,
      output: (result['output'] as String?) ?? '',
      reason: result['reason'] as String,
      conditionStatus: (result['conditionStatus'] as String?) ?? 'chiller_ok',
    );
  }

  Future<void> review(StockCount count, String action) async {
    final note = await showDialog<String>(
      context: context,
      builder: (_) => _ReviewDialog(count: count, action: action),
    );
    if (note != null && mounted) {
      await model.review(count, action, note);
    }
  }

  @override
  Widget build(BuildContext context) => AnimatedBuilder(
    animation: model,
    builder: (context, _) => PopScope(
      canPop: !model.busy && model.pending == null,
      child: Scaffold(
        appBar: AppBar(
          title: const Text('Kontrol stok'),
          actions: [
            if (model.context?.active == true &&
                model.context?.canProcess == true &&
                model.batches.isNotEmpty)
              IconButton(
                key: const Key('stock-quick-fefo-card'),
                tooltip: 'Aksi Cepat FEFO',
                onPressed: model.canAct ? openQuickMenu : null,
                icon: const Icon(Icons.bolt),
              ),
            IconButton(
              tooltip: 'Muat ulang kontrol stok',
              onPressed: model.busy ? null : model.load,
              icon: const Icon(Icons.refresh),
            ),
          ],
        ),
        body: ListView(
          padding: const EdgeInsets.all(16),
          children: [
            if (model.busy) const LinearProgressIndicator(),
            const Text(
              'Alur: Utuh → Buka kemasan → Kukus (Siap jual). Buka/kukus hanya untuk batch beku; masa simpan siap jual mengikuti SOP.',
            ),
            if (model.context != null)
              Text(
                model.context!.name,
                style: Theme.of(context).textTheme.titleLarge,
              ),
            if (model.context?.active == false)
              const Text(
                'Toko nonaktif. Riwayat dapat dibaca, pencatatan dinonaktifkan.',
              ),
            if (model.error != null)
              Semantics(
                liveRegion: true,
                child: Text(
                  model.error!,
                  style: TextStyle(color: Theme.of(context).colorScheme.error),
                ),
              ),
            if (model.message != null)
              Semantics(liveRegion: true, child: Text(model.message!)),
            if (!model.fresh && !model.busy)
              const Text(
                'Snapshot belum tersedia/terbaru. Muat ulang sebelum tindakan berikutnya.',
              ),
            if (model.pending != null)
              Card(
                child: Padding(
                  padding: const EdgeInsets.all(16),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      const Text(
                        'Hasil operasi belum diketahui. Pertahankan halaman ini; retry memakai ID dan data yang sama. Jangan mencatat proses pengganti.',
                      ),
                      FilledButton(
                        onPressed: model.busy ? null : model.retry,
                        child: const Text('Ulangi operasi yang sama'),
                      ),
                    ],
                  ),
                ),
              ),
            if (model.selected != null && model.context?.active == true)
              StockActionForm(
                key: ValueKey(
                  '${model.selected!.id}:${model.selected!.revision}',
                ),
                model: model,
                batch: model.selected!,
              ),
            if (model.fresh && model.batches.isEmpty)
              const Text('Belum ada batch stok.'),
            if (model.context?.active == true)
              Text(
                'Pilih snapshot batch',
                style: Theme.of(context).textTheme.titleMedium,
              ),
            for (final b in model.batches)
              Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  StockBatchCard(
                    sku: b.sku,
                    name: b.name,
                    batch: b.code,
                    expiry: b.expiry,
                    packSize: b.packSize,
                    usable: b.usable,
                    quarantined: b.quarantined,
                    opened: b.opened,
                    ready: b.ready,
                    waste: b.waste,
                    revision: b.revision,
                  ),
                  if (model.context?.active == true)
                    OutlinedButton(
                      onPressed: model.canAct
                          ? () {
                              model.select(b);
                            }
                          : null,
                      child: Text('Pilih batch ${b.code}'),
                    ),
                ],
              ),
            Text(
              'Pengajuan opname dan susut',
              style: Theme.of(context).textTheme.titleLarge,
            ),
            const Text(
              'Pengusul dan peninjau harus berbeda. Susut memakai jumlah fisik tersisa; pengajuan belum mengubah saldo.',
            ),
            if (model.fresh && model.counts.isEmpty)
              const Text('Belum ada pengajuan hitung fisik.'),
            for (final c in model.counts)
              StockCountCard(
                batch: c.batch.code,
                purpose: c.purpose,
                bucket: c.bucket,
                status: c.status,
                reason: c.reason,
                expected: c.expected,
                counted: c.counted,
                difference: c.difference,
                revision: c.revision,
                stale: c.isStale,
                reviewNote: c.reviewNote,
                onApprove: model.canAct && c.canReview && !c.isStale
                    ? () => review(c, 'approve')
                    : null,
                onReject: model.canAct && c.canReview
                    ? () => review(c, 'reject')
                    : null,
                onCancel: model.canAct && c.canCancel
                    ? () => review(c, 'cancel')
                    : null,
              ),
            Text(
              'Riwayat pengolahan',
              style: Theme.of(context).textTheme.titleLarge,
            ),
            if (model.fresh && model.processes.isEmpty)
              const Text('Belum ada proses buka/kukus.'),
            for (final p in model.processes)
              Card(
                child: Padding(
                  padding: const EdgeInsets.all(16),
                  child: Text(
                    '${p.kind} · ${p.batchCode}\nInput ${p.input} · Hasil ${p.output} · Susut ${p.waste} biji\n${p.reason}',
                  ),
                ),
              ),
          ],
        ),
      ),
    ),
  );
}

class _ReviewDialog extends StatefulWidget {
  const _ReviewDialog({required this.count, required this.action});
  final StockCount count;
  final String action;
  @override
  State<_ReviewDialog> createState() => _ReviewDialogState();
}

class _ReviewDialogState extends State<_ReviewDialog> {
  final note = TextEditingController();
  @override
  void dispose() {
    note.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final c = widget.count;
    final label = switch (widget.action) {
      'approve' => 'Setujui penyesuaian',
      'reject' => 'Tolak pengajuan',
      _ => 'Batalkan pengajuan sendiri',
    };
    return AlertDialog(
      title: Text(label),
      content: SingleChildScrollView(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Text(
              '${c.batch.code} · ${c.purpose} · ${c.bucket}\nSistem ${c.expected} → Fisik ${c.counted} biji · Selisih ${c.difference}\nSnapshot ${c.revision} · Versi ${c.version}',
            ),
            TextField(
              key: const Key('stock-review-note'),
              controller: note,
              maxLength: 2000,
              decoration: const InputDecoration(
                labelText: 'Catatan review wajib',
              ),
            ),
          ],
        ),
      ),
      actions: [
        TextButton(
          onPressed: () => Navigator.pop(context),
          child: const Text('Kembali'),
        ),
        FilledButton(
          onPressed: () => Navigator.pop(context, note.text),
          child: const Text('Konfirmasi review'),
        ),
      ],
    );
  }
}

class _QuickFefoDialog extends StatefulWidget {
  const _QuickFefoDialog({required this.batches, required this.kind});
  final List<StockBatch> batches;
  final String kind;
  @override
  State<_QuickFefoDialog> createState() => _QuickFefoDialogState();
}

class _QuickFefoDialogState extends State<_QuickFefoDialog> {
  final quantity = TextEditingController();
  final output = TextEditingController();
  late final TextEditingController reason;
  String? productSku;
  String conditionStatus = 'chiller_ok';
  String? error;

  List<StockBatch> get _eligibleBatches =>
      widget.batches.where((b) {
        return switch (widget.kind) {
          'open' => b.condition == 'frozen' && b.usable >= b.packSize,
          'cook' => b.condition == 'frozen' && b.opened > 0,
          'return_cooked' => b.ready > 0,
          _ => false,
        };
      }).toList()..sort(
        (a, b) => '${a.expiry}|${a.id}'.compareTo('${b.expiry}|${b.id}'),
      );

  Map<String, String> get _products {
    final map = <String, String>{};
    for (final b in _eligibleBatches) {
      map.putIfAbsent(b.sku, () => '${b.name} (${b.sku})');
    }
    return map;
  }

  @override
  void initState() {
    super.initState();
    final prods = _products;
    productSku = prods.isNotEmpty ? prods.keys.first : null;
    reason = TextEditingController(
      text: switch (widget.kind) {
        'open' => 'Buka kemasan harian',
        'cook' => 'Kukus harian booth',
        _ => 'Sisa kukus tutup hari booth',
      },
    );
  }

  @override
  void dispose() {
    quantity.dispose();
    output.dispose();
    reason.dispose();
    super.dispose();
  }

  void _confirm() {
    final sku = productSku;
    if (sku == null) return;
    final qty = int.tryParse(quantity.text.trim());
    if (qty == null || (widget.kind == 'return_cooked' ? qty < 0 : qty <= 0)) {
      setState(() => error = 'Masukkan angka jumlah yang valid.');
      return;
    }
    final outText = output.text.trim();
    final outVal = widget.kind == 'cook'
        ? (outText.isEmpty ? qty : int.tryParse(outText))
        : (widget.kind == 'return_cooked'
              ? (outText.isEmpty ? 0 : int.tryParse(outText))
              : 0);
    if (outVal == null || outVal < 0) {
      setState(() => error = 'Masukkan angka hasil/susut yang valid.');
      return;
    }
    if (widget.kind == 'return_cooked' && qty + outVal <= 0) {
      setState(
        () => error = 'Minimal 1 biji dikembalikan ke chiller atau disusutkan.',
      );
      return;
    }
    final candidates = _eligibleBatches.where((b) {
      if (b.sku != sku) return false;
      return switch (widget.kind) {
        'open' => b.usable >= qty * b.packSize,
        'cook' => b.opened >= qty,
        'return_cooked' => b.ready >= qty + outVal,
        _ => false,
      };
    }).toList();
    if (candidates.isEmpty) {
      setState(
        () => error =
            'Stok pada satu batch tidak mencukupi. Kurangi jumlah atau pilih batch manual.',
      );
      return;
    }
    final batch = candidates.first;
    Navigator.pop(context, {
      'batch': batch,
      'quantity': '$qty',
      'output': '$outVal',
      'conditionStatus': conditionStatus,
      'reason': reason.text.trim().isEmpty
          ? 'Operasional harian booth'
          : reason.text.trim(),
    });
  }

  @override
  Widget build(BuildContext context) {
    final prods = _products;
    final title = switch (widget.kind) {
      'open' => 'Buka Kemasan Cepat (FEFO)',
      'cook' => 'Kukus Cepat (FEFO)',
      _ => 'Tutup Hari — Sisa Kukus (FEFO)',
    };
    return AlertDialog(
      title: Text(title),
      content: SingleChildScrollView(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            if (error != null)
              Padding(
                padding: const EdgeInsets.only(bottom: 8),
                child: Text(
                  error!,
                  style: TextStyle(color: Theme.of(context).colorScheme.error),
                ),
              ),
            DropdownButtonFormField<String>(
              key: const Key('quick-fefo-product'),
              isExpanded: true,
              initialValue: productSku,
              decoration: const InputDecoration(labelText: 'Pilih Produk'),
              items: [
                for (final e in prods.entries)
                  DropdownMenuItem(
                    value: e.key,
                    child: Text(e.value, overflow: TextOverflow.ellipsis),
                  ),
              ],
              onChanged: (v) => setState(() => productSku = v),
            ),
            const SizedBox(height: 10),
            if (widget.kind == 'return_cooked') ...[
              DropdownButtonFormField<String>(
                key: const Key('quick-fefo-condition'),
                isExpanded: true,
                initialValue: conditionStatus,
                decoration: const InputDecoration(
                  labelText: 'Kondisi sisa kukus',
                ),
                items: const [
                  DropdownMenuItem(
                    value: 'chiller_ok',
                    child: Text(
                      'Layak simpan chiller (prioritas besok)',
                      overflow: TextOverflow.ellipsis,
                    ),
                  ),
                  DropdownMenuItem(
                    value: 'damaged_waste',
                    child: Text(
                      'Tidak layak / rusak / basi (susut)',
                      overflow: TextOverflow.ellipsis,
                    ),
                  ),
                  DropdownMenuItem(
                    value: 'mixed',
                    child: Text(
                      'Sebagian chiller & sebagian susut',
                      overflow: TextOverflow.ellipsis,
                    ),
                  ),
                ],
                onChanged: (v) => setState(() => conditionStatus = v!),
              ),
              const SizedBox(height: 10),
            ],
            TextField(
              key: const Key('quick-fefo-qty'),
              controller: quantity,
              keyboardType: TextInputType.number,
              decoration: InputDecoration(
                labelText: switch (widget.kind) {
                  'open' => 'Jumlah kemasan dibuka (pack)',
                  'cook' => 'Jumlah biji dikukus',
                  _ => 'Kembali ke chiller (biji, boleh 0)',
                },
              ),
            ),
            if (widget.kind == 'cook' || widget.kind == 'return_cooked') ...[
              const SizedBox(height: 10),
              TextField(
                key: const Key('quick-fefo-output'),
                controller: output,
                keyboardType: TextInputType.number,
                decoration: InputDecoration(
                  labelText: widget.kind == 'cook'
                      ? 'Hasil layak jual (kosong = sama input)'
                      : 'Rusak / susut (biji, boleh 0)',
                ),
              ),
            ],
            const SizedBox(height: 10),
            TextField(
              key: const Key('quick-fefo-reason'),
              controller: reason,
              decoration: const InputDecoration(labelText: 'Catatan'),
            ),
          ],
        ),
      ),
      actions: [
        TextButton(
          onPressed: () => Navigator.pop(context),
          child: const Text('Batal'),
        ),
        FilledButton(
          key: const Key('quick-fefo-submit'),
          onPressed: _confirm,
          child: const Text('Simpan Sekarang'),
        ),
      ],
    );
  }
}

class _RepackDialog extends StatefulWidget {
  const _RepackDialog({required this.batches, required this.products});
  final List<StockBatch> batches;
  final List<Map<String, dynamic>> products;
  @override
  State<_RepackDialog> createState() => _RepackDialogState();
}

class _RepackDialogState extends State<_RepackDialog> {
  final sourceAmount = TextEditingController(text: '1');
  final targetPacks = TextEditingController(text: '1');
  final wastePieces = TextEditingController(text: '0');
  final packagingCost = TextEditingController(text: '0');
  final note = TextEditingController(text: 'Kemas ulang antar ukuran kemasan');
  StockBatch? source;
  String sourceBucket = 'usable';
  String? targetProductId;

  List<StockBatch> get _eligible =>
      widget.batches.where((b) => b.usable >= b.packSize || b.opened > 0).toList()
        ..sort((a, b) => '${a.expiry}|${a.id}'.compareTo('${b.expiry}|${b.id}'));

  List<Map<String, dynamic>> get _targets {
    final s = source;
    if (s == null) return const [];
    return widget.products
        .where((p) => p['sku'] != s.sku && p['condition'] == s.condition)
        .toList();
  }

  @override
  void initState() {
    super.initState();
    final list = _eligible;
    if (list.isNotEmpty) {
      source = list.first;
      sourceBucket = source!.usable >= source!.packSize ? 'usable' : 'opened';
      final t = _targets;
      if (t.isNotEmpty) targetProductId = '${t.first['id']}';
    }
  }

  @override
  void dispose() {
    sourceAmount.dispose();
    targetPacks.dispose();
    wastePieces.dispose();
    packagingCost.dispose();
    note.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final list = _eligible;
    final targets = _targets;
    return AlertDialog(
      title: const Text('Kemas Ulang (Repack)'),
      content: SingleChildScrollView(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            DropdownButtonFormField<StockBatch>(
              key: const Key('repack-source-batch'),
              isExpanded: true,
              initialValue: source,
              decoration: const InputDecoration(labelText: 'Batch Asal (FEFO)'),
              items: [
                for (final b in list)
                  DropdownMenuItem(
                    value: b,
                    child: Text(
                      '${b.name} · ${b.code} (ED ${b.expiry})',
                      overflow: TextOverflow.ellipsis,
                    ),
                  ),
              ],
              onChanged: (v) => setState(() {
                source = v;
                final nextTargets = _targets;
                targetProductId = nextTargets.isNotEmpty
                    ? '${nextTargets.first['id']}'
                    : null;
              }),
            ),
            const SizedBox(height: 8),
            DropdownButtonFormField<String>(
              key: const Key('repack-source-bucket'),
              isExpanded: true,
              initialValue: sourceBucket,
              decoration: const InputDecoration(labelText: 'Ambil dari'),
              items: const [
                DropdownMenuItem(
                  value: 'usable',
                  child: Text('Kemasan Segel (Pack)'),
                ),
                DropdownMenuItem(
                  value: 'opened',
                  child: Text('Stok Terbuka (Biji)'),
                ),
              ],
              onChanged: (v) => setState(() => sourceBucket = v!),
            ),
            const SizedBox(height: 8),
            TextField(
              key: const Key('repack-source-amount'),
              controller: sourceAmount,
              keyboardType: TextInputType.number,
              decoration: InputDecoration(
                labelText: sourceBucket == 'usable'
                    ? 'Jumlah Kemasan Dibongkar (Pack)'
                    : 'Jumlah Biji Dibongkar',
              ),
            ),
            const SizedBox(height: 8),
            DropdownButtonFormField<String>(
              key: const Key('repack-target-product'),
              isExpanded: true,
              initialValue: targetProductId,
              decoration: const InputDecoration(labelText: 'Kemasan Tujuan'),
              items: [
                for (final p in targets)
                  DropdownMenuItem(
                    value: '${p['id']}',
                    child: Text(
                      '${p['name']} (isi ${p['pack_size']} biji)',
                      overflow: TextOverflow.ellipsis,
                    ),
                  ),
              ],
              onChanged: (v) => setState(() => targetProductId = v),
            ),
            const SizedBox(height: 8),
            TextField(
              key: const Key('repack-target-packs'),
              controller: targetPacks,
              keyboardType: TextInputType.number,
              decoration: const InputDecoration(
                labelText: 'Jumlah Kemasan Hasil (Pack)',
              ),
            ),
            const SizedBox(height: 8),
            TextField(
              key: const Key('repack-waste'),
              controller: wastePieces,
              keyboardType: TextInputType.number,
              decoration: const InputDecoration(
                labelText: 'Rusak / Susut (biji)',
              ),
            ),
            const SizedBox(height: 8),
            TextField(
              key: const Key('repack-packaging-cost'),
              controller: packagingCost,
              keyboardType: TextInputType.number,
              decoration: const InputDecoration(
                labelText: 'Biaya Kemasan Baru (Rp)',
              ),
            ),
            const SizedBox(height: 8),
            TextField(
              key: const Key('repack-note'),
              controller: note,
              decoration: const InputDecoration(labelText: 'Catatan'),
            ),
          ],
        ),
      ),
      actions: [
        TextButton(
          onPressed: () => Navigator.pop(context),
          child: const Text('Batal'),
        ),
        FilledButton(
          key: const Key('repack-submit'),
          onPressed: source != null && targetProductId != null
              ? () => Navigator.pop(context, {
                  'source': source!,
                  'sourceBucket': sourceBucket,
                  'sourceAmount': sourceAmount.text,
                  'targetProductId': targetProductId!,
                  'targetPacks': targetPacks.text,
                  'wastePieces': wastePieces.text,
                  'packagingCost': packagingCost.text,
                  'note': note.text,
                })
              : null,
          child: const Text('Simpan Kemas Ulang'),
        ),
      ],
    );
  }
}

class _ReleaseDialog extends StatefulWidget {
  const _ReleaseDialog({required this.batches});
  final List<StockBatch> batches;
  @override
  State<_ReleaseDialog> createState() => _ReleaseDialogState();
}

class _ReleaseDialogState extends State<_ReleaseDialog> {
  StockBatch? source;
  String kind = 'sample_promo';
  String bucket = 'ready';
  final qty = TextEditingController(text: '1');
  final recipient = TextEditingController();
  final note = TextEditingController(text: 'Pengeluaran non-penjualan');

  List<StockBatch> get _eligible =>
      widget.batches.where((b) => b.usable + b.opened + b.ready > 0).toList();

  @override
  void initState() {
    super.initState();
    final list = _eligible;
    if (list.isNotEmpty) {
      source = list.first;
      if (source!.ready > 0) {
        bucket = 'ready';
      } else if (source!.opened > 0) {
        bucket = 'opened';
      } else {
        bucket = 'usable';
      }
    }
  }

  @override
  void dispose() {
    qty.dispose();
    recipient.dispose();
    note.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final list = _eligible;
    return AlertDialog(
      title: const Text('Sample / Makan Staf / Prive'),
      content: SingleChildScrollView(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            DropdownButtonFormField<StockBatch>(
              key: const Key('release-batch'),
              isExpanded: true,
              initialValue: source,
              decoration: const InputDecoration(labelText: 'Batch Stok'),
              items: [
                for (final b in list)
                  DropdownMenuItem(
                    value: b,
                    child: Text(
                      '${b.name} · ${b.code}',
                      overflow: TextOverflow.ellipsis,
                    ),
                  ),
              ],
              onChanged: (v) => setState(() => source = v),
            ),
            const SizedBox(height: 8),
            DropdownButtonFormField<String>(
              key: const Key('release-kind'),
              isExpanded: true,
              initialValue: kind,
              decoration: const InputDecoration(labelText: 'Kategori'),
              items: const [
                DropdownMenuItem(
                  value: 'sample_promo',
                  child: Text('Sample / Tester Promo'),
                ),
                DropdownMenuItem(
                  value: 'staff_meal',
                  child: Text('Makan Staf / Karyawan'),
                ),
                DropdownMenuItem(
                  value: 'owner_draw',
                  child: Text('Prive / Pengambilan Owner'),
                ),
              ],
              onChanged: (v) => setState(() => kind = v!),
            ),
            const SizedBox(height: 8),
            DropdownButtonFormField<String>(
              key: const Key('release-bucket'),
              isExpanded: true,
              initialValue: bucket,
              decoration: const InputDecoration(labelText: 'Ambil dari'),
              items: const [
                DropdownMenuItem(value: 'ready', child: Text('Siap Jual')),
                DropdownMenuItem(value: 'opened', child: Text('Terbuka')),
                DropdownMenuItem(value: 'usable', child: Text('Utuh / Segel')),
              ],
              onChanged: (v) => setState(() => bucket = v!),
            ),
            const SizedBox(height: 8),
            TextField(
              key: const Key('release-qty'),
              controller: qty,
              keyboardType: TextInputType.number,
              decoration: const InputDecoration(labelText: 'Jumlah (biji)'),
            ),
            const SizedBox(height: 8),
            TextField(
              key: const Key('release-recipient'),
              controller: recipient,
              decoration: const InputDecoration(labelText: 'Penerima (opsional)'),
            ),
            const SizedBox(height: 8),
            TextField(
              key: const Key('release-note'),
              controller: note,
              decoration: const InputDecoration(labelText: 'Catatan'),
            ),
          ],
        ),
      ),
      actions: [
        TextButton(
          onPressed: () => Navigator.pop(context),
          child: const Text('Batal'),
        ),
        FilledButton(
          key: const Key('release-submit'),
          onPressed: source == null
              ? null
              : () => Navigator.pop(context, {
                  'source': source!,
                  'kind': kind,
                  'bucket': bucket,
                  'quantity': qty.text,
                  'recipient': recipient.text,
                  'note': note.text,
                }),
          child: const Text('Simpan'),
        ),
      ],
    );
  }
}

class _UtilityDialog extends StatefulWidget {
  const _UtilityDialog();
  @override
  State<_UtilityDialog> createState() => _UtilityDialogState();
}

class _UtilityDialogState extends State<_UtilityDialog> {
  String kind = 'lpg';
  String cashAccount = 'kas_kecil';
  final quantity = TextEditingController(text: '1');
  final unit = TextEditingController(text: 'tabung');
  final amount = TextEditingController();
  final note = TextEditingController(text: 'Ganti gas LPG booth');

  @override
  void dispose() {
    quantity.dispose();
    unit.dispose();
    amount.dispose();
    note.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => AlertDialog(
    title: const Text('Catat Gas LPG / Minyak Goreng'),
    content: SingleChildScrollView(
      child: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          DropdownButtonFormField<String>(
            key: const Key('utility-kind'),
            isExpanded: true,
            initialValue: kind,
            decoration: const InputDecoration(labelText: 'Jenis Utilitas'),
            items: const [
              DropdownMenuItem(value: 'lpg', child: Text('Gas LPG')),
              DropdownMenuItem(
                value: 'cooking_oil',
                child: Text('Minyak Goreng'),
              ),
              DropdownMenuItem(value: 'other', child: Text('Lainnya')),
            ],
            onChanged: (v) => setState(() => kind = v!),
          ),
          const SizedBox(height: 8),
          TextField(
            key: const Key('utility-qty'),
            controller: quantity,
            keyboardType: TextInputType.number,
            decoration: const InputDecoration(labelText: 'Jumlah'),
          ),
          const SizedBox(height: 8),
          TextField(
            key: const Key('utility-unit'),
            controller: unit,
            decoration: const InputDecoration(labelText: 'Satuan'),
          ),
          const SizedBox(height: 8),
          TextField(
            key: const Key('utility-amount'),
            controller: amount,
            keyboardType: TextInputType.number,
            decoration: const InputDecoration(labelText: 'Total Biaya (Rp)'),
          ),
          const SizedBox(height: 8),
          DropdownButtonFormField<String>(
            key: const Key('utility-cash'),
            isExpanded: true,
            initialValue: cashAccount,
            decoration: const InputDecoration(labelText: 'Sumber Kas'),
            items: const [
              DropdownMenuItem(value: 'kas_kecil', child: Text('Kas Kecil')),
              DropdownMenuItem(value: 'kas_besar', child: Text('Kas Besar')),
              DropdownMenuItem(value: 'bank', child: Text('Bank')),
            ],
            onChanged: (v) => setState(() => cashAccount = v!),
          ),
          const SizedBox(height: 8),
          TextField(
            key: const Key('utility-note'),
            controller: note,
            decoration: const InputDecoration(labelText: 'Catatan'),
          ),
        ],
      ),
    ),
    actions: [
      TextButton(
        onPressed: () => Navigator.pop(context),
        child: const Text('Batal'),
      ),
      FilledButton(
        key: const Key('utility-submit'),
        onPressed: () => Navigator.pop(context, {
          'kind': kind,
          'quantity': quantity.text,
          'unit': unit.text,
          'amount': amount.text,
          'cashAccount': cashAccount,
          'note': note.text,
        }),
        child: const Text('Simpan'),
      ),
    ],
  );
}
