import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:testyco_pos/core/modules/feature_module.dart';
import 'package:testyco_pos/core/network/api_client.dart';
import 'package:testyco_pos/design_system/templates/responsive_shell.dart';
import 'package:testyco_pos/features/administration/presentation/preorders_page.dart';
import 'package:testyco_pos/features/inventory/data/stock_control_repository.dart';
import 'package:testyco_pos/features/inventory/presentation/stock_control_page.dart';
import 'package:testyco_pos/features/manufacturing/data/erp_repository.dart';
import 'package:testyco_pos/features/manufacturing/presentation/erp_page.dart';

class _StubModule implements FeatureModule {
  const _StubModule(this.id, this.label, this.icon);
  @override
  final String id;
  @override
  final String label;
  @override
  final IconData icon;
  @override
  Widget buildPage() => Center(child: Text('Halaman $label'));
}

class _FlowApi extends ApiClient {
  _FlowApi(this.handler) : super(baseUrl: Uri.parse('http://api.test'));
  final Future<Map<String, dynamic>> Function(
    String method,
    String path,
    Map<String, dynamic>? body,
  ) handler;

  @override
  Future<Map<String, dynamic>> request(
    String method,
    String path, [
    Map<String, dynamic>? body,
  ]) => handler(method, path, body);
}

void main() {
  expiryLabelTests();
  for (final width in [390.0, 1200.0]) {
    testWidgets('QuickHomePage opens from shell and switches module at $width', (
      tester,
    ) async {
      tester.view.physicalSize = Size(width, 900);
      tester.view.devicePixelRatio = 1;
      addTearDown(tester.view.resetPhysicalSize);

      await tester.pumpWidget(
        MaterialApp(
          home: ResponsiveShell(
            title: 'Booth Alun-Alun',
            registry: ModuleRegistry(const [
              _StubModule('sales', 'POS', Icons.point_of_sale),
              _StubModule('inventory', 'Stok', Icons.inventory_2),
              _StubModule('administration', 'Administrasi', Icons.business),
            ]),
          ),
        ),
      );
      await tester.pumpAndSettle();
      expect(find.text('Halaman POS'), findsOneWidget);

      await tester.tap(find.byTooltip('Beranda Tugas Cepat'));
      await tester.pumpAndSettle();
      expect(find.text('Alur Kerja Harian TestyCo'), findsOneWidget);
      expect(find.text('Kukus & Stok Booth'), findsOneWidget);

      await tester.tap(find.text('Kukus & Stok Booth'));
      await tester.pumpAndSettle();
      expect(find.text('Halaman Stok'), findsOneWidget);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets(
    'StockControlPage Auto-FEFO picks earliest expiring batch automatically',
    (tester) async {
      tester.view.physicalSize = const Size(390, 900);
      tester.view.devicePixelRatio = 1;
      addTearDown(tester.view.resetPhysicalSize);

      final posts = <Map<String, dynamic>>[];
      final api = _FlowApi((method, path, body) async {
        if (method == 'GET' && path.endsWith('/control-context')) {
          return {
            'data': {
              'store_name': 'Booth Pacitan',
              'active': true,
              'can_process': true,
              'can_propose': true,
              'can_review': true,
            },
          };
        }
        if (method == 'GET' && path.contains('/batches')) {
          return {
            'data': [
              {
                'id': 'BAT-LATE',
                'sku': 'DMS-28',
                'name': 'Dimsum Ayam',
                'batch_code': 'B-LATE',
                'expires_on': '2026-12-20',
                'condition': 'frozen',
                'pack_size': 28,
                'usable_pieces': 56,
                'opened_pieces': 20,
                'ready_pieces': 0,
                'quarantined_pieces': 0,
                'waste_pieces': 0,
                'stock_revision': 7,
              },
              {
                'id': 'BAT-SOON',
                'sku': 'DMS-28',
                'name': 'Dimsum Ayam',
                'batch_code': 'B-SOON',
                'expires_on': '2026-12-05',
                'condition': 'frozen',
                'pack_size': 28,
                'usable_pieces': 56,
                'opened_pieces': 20,
                'ready_pieces': 0,
                'quarantined_pieces': 0,
                'waste_pieces': 0,
                'stock_revision': 3,
              },
            ],
            'current_page': 1,
            'next_page_url': null,
          };
        }
        if (method == 'GET') {
          return {'data': [], 'current_page': 1, 'next_page_url': null};
        }
        posts.add(Map<String, dynamic>.from(body!));
        return {'data': {'id': 'P1'}};
      });

      await tester.pumpWidget(
        MaterialApp(
          home: StockControlPage(
            repository: StockControlRepository(api),
            storeId: 'ST1',
          ),
        ),
      );
      await tester.pumpAndSettle();

      expect(find.byKey(const Key('stock-quick-fefo-card')), findsOneWidget);
      await tester.tap(find.byKey(const Key('stock-quick-fefo-card')));
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('quick-fefo-cook')));
      await tester.pumpAndSettle();

      await tester.enterText(find.byKey(const Key('quick-fefo-qty')), '15');
      await tester.tap(find.byKey(const Key('quick-fefo-submit')));
      await tester.pumpAndSettle();

      expect(posts, hasLength(1));
      expect(posts.first['batch_id'], equals('BAT-SOON'));
      expect(posts.first['expected_revision'], equals(3));
      expect(posts.first['kind'], equals('cook'));
      expect(posts.first['input_pieces'], equals(15));
      expect(posts.first['output_pieces'], equals(15));
      expect(tester.takeException(), isNull);
    },
  );

  testWidgets('ErpPage shows quick mode buttons scoped by role', (
    tester,
  ) async {
    final api = _FlowApi((method, path, body) async {
      return {
        'organization_id': 'ORG1',
        'section': 'productions',
        'can_manage': false,
        'can_operate': true,
        'current_page': 1,
        'next_page_url': null,
        'filter_stores': {'ST1': 'Gudang Pusat'},
        'forms': [],
        'data': [],
      };
    });

    await tester.pumpWidget(
      MaterialApp(
        home: ErpPage(
          repository: ErpRepository(api, 'ORG1'),
          operatorStore: 'ST1',
        ),
      ),
    );
    await tester.pumpAndSettle();

    expect(find.byKey(const Key('erp-quick-mode-card')), findsOneWidget);
    expect(find.byKey(const Key('erp-quick-purchase-btn')), findsNothing);
    expect(find.byKey(const Key('erp-quick-production-btn')), findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  testWidgets('StockControlPage Repack posts exact payload from quick menu', (
    tester,
  ) async {
    tester.view.physicalSize = const Size(390, 900);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.resetPhysicalSize);

    final posts = <Map<String, dynamic>>[];
    final api = _FlowApi((method, path, body) async {
      if (method == 'GET' && path.endsWith('/control-context')) {
        return {
          'data': {
            'store_name': 'Gudang Pusat',
            'active': true,
            'can_process': true,
            'can_repack': true,
            'can_propose': true,
            'can_review': true,
          },
        };
      }
      if (method == 'GET' && path.endsWith('/repack-products')) {
        return {
          'data': [
            {
              'id': 'PROD-16',
              'sku': 'DMS-ULTAH-16',
              'name': 'Dimsum Box Ultah Isi 16',
              'condition': 'frozen',
              'pack_size': 16,
            },
          ],
        };
      }
      if (method == 'GET' && path.contains('/batches')) {
        return {
          'data': [
            {
              'id': 'BAT-25',
              'sku': 'DMS-OUT-25',
              'name': 'Dimsum Outlet Isi 25',
              'batch_code': 'B-25',
              'expires_on': '2026-12-30',
              'condition': 'frozen',
              'pack_size': 25,
              'usable_pieces': 50,
              'opened_pieces': 0,
              'ready_pieces': 0,
              'quarantined_pieces': 0,
              'waste_pieces': 0,
              'stock_revision': 2,
            },
          ],
          'current_page': 1,
          'next_page_url': null,
        };
      }
      if (method == 'GET') {
        return {'data': [], 'current_page': 1, 'next_page_url': null};
      }
      posts.add(Map<String, dynamic>.from(body!));
      return {'data': {'id': 'RPK-1'}};
    });

    await tester.pumpWidget(
      MaterialApp(
        home: StockControlPage(
          repository: StockControlRepository(api),
          storeId: 'ST1',
        ),
      ),
    );
    await tester.pumpAndSettle();

    await tester.tap(find.byKey(const Key('stock-quick-fefo-card')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('quick-fefo-repack')));
    await tester.pumpAndSettle();

    await tester.enterText(find.byKey(const Key('repack-packaging-cost')), '4000');
    await tester.tap(find.byKey(const Key('repack-submit')));
    await tester.pumpAndSettle();

    expect(posts, hasLength(1));
    expect(posts.first['source_batch_id'], equals('BAT-25'));
    expect(posts.first['expected_revision'], equals(2));
    expect(posts.first['source_packs'], equals(1));
    expect(posts.first['target_product_id'], equals('PROD-16'));
    expect(posts.first['target_packs'], equals(1));
    expect(posts.first['packaging_cost'], equals(4000));
    expect(tester.takeException(), isNull);
  });

  testWidgets('PreordersPage renders PO list, expiring alert, and transfers', (
    tester,
  ) async {
    final api = _FlowApi((method, path, body) async {
      if (path.endsWith('/preorders')) {
        return {
          'data': [
            {
              'id': 'PO1',
              'number': 'PO-2026-0001',
              'customer_name': 'Ibu Rina (Ultah)',
              'pickup_on': '2026-12-08',
              'total_amount': 320000,
              'paid_amount': 150000,
              'outstanding_amount': 170000,
              'status': 'deposit_paid',
              'version': 1,
            },
          ],
        };
      }
      if (path.contains('/expiring-soon')) {
        return {
          'data': [
            {
              'id': 'BAT1',
              'store_name': 'Booth Pacitan',
              'product_name': 'Dimsum Ayam',
              'batch_code': 'B-01',
              'expires_on': _daysFromToday(3),
              'total_pieces': 25,
            },
          ],
        };
      }
      if (path.endsWith('/transfers')) {
        return {
          'data': [
            {
              'id': 'TR1',
              'number': 'TRF-001',
              'quantity_pieces': 25,
              'status': 'received',
              'transferred_cost_idr': 25000,
            },
          ],
        };
      }
      return {'data': []};
    });

    await tester.pumpWidget(
      MaterialApp(
        home: PreordersPage(api: api, organization: 'ORG1'),
      ),
    );
    await tester.pumpAndSettle();

    expect(find.textContaining('Ibu Rina (Ultah)'), findsOneWidget);
    expect(find.textContaining('Ambil: 2026-12-08'), findsOneWidget);
    expect(find.textContaining('Sisa: Rp 170.000'), findsOneWidget);
    expect(find.text('Terima DP / Pelunasan'), findsOneWidget);
    expect(find.text('Tandai Selesai'), findsNothing);
    expect(find.text('ED ≤7 Hari (1)'), findsOneWidget);
    await tester.tap(find.text('ED ≤7 Hari (1)'));
    await tester.pumpAndSettle();
    expect(find.textContaining('Dimsum Ayam'), findsOneWidget);
    expect(find.textContaining('3 hari lagi'), findsOneWidget);
    await tester.tap(find.text('Transfer (1)'));
    await tester.pumpAndSettle();
    expect(find.textContaining('TRF-001'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  testWidgets('StockControlPage records sample release and LPG utility', (
    tester,
  ) async {
    tester.view.physicalSize = const Size(390, 900);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.resetPhysicalSize);

    final calls = <String>[];
    final bodies = <String, Map<String, dynamic>>{};
    final api = _FlowApi((method, path, body) async {
      if (method == 'GET' && path.endsWith('/control-context')) {
        return {
          'data': {
            'store_name': 'Booth Pacitan',
            'active': true,
            'can_process': true,
            'can_repack': true,
            'can_propose': true,
            'can_review': true,
          },
        };
      }
      if (method == 'GET' && path.contains('/batches')) {
        return {
          'data': [
            {
              'id': 'BAT-1',
              'sku': 'DMS-25',
              'name': 'Dimsum Ayam',
              'batch_code': 'B-01',
              'expires_on': '2026-12-20',
              'condition': 'frozen',
              'pack_size': 25,
              'usable_pieces': 25,
              'opened_pieces': 0,
              'ready_pieces': 10,
              'quarantined_pieces': 0,
              'waste_pieces': 0,
              'stock_revision': 2,
            },
          ],
          'current_page': 1,
          'next_page_url': null,
        };
      }
      if (method == 'GET') {
        return {'data': [], 'current_page': 1, 'next_page_url': null};
      }
      calls.add(path);
      bodies[path] = Map<String, dynamic>.from(body!);
      return {'data': {'id': 'OK1'}};
    });

    await tester.pumpWidget(
      MaterialApp(
        home: StockControlPage(
          repository: StockControlRepository(api),
          storeId: 'ST1',
        ),
      ),
    );
    await tester.pumpAndSettle();

    await tester.tap(find.byKey(const Key('stock-quick-fefo-card')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('quick-fefo-release')));
    await tester.pumpAndSettle();
    await tester.enterText(find.byKey(const Key('release-qty')), '3');
    await tester.tap(find.byKey(const Key('release-submit')));
    await tester.pumpAndSettle();

    await tester.tap(find.byKey(const Key('stock-quick-fefo-card')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('quick-fefo-utility')));
    await tester.pumpAndSettle();
    await tester.enterText(find.byKey(const Key('utility-amount')), '22000');
    await tester.tap(find.byKey(const Key('utility-submit')));
    await tester.pumpAndSettle();

    expect(calls, contains('stores/ST1/inventory/releases'));
    expect(calls, contains('stores/ST1/utilities'));
    // Exact field names the API validates.
    expect(
      bodies['stores/ST1/inventory/releases']!.keys,
      unorderedEquals([
        'operation_id',
        'batch_id',
        'expected_revision',
        'purpose',
        'bucket',
        'quantity_pieces',
        'note',
      ]),
    );
    expect(bodies['stores/ST1/inventory/releases']!['purpose'], 'sample_promo');
    final utility = bodies['stores/ST1/utilities']!;
    expect(utility['utility_type'], 'lpg');
    expect(utility['quantity_label'], '1 tabung');
    expect(utility['cost_amount'], 22000);
    expect(utility.containsKey('kind'), isFalse);
    expect(tester.takeException(), isNull);
  });

  testWidgets('PreordersPage pays and completes under the organization path', (
    tester,
  ) async {
    final posts = <String>[];
    var outstanding = 170000;
    final api = _FlowApi((method, path, body) async {
      if (method == 'POST') {
        posts.add(path);
        return {'data': {'id': 'PO1'}};
      }
      if (path.endsWith('/preorders')) {
        return {
          'data': [
            {
              'id': 'PO1',
              'number': 'PO-1',
              'customer_name': 'Ibu Rina',
              'pickup_on': '2026-12-08',
              'total_amount': 320000,
              'paid_amount': 320000 - outstanding,
              'outstanding_amount': outstanding,
              'status': outstanding == 0 ? 'paid' : 'deposit_paid',
              'version': 2,
            },
          ],
        };
      }
      return {'data': []};
    });
    outstanding = 0;
    await tester.pumpWidget(
      MaterialApp(
        home: PreordersPage(api: api, organization: 'ORG1'),
      ),
    );
    await tester.pumpAndSettle();
    await tester.tap(find.text('Tandai Selesai'));
    await tester.pumpAndSettle();
    expect(posts, ['organizations/ORG1/preorders/PO1/status']);
  });

  testWidgets('PreordersPage creates and takes payment with the API fields', (
    tester,
  ) async {
    tester.view.physicalSize = const Size(800, 2400);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.resetPhysicalSize);
    addTearDown(tester.view.resetDevicePixelRatio);
    final posts = <String, Map<String, dynamic>>{};
    final api = _FlowApi((method, path, body) async {
      if (method == 'POST') {
        posts[path] = Map<String, dynamic>.from(body!);
        return {
          'data': {'id': 'PO1', 'organization_id': 'ORG1'},
        };
      }
      if (path.startsWith('stores')) {
        return {
          'data': [
            {'id': 'ST1', 'name': 'Booth Pacitan', 'organization_id': 'ORG1'},
            {'id': 'ST9', 'name': 'Booth Lain', 'organization_id': 'ORG9'},
          ],
          'last_page': 1,
        };
      }
      if (path.endsWith('/preorders')) {
        return {
          'data': [
            {
              'id': 'PO1',
              'number': 'PO-1',
              'customer_name': 'Ibu Rina',
              'pickup_on': '2026-12-08',
              'total_amount': 320000,
              'paid_amount': 0,
              'outstanding_amount': 320000,
              'status': 'open',
              'version': 3,
            },
          ],
        };
      }
      return {'data': []};
    });
    api.acceptLogin({
      'token': 'T',
      'user': {'id': 1, 'name': 'Admin'},
    });
    await tester.pumpWidget(
      MaterialApp(
        home: PreordersPage(api: api, organization: 'ORG1'),
      ),
    );
    await tester.pumpAndSettle();

    Future<void> fill(String label, String value) => tester.enterText(
      find.widgetWithText(TextFormField, label),
      value,
    );
    Future<void> choose(String label, String option) async {
      await tester.tap(find.text(label));
      await tester.pumpAndSettle();
      await tester.tap(find.text(option).last);
      await tester.pumpAndSettle();
    }

    Future<void> send() async {
      await tester.tap(find.text('Tinjau sebelum mengirim'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Konfirmasi dan kirim'));
      await tester.pumpAndSettle();
    }

    await tester.tap(find.byKey(const Key('preorders-add-btn')));
    await tester.pumpAndSettle();
    await choose('Toko / Booth Pengambilan', 'Booth Pacitan');
    expect(find.text('Booth Lain'), findsNothing);
    await fill('Nama Pemesan / Acara', 'Ibu Sari');
    await fill('Tanggal Ambil / Kirim (YYYY-MM-DD)', '2026-12-10');
    await fill('Nama Paket / Menu Pesanan', 'Box 16');
    await fill('Jumlah (Box / Pack)', '2');
    await fill('Harga Satuan (Rp)', '50000');
    await choose('Metode DP', 'QRIS');
    await send();

    final created = posts['organizations/ORG1/preorders']!;
    expect(created.remove('operation_id'), isA<String>());
    expect(created, {
      'store_id': 'ST1',
      'customer_name': 'Ibu Sari',
      'pickup_on': '2026-12-10',
      'lines': [
        {'name': 'Box 16', 'quantity': 2, 'unit_price': 50000},
      ],
      'deposit_amount': 0,
      'payment_method': 'qris_manual',
    });

    await tester.tap(find.text('Terima DP / Pelunasan'));
    await tester.pumpAndSettle();
    await fill('Nominal Pembayaran (Rp)', '100000');
    await choose('Metode', 'Tunai');
    await send();

    final paid = posts['organizations/ORG1/preorders/PO1/payments']!;
    expect(paid['version'], 3);
    expect(paid['amount'], 100000);
    expect(paid['method'], 'cash');
    expect(tester.takeException(), isNull);
  });
}

String _daysFromToday(int days) {
  final d = DateTime.now().add(Duration(days: days));
  return '${d.year}-${d.month.toString().padLeft(2, '0')}-${d.day.toString().padLeft(2, '0')}';
}

void expiryLabelTests() {
  test('expiryLabel counts calendar days', () {
    final now = DateTime(2026, 12, 7, 23, 30);
    expect(expiryLabel('2026-12-10', now), '3 hari lagi');
    expect(expiryLabel('2026-12-07', now), 'kedaluwarsa hari ini');
    expect(expiryLabel('2026-12-05', now), 'kedaluwarsa 2 hari lalu');
  });
}
