import 'package:flutter/foundation.dart';
import 'features/manufacturing/manufacturing_module.dart';
import 'features/manufacturing/data/erp_repository.dart';
import 'features/administration/administration_module.dart';
import 'core/storage/device_state.dart';
import 'features/reliability/presentation/inbox_page.dart';
import 'features/identity/presentation/security_page.dart';
import 'features/sales/presentation/offline_page.dart';
import 'features/sales/data/offline_repository.dart';
import 'package:flutter/material.dart';
import 'features/identity/presentation/password_change_page.dart';
import 'features/audit/audit_module.dart';
import 'features/audit/data/audit_repository.dart';
import 'core/modules/feature_module.dart';
import 'core/network/api_client.dart';
import 'features/identity/application/session.dart';
import 'features/identity/domain/store.dart';
import 'features/identity/presentation/login_page.dart';
import 'features/identity/presentation/store_picker_page.dart';
import 'features/catalog/catalog_module.dart';
import 'features/fulfillment/fulfillment_module.dart';
import 'features/fulfillment/data/warehouse_repository.dart';
import 'features/catalog/data/catalog_repository.dart';
import 'features/sales/sales_module.dart';
import 'features/sales/data/pos_repository.dart';
import 'features/shifts/shifts_module.dart';
import 'features/shifts/data/shifts_repository.dart';
import 'features/inventory/inventory_module.dart';
import 'features/inventory/data/inventory_repository.dart';
import 'features/ordering/ordering_module.dart';
import 'features/reporting/reporting_module.dart';
import 'features/reporting/data/cash_report_repository.dart';
import 'features/ordering/data/orders_repository.dart';
import 'design_system/templates/responsive_shell.dart';
import 'design_system/tokens.dart';

Future<void> main() async {
  WidgetsFlutterBinding.ensureInitialized();
  const url = String.fromEnvironment(
    'API_BASE_URL',
    defaultValue: 'http://10.0.2.2:8000/api/v1/',
  );
  final uri = Uri.parse(url);
  if (!url.endsWith('/') ||
      !uri.hasAuthority ||
      (uri.scheme != 'http' && uri.scheme != 'https') ||
      (kReleaseMode && uri.scheme != 'https')) {
    throw StateError(
      'API_BASE_URL must be an absolute URL ending in /; HTTPS is required for release.',
    );
  }
  try {
    final storage = await EncryptedDeviceState.open();
    final session = Session(ApiClient(baseUrl: uri), deviceState: storage);
    await session.restore();
    runApp(TestycoApp(session: session));
  } catch (_) {
    runApp(
      const MaterialApp(
        home: Scaffold(
          body: SafeArea(
            child: Padding(
              padding: EdgeInsets.all(24),
              child: Text(
                'Penyimpanan aman tidak dapat dibuka. Berkas lama dipertahankan. Jangan menghapus data atau memasang ulang aplikasi jika masih ada transaksi belum tersinkron. Hubungi penanggung jawab perangkat untuk pemulihan, lalu buka ulang aplikasi.',
              ),
            ),
          ),
        ),
      ),
    );
  }
}

class TestycoApp extends StatefulWidget {
  const TestycoApp({required this.session, super.key});
  final Session session;

  static ThemeData buildTheme() => ThemeData(
    colorScheme: ColorScheme.fromSeed(
      seedColor: DesignTokens.primary,
      brightness: Brightness.light,
    ).copyWith(
      primary: DesignTokens.primary,
      onPrimary: Colors.white,
      primaryContainer: const Color(0xFFFEE2E2),
      onPrimaryContainer: const Color(0xFF7F1D1D),
      secondary: const Color(0xFF0F172A),
      onSecondary: Colors.white,
      secondaryContainer: const Color(0xFFFEE2E2),
      onSecondaryContainer: DesignTokens.primary,
      surface: Colors.white,
      onSurface: const Color(0xFF0F172A),
      onSurfaceVariant: const Color(0xFF475569),
      surfaceContainerLowest: Colors.white,
      surfaceContainerLow: const Color(0xFFF8FAFC),
      surfaceContainer: const Color(0xFFF1F5F9),
      surfaceContainerHigh: const Color(0xFFE2E8F0),
      surfaceContainerHighest: const Color(0xFFE2E8F0),
      outline: const Color(0xFFCBD5E1),
      outlineVariant: const Color(0xFFE2E8F0),
    ),
    scaffoldBackgroundColor: const Color(0xFFF8FAFC),
    appBarTheme: const AppBarTheme(
      backgroundColor: DesignTokens.primary,
      foregroundColor: Colors.white,
      elevation: 0,
      scrolledUnderElevation: 0,
      centerTitle: false,
    ),
    cardTheme: CardThemeData(
      color: Colors.white,
      elevation: 0,
      shape: RoundedRectangleBorder(
        borderRadius: BorderRadius.circular(14),
        side: const BorderSide(color: Color(0xFFE2E8F0)),
      ),
    ),
    inputDecorationTheme: InputDecorationTheme(
      filled: true,
      fillColor: Colors.white,
      border: OutlineInputBorder(
        borderRadius: BorderRadius.circular(12),
        borderSide: const BorderSide(color: Color(0xFFCBD5E1)),
      ),
      enabledBorder: OutlineInputBorder(
        borderRadius: BorderRadius.circular(12),
        borderSide: const BorderSide(color: Color(0xFFCBD5E1)),
      ),
      focusedBorder: OutlineInputBorder(
        borderRadius: BorderRadius.circular(12),
        borderSide: const BorderSide(color: DesignTokens.primary, width: 1.5),
      ),
    ),
    chipTheme: ChipThemeData(
      backgroundColor: Colors.white,
      selectedColor: DesignTokens.primary,
      labelStyle: const TextStyle(
        color: Color(0xFF334155),
        fontWeight: FontWeight.w600,
      ),
      secondaryLabelStyle: const TextStyle(
        color: Colors.white,
        fontWeight: FontWeight.w700,
      ),
      checkmarkColor: Colors.white,
      side: const BorderSide(color: Color(0xFFE2E8F0)),
      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(20)),
    ),
    filledButtonTheme: FilledButtonThemeData(
      style: FilledButton.styleFrom(
        backgroundColor: DesignTokens.primary,
        foregroundColor: Colors.white,
        shape: RoundedRectangleBorder(
          borderRadius: BorderRadius.circular(12),
        ),
      ),
    ),
    outlinedButtonTheme: OutlinedButtonThemeData(
      style: OutlinedButton.styleFrom(
        foregroundColor: const Color(0xFF0F172A),
        backgroundColor: Colors.white,
        side: const BorderSide(color: Color(0xFFCBD5E1)),
        shape: RoundedRectangleBorder(
          borderRadius: BorderRadius.circular(12),
        ),
      ),
    ),
    switchTheme: SwitchThemeData(
      thumbColor: WidgetStateProperty.resolveWith(
        (states) => states.contains(WidgetState.selected)
            ? Colors.white
            : const Color(0xFF64748B),
      ),
      trackColor: WidgetStateProperty.resolveWith(
        (states) => states.contains(WidgetState.selected)
            ? DesignTokens.primary
            : const Color(0xFFE2E8F0),
      ),
    ),
    useMaterial3: true,
  );

  @override
  State<TestycoApp> createState() => _TestycoAppState();
}

class _TestycoAppState extends State<TestycoApp> {
  AssignedStore? _store;
  @override
  void initState() {
    super.initState();
    widget.session.addListener(_changed);
  }

  void _changed() {
    if (!widget.session.authenticated) _store = null;
    setState(() {});
  }

  @override
  void dispose() {
    widget.session.removeListener(_changed);
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => MaterialApp(
    key: ValueKey(widget.session.authenticated),
    title: 'Testyco POS',
    debugShowCheckedModeBanner: false,
    theme: TestycoApp.buildTheme(),
    home: !widget.session.authenticated
        ? LoginPage(session: widget.session)
        : widget.session.offlineOnly && widget.session.deviceState != null
        ? OfflinePage(
            repository: OfflineRepository(
              widget.session.api,
              widget.session.deviceState!,
            ),
            onReconnect: widget.session.restore,
            onLogout: widget.session.logout,
          )
        : _store == null
        ? StorePickerPage(
            session: widget.session,
            onSelected: (s) => setState(() => _store = s),
          )
        : ResponsiveShell(
            key: ValueKey(_store!.id),
            title: _store!.name,
            actions: [
              PasswordChangeAction(session: widget.session),
              Builder(
                builder: (inner) => IconButton(
                  tooltip: 'Inbox operasional',
                  icon: const Icon(Icons.notifications_outlined),
                  onPressed: () => Navigator.of(inner).push(
                    MaterialPageRoute(
                      builder: (_) => InboxPage(api: widget.session.api),
                    ),
                  ),
                ),
              ),
              Builder(
                builder: (inner) => IconButton(
                  tooltip: 'Authenticator dan sesi perangkat',
                  icon: const Icon(Icons.security),
                  onPressed: () => Navigator.of(inner).push(
                    MaterialPageRoute(
                      builder: (_) => SecurityPage(session: widget.session),
                    ),
                  ),
                ),
              ),
              IconButton(
                tooltip: 'Ganti toko',
                icon: const Icon(Icons.store),
                onPressed: () => setState(() => _store = null),
              ),
              IconButton(
                tooltip: 'Keluar',
                icon: const Icon(Icons.logout),
                onPressed: () async {
                  try {
                    await widget.session.logout();
                  } catch (_) {
                    /* Local session cleared. */
                  }
                },
              ),
            ],
            registry: ModuleRegistry([
              if (_store!.canSell &&
                  const bool.fromEnvironment(
                    'FEATURE_SALES',
                    defaultValue: true,
                  ))
                SalesModule(
                  repository: PosRepository(
                    widget.session.api,
                    deviceState: widget.session.deviceState,
                  ),
                  storeId: _store!.id,
                  canControlStock: _store!.canControlStock,
                ),
              CatalogModule(
                repository: CatalogRepository(widget.session.api),
                storeId: _store!.id,
              ),
              if (const bool.fromEnvironment(
                'FEATURE_INVENTORY',
                defaultValue: true,
              ))
                InventoryModule(
                  repository: InventoryRepository(widget.session.api),
                  canControl: _store!.canControlStock,
                  canIntake: _store!.canFulfill,
                  storeId: _store!.id,
                ),
              if (_store!.canManageShifts &&
                  const bool.fromEnvironment(
                    'FEATURE_SHIFTS',
                    defaultValue: true,
                  ))
                ShiftsModule(
                  repository: ShiftsRepository(widget.session.api),
                  storeId: _store!.id,
                ),
              if (_store!.canOrder &&
                  const bool.fromEnvironment(
                    'FEATURE_ORDERING',
                    defaultValue: true,
                  ))
                OrderingModule(
                  repository: OrdersRepository(widget.session.api),
                  storeId: _store!.id,
                ),
              if (_store!.canFulfill &&
                  const bool.fromEnvironment(
                    'FEATURE_FULFILLMENT',
                    defaultValue: true,
                  ))
                FulfillmentModule(
                  repository: WarehouseRepository(widget.session.api),
                  store: _store!.id,
                ),
              if (_store!.canViewReports &&
                  const bool.fromEnvironment(
                    'FEATURE_REPORTING',
                    defaultValue: true,
                  ))
                ReportingModule(
                  repository: CashReportRepository(widget.session.api),
                  organizationId: _store!.organizationId,
                  storeId: _store!.id,
                ),
              if (_store!.organizationType == 'center' &&
                  ['warehouse', 'store_manager'].contains(_store!.role) &&
                  const bool.fromEnvironment(
                    'FEATURE_MANUFACTURING',
                    defaultValue: true,
                  ))
                ManufacturingModule(
                  ErpRepository(widget.session.api, _store!.organizationId),
                  _store!.id,
                ),
              if (_store!.canViewAudit &&
                  const bool.fromEnvironment(
                    'FEATURE_ADMINISTRATION',
                    defaultValue: true,
                  ))
                AdministrationModule(widget.session.api),
              if (_store!.canViewAudit &&
                  const bool.fromEnvironment(
                    'FEATURE_AUDIT',
                    defaultValue: true,
                  ))
                AuditModule(
                  repository: AuditRepository(widget.session.api),
                  organization: _store!.organizationId,
                ),
            ]),
          ),
  );
}
