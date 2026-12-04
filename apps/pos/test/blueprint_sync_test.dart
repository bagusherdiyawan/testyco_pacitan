import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:testyco_pos/core/network/api_client.dart';
import 'package:testyco_pos/features/administration/presentation/retail_frozen_page.dart';
import 'package:testyco_pos/features/inventory/application/stock_control_controller.dart';
import 'package:testyco_pos/features/inventory/data/stock_control_repository.dart';
import 'package:testyco_pos/features/inventory/presentation/stock_action_form.dart';

class _BlueprintApi extends ApiClient {
  _BlueprintApi(this.handler) : super(baseUrl: Uri.parse('http://api.test'));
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
  testWidgets(
    'return_cooked sends exact payload and preserves immutable UUID across retry',
    (tester) async {
      final posts = <Map<String, dynamic>>[];
      var failFirst = true;
      final api = _BlueprintApi((method, path, body) async {
        if (method == 'GET' && path.endsWith('/control-context')) {
          return {
            'data': {
              'store_id': 'ST1',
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
                'id': 'BAT1',
                'sku': 'DMS-28',
                'name': 'Dimsum Isi 28',
                'batch_code': 'B-28',
                'expires_on': '2026-12-31',
                'condition': 'frozen',
                'pack_size': 28,
                'usable_pieces': 56,
                'opened_pieces': 0,
                'ready_pieces': 20,
                'quarantined_pieces': 0,
                'waste_pieces': 0,
                'stock_revision': 4,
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
        if (failFirst) {
          failFirst = false;
          throw const ApiException('Server down', status: 503);
        }
        return {'data': {'id': 'PROC1'}};
      });

      final controller = StockControlController(
        StockControlRepository(api),
        'ST1',
      );
      expect(await controller.load(), isTrue);
      controller.select(controller.batches.first);

      await tester.pumpWidget(
        MaterialApp(
          home: Scaffold(
            body: SingleChildScrollView(
              child: StockActionForm(
                model: controller,
                batch: controller.batches.first,
              ),
            ),
          ),
        ),
      );
      await tester.pumpAndSettle();

      // Verify return_cooked option appears in dropdown
      await tester.tap(find.byKey(const Key('stock-kind')));
      await tester.pumpAndSettle();
      expect(find.text('Kembalikan sisa kukus (Tutup Hari)'), findsOneWidget);

      // Invoke return_cooked via controller and verify immutable UUID across 503 retry
      final firstTry = await controller.process(
        kind: 'return_cooked',
        quantity: '12',
        output: '2',
        conditionStatus: 'mixed',
        reason: 'Tutup hari booth',
      );
      expect(firstTry, isFalse);
      expect(controller.pending, isNotNull);

      final secondTry = await controller.retry();
      expect(secondTry, isTrue);
      expect(controller.pending, isNull);
      expect(posts, hasLength(2));
      expect(posts[0]['operation_id'], equals(posts[1]['operation_id']));
      expect(posts[0]['kind'], equals('return_cooked'));
      expect(posts[0]['return_pieces'], equals(12));
      expect(posts[0]['waste_pieces'], equals(2));
      expect(posts[0]['condition_status'], equals('mixed'));
      expect(posts[0]['expected_revision'], equals(4));
    },
  );

  for (final width in [390.0, 1200.0]) {
    testWidgets('RetailFrozenPage renders transactions and CRM at $width', (
      tester,
    ) async {
      tester.view.physicalSize = Size(width, 900);
      tester.view.devicePixelRatio = 1;
      addTearDown(tester.view.resetPhysicalSize);

      final api = _BlueprintApi((method, path, body) async {
        return {
          'organization_id': 'ORG1',
          'customers': [
            {
              'id': 'C1',
              'name': 'Toko Frozen Bu Siti',
              'phone': '08123456789',
              'address': 'Pacitan Kota',
              'default_scheme': 'consignment',
              'credit_days': 7,
              'active': true,
              'version': 1,
            },
          ],
          'stores': [
            {'id': 'ST1', 'name': 'Gudang Besar Pusat'},
          ],
          'batches': [],
          'transactions': [
            {
              'id': 'TX1',
              'organization_id': 'ORG1',
              'customer_id': 'C1',
              'customer_name': 'Toko Frozen Bu Siti',
              'number': 'RF-TITIP-001',
              'scheme': 'consignment',
              'status': 'reconciled',
              'sent_on': '2026-12-03',
              'total_sent_value': 100000,
              'total_sold_value': 50000,
              'total_paid_amount': 50000,
              'outstanding_amount': 0,
              'lines': [
                {
                  'batch_id': 'B1',
                  'name': 'Dimsum Frozen Pack',
                  'batch_code': 'B-01',
                  'sent_packs': 10,
                  'sold_packs': 5,
                  'remaining_packs': 5,
                },
              ],
              'version': 2,
            },
          ],
          'summary': {
            'customer_count': 1,
            'active_consignment_value': 50000,
            'total_outstanding': 0,
            'total_collected': 50000,
          },
        };
      });

      await tester.pumpWidget(
        MaterialApp(
          home: RetailFrozenPage(api: api, organization: 'ORG1'),
        ),
      );
      await tester.pumpAndSettle();

      expect(find.text('Retail Frozen & CRM'), findsOneWidget);
      expect(find.textContaining('RF-TITIP-001'), findsOneWidget);
      expect(find.text('Rekonsiliasi Sisa'), findsOneWidget);

      await tester.tap(find.text('Pelanggan (1)'));
      await tester.pumpAndSettle();
      expect(find.text('Toko Frozen Bu Siti'), findsOneWidget);
      expect(tester.takeException(), isNull);
    });
  }
}
