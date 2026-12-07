import 'package:businessos_pharmacy/core/database/local_database_scope.dart';
import 'package:drift/drift.dart';
import 'package:drift_flutter/drift_flutter.dart';

part 'pharmacy_database.g.dart';

class AppMetadata extends Table {
  TextColumn get key => text()();
  TextColumn get value => text()();
  DateTimeColumn get updatedAt => dateTime()();

  @override
  Set<Column<Object>> get primaryKey => <Column<Object>>{key};
}

class LocalMedicines extends Table {
  TextColumn get id => text()();
  TextColumn get medicineCode => text().nullable()();
  TextColumn get barcode => text().nullable()();
  TextColumn get strength => text().nullable()();
  TextColumn get dosageForm => text().nullable()();
  TextColumn get medicineCategoryId => text().nullable()();
  TextColumn get brandName => text()();
  TextColumn get genericName => text().nullable()();
  TextColumn get saleUnit =>
      text().withDefault(const Constant<String>('unit'))();
  // NULL means the prescription policy has not been synchronized.
  BoolColumn get prescriptionRequired => boolean().nullable()();
  BoolColumn get isActive =>
      boolean().withDefault(const Constant<bool>(true))();
  BoolColumn get isDeleted =>
      boolean().withDefault(const Constant<bool>(false))();
  DateTimeColumn get serverUpdatedAt => dateTime().nullable()();

  @override
  Set<Column<Object>> get primaryKey => <Column<Object>>{id};
}

class LocalStockLocations extends Table {
  TextColumn get id => text()();
  TextColumn get branchId => text()();
  TextColumn get code => text()();
  TextColumn get name => text()();
  TextColumn get kind => text().nullable()();
  BoolColumn get isActive => boolean()();
  BoolColumn get isDeleted => boolean()();
  DateTimeColumn get serverUpdatedAt => dateTime()();
  @override
  Set<Column<Object>> get primaryKey => <Column<Object>>{id};
}

class LocalInventoryBatches extends Table {
  TextColumn get id => text()();
  TextColumn get medicineId => text()();
  TextColumn get stockLocationId => text()();
  TextColumn get batchNumber => text()();
  DateTimeColumn get expiresAt => dateTime().nullable()();
  TextColumn get availableQuantity =>
      text().withDefault(const Constant<String>('0'))();
  TextColumn get salePrice => text().withDefault(const Constant<String>('0'))();
  TextColumn get purchaseCost =>
      text().withDefault(const Constant<String>('0'))();
  TextColumn get status =>
      text().withDefault(const Constant<String>('active'))();
  BoolColumn get isDeleted =>
      boolean().withDefault(const Constant<bool>(false))();
  DateTimeColumn get serverCreatedAt => dateTime().nullable()();
  DateTimeColumn get serverUpdatedAt => dateTime().nullable()();

  @override
  Set<Column<Object>> get primaryKey => <Column<Object>>{id};
}

class LocalCustomers extends Table {
  TextColumn get id => text()();
  TextColumn get name => text()();
  TextColumn get phone => text().nullable()();
  TextColumn get balance => text().withDefault(const Constant<String>('0'))();

  BoolColumn get isDeleted =>
      boolean().withDefault(const Constant<bool>(false))();
  DateTimeColumn get serverUpdatedAt => dateTime().nullable()();

  @override
  Set<Column<Object>> get primaryKey => <Column<Object>>{id};
}

class LocalSales extends Table {
  TextColumn get localId => text()();
  TextColumn get serverId => text().nullable()();
  TextColumn get customerId => text().nullable()();
  TextColumn get stockLocationId => text()();
  TextColumn get businessDate => text()();
  TextColumn get prescriptionReference => text().nullable()();
  TextColumn get currency =>
      text().withDefault(const Constant<String>('AFN'))();
  TextColumn get status =>
      text().withDefault(const Constant<String>('draft'))();
  TextColumn get syncState =>
      text().withDefault(const Constant<String>('local'))();
  TextColumn get subtotal => text().withDefault(const Constant<String>('0'))();
  TextColumn get discountAmount =>
      text().withDefault(const Constant<String>('0'))();
  TextColumn get total => text().withDefault(const Constant<String>('0'))();
  TextColumn get tenderedAmount =>
      text().withDefault(const Constant<String>('0'))();
  TextColumn get changeAmount =>
      text().withDefault(const Constant<String>('0'))();
  DateTimeColumn get createdAt => dateTime()();
  DateTimeColumn get updatedAt => dateTime()();
  DateTimeColumn get completedAt => dateTime().nullable()();

  @override
  Set<Column<Object>> get primaryKey => <Column<Object>>{localId};
}

class LocalSaleLines extends Table {
  TextColumn get localId => text()();
  TextColumn get saleLocalId => text()();
  TextColumn get medicineId => text()();
  TextColumn get batchId => text().nullable()();
  TextColumn get quantity => text()();
  TextColumn get unitPrice => text()();
  TextColumn get discountAmount =>
      text().withDefault(const Constant<String>('0'))();
  TextColumn get lineTotal => text()();

  @override
  Set<Column<Object>> get primaryKey => <Column<Object>>{localId};
}

class LocalSaleBatchAllocations extends Table {
  TextColumn get localId => text()();
  TextColumn get saleLineLocalId => text()();
  TextColumn get productBatchId => text()();
  TextColumn get quantity => text()();
  TextColumn get unitCost => text()();
  DateTimeColumn get createdAt => dateTime()();

  @override
  Set<Column<Object>> get primaryKey => <Column<Object>>{localId};
}

class LocalSalePayments extends Table {
  TextColumn get localId => text()();
  TextColumn get saleLocalId => text()();
  TextColumn get method => text()();
  TextColumn get amount => text()();
  TextColumn get reference => text().nullable()();

  @override
  Set<Column<Object>> get primaryKey => <Column<Object>>{localId};
}

class SyncOutboxEntries extends Table {
  TextColumn get idempotencyKey => text()();
  TextColumn get aggregateType => text()();
  TextColumn get aggregateId => text()();
  TextColumn get eventType => text()();
  TextColumn get payloadJson => text()();
  TextColumn get status =>
      text().withDefault(const Constant<String>('pending'))();
  IntColumn get attemptCount => integer().withDefault(const Constant<int>(0))();
  DateTimeColumn get nextAttemptAt => dateTime().nullable()();
  TextColumn get lastError => text().nullable()();
  DateTimeColumn get createdAt => dateTime()();
  DateTimeColumn get updatedAt => dateTime()();

  @override
  Set<Column<Object>> get primaryKey => <Column<Object>>{idempotencyKey};
}

class SyncCheckpoints extends Table {
  TextColumn get stream => text()();
  TextColumn get cursor => text().nullable()();
  DateTimeColumn get lastSyncedAt => dateTime().nullable()();

  @override
  Set<Column<Object>> get primaryKey => <Column<Object>>{stream};
}

@DriftDatabase(
  tables: <Type>[
    AppMetadata,
    LocalMedicines,
    LocalInventoryBatches,
    LocalStockLocations,
    LocalCustomers,
    LocalSales,
    LocalSaleLines,
    LocalSaleBatchAllocations,
    LocalSalePayments,
    SyncOutboxEntries,
    SyncCheckpoints,
  ],
)
final class PharmacyDatabase extends _$PharmacyDatabase {
  PharmacyDatabase(super.e);

  PharmacyDatabase.forScope(LocalDatabaseScope scope)
    : super(
        driftDatabase(
          name: scope.databaseName,
          native: DriftNativeOptions(shareAcrossIsolates: true),
        ),
      );

  @override
  int get schemaVersion => 13;

  @override
  MigrationStrategy get migration => MigrationStrategy(
    onUpgrade: (Migrator m, int from, int to) async {
      if (from < 13) {
        await m.addColumn(localMedicines, localMedicines.prescriptionRequired);
        await m.addColumn(localSales, localSales.prescriptionReference);
      }
      if (from < 6) {
        await m.createTable(localStockLocations);
      }
      if (from < 5) {
        await m.addColumn(localMedicines, localMedicines.strength);
        await m.addColumn(localMedicines, localMedicines.dosageForm);
        await m.addColumn(localMedicines, localMedicines.medicineCategoryId);
      }
      if (from < 4) {
        await m.addColumn(localMedicines, localMedicines.barcode);
      }
      if (from < 3) {
        await customStatement('''
          CREATE TABLE IF NOT EXISTS local_suppliers (
            id TEXT PRIMARY KEY NOT NULL,
            code TEXT,
            name TEXT NOT NULL,
            phone TEXT,
            contact_person TEXT,
            is_active INTEGER NOT NULL DEFAULT 1,
            is_deleted INTEGER NOT NULL DEFAULT 0,
            server_updated_at INTEGER
          )
        ''');
        await customStatement('''
          CREATE TABLE IF NOT EXISTS local_purchase_orders (
            id TEXT PRIMARY KEY NOT NULL,
            supplier_id TEXT NOT NULL,
            number TEXT NOT NULL,
            status TEXT NOT NULL,
            order_date TEXT,
            expected_date TEXT,
            currency TEXT NOT NULL,
            grand_total TEXT NOT NULL,
            lines_json TEXT NOT NULL DEFAULT '[]',
            is_deleted INTEGER NOT NULL DEFAULT 0,
            server_updated_at INTEGER
          )
        ''');
      }
      if (from < 2) {
        await m.addColumn(
          localInventoryBatches,
          localInventoryBatches.serverCreatedAt,
        );
        await m.createTable(localSaleBatchAllocations);
      }
    },
    beforeOpen: (OpeningDetails details) async {
      await customStatement('''
        CREATE TABLE IF NOT EXISTS local_suppliers (
          id TEXT PRIMARY KEY NOT NULL, code TEXT, name TEXT NOT NULL,
          phone TEXT, contact_person TEXT,
          is_active INTEGER NOT NULL DEFAULT 1,
          is_deleted INTEGER NOT NULL DEFAULT 0, server_updated_at INTEGER
        )
      ''');
      await customStatement('''
        CREATE TABLE IF NOT EXISTS local_purchase_orders (
          id TEXT PRIMARY KEY NOT NULL, supplier_id TEXT NOT NULL,
          number TEXT NOT NULL, status TEXT NOT NULL,
          order_date TEXT, expected_date TEXT, currency TEXT NOT NULL,
          grand_total TEXT NOT NULL, lines_json TEXT NOT NULL DEFAULT '[]',
          is_deleted INTEGER NOT NULL DEFAULT 0, server_updated_at INTEGER
        )
      ''');
      await customStatement("""
        CREATE TABLE IF NOT EXISTS local_standalone_journal (
          entry_id TEXT NOT NULL, line_no INTEGER NOT NULL, source_type TEXT NOT NULL,
          business_date TEXT NOT NULL, location_id TEXT NOT NULL, actor_id TEXT NOT NULL,
          account TEXT NOT NULL, debit TEXT NOT NULL, credit TEXT NOT NULL,
          counterparty_id TEXT, created_at INTEGER NOT NULL, reason TEXT,
          PRIMARY KEY(entry_id,line_no)
        )
      """);
      await customStatement("""
        CREATE TABLE IF NOT EXISTS local_standalone_shift_amounts (
          id TEXT PRIMARY KEY, opening TEXT NOT NULL, expected TEXT, counted TEXT,
          variance TEXT, opened_epoch INTEGER NOT NULL, notes TEXT
        )
      """);
      await customStatement("""
        CREATE TABLE IF NOT EXISTS local_standalone_payment_details (
          id TEXT PRIMARY KEY, kind TEXT NOT NULL, invoice_id TEXT NOT NULL,
          party_id TEXT NOT NULL, location_id TEXT NOT NULL, amount TEXT NOT NULL,
          method TEXT NOT NULL, reversed INTEGER NOT NULL DEFAULT 0
        )
      """);
      await customStatement("""
        CREATE TABLE IF NOT EXISTS local_return_provenance (
          kind TEXT NOT NULL, id TEXT NOT NULL, supplier_id TEXT, receipt_id TEXT,
          server_updated_at INTEGER NOT NULL, PRIMARY KEY(kind,id)
        )
      """);
      await customStatement("""
        CREATE TABLE IF NOT EXISTS local_customer_finance (
          id TEXT PRIMARY KEY, credit_limit TEXT, email TEXT, created_at TEXT,
          server_updated_at INTEGER NOT NULL
        )
      """);
      await customStatement("""
        CREATE TABLE IF NOT EXISTS local_finance_sales (
          id TEXT PRIMARY KEY, customer_id TEXT, number TEXT NOT NULL,
          business_date TEXT NOT NULL, status TEXT NOT NULL, currency TEXT NOT NULL,
          total TEXT NOT NULL, paid TEXT NOT NULL, due TEXT NOT NULL,
          line_count INTEGER NOT NULL, payments_json TEXT NOT NULL,
          is_deleted INTEGER NOT NULL, server_updated_at INTEGER NOT NULL
        )
      """);
      await customStatement("""
        CREATE TABLE IF NOT EXISTS local_finance_invoices (
          id TEXT PRIMARY KEY, supplier_id TEXT NOT NULL, number TEXT NOT NULL,
          invoice_date TEXT, due_date TEXT, status TEXT NOT NULL, currency TEXT NOT NULL,
          total TEXT NOT NULL, paid TEXT NOT NULL, due TEXT NOT NULL,
          is_deleted INTEGER NOT NULL, server_updated_at INTEGER NOT NULL
        )
      """);
      await customStatement("""
        CREATE TABLE IF NOT EXISTS local_standalone_purchase_groups (
          id TEXT PRIMARY KEY, supplier_id TEXT NOT NULL, location_id TEXT NOT NULL,
          number TEXT NOT NULL, line_count INTEGER NOT NULL, total TEXT NOT NULL,
          created_at INTEGER NOT NULL, UNIQUE(supplier_id, number)
        )
      """);
      await customStatement("""
        CREATE TABLE IF NOT EXISTS local_standalone_purchase_lines (
          id TEXT PRIMARY KEY, group_id TEXT NOT NULL, invoice_id TEXT NOT NULL,
          medicine_id TEXT NOT NULL, lot TEXT NOT NULL, quantity TEXT NOT NULL,
          unit_cost TEXT NOT NULL, sale_price TEXT NOT NULL, expiry TEXT NOT NULL,
          line_total TEXT NOT NULL
        )
      """);
      await customStatement("""
        CREATE TABLE IF NOT EXISTS local_finance_supplier_payments (
          id TEXT PRIMARY KEY, supplier_id TEXT NOT NULL, invoice_id TEXT NOT NULL,
          number TEXT NOT NULL, amount TEXT NOT NULL, currency TEXT NOT NULL,
          method TEXT NOT NULL, paid_at TEXT NOT NULL,
          is_deleted INTEGER NOT NULL, server_updated_at INTEGER NOT NULL
        )
      """);
      await customStatement(
        'CREATE INDEX IF NOT EXISTS finance_sales_customer ON local_finance_sales(customer_id, business_date)',
      );
      await customStatement(
        'CREATE INDEX IF NOT EXISTS finance_invoices_supplier ON local_finance_invoices(supplier_id, invoice_date)',
      );
      await customStatement(
        'CREATE INDEX IF NOT EXISTS finance_payments_supplier ON local_finance_supplier_payments(supplier_id, paid_at)',
      );
      await customStatement("""
        CREATE TABLE IF NOT EXISTS local_report_sale_details (
          id TEXT PRIMARY KEY, location_id TEXT, cashier_id TEXT, idempotency_key TEXT,
          tax TEXT, change_amount TEXT, lines_json TEXT NOT NULL, server_updated_at INTEGER NOT NULL
        )
      """);
      await customStatement(
        'CREATE INDEX IF NOT EXISTS report_sale_idempotency ON local_report_sale_details(idempotency_key)',
      );
      await customStatement("""
        CREATE TABLE IF NOT EXISTS local_report_closings (
          id TEXT PRIMARY KEY, location_id TEXT NOT NULL, business_date TEXT NOT NULL,
          status TEXT NOT NULL, expected TEXT NOT NULL, counted TEXT, variance TEXT,
          is_deleted INTEGER NOT NULL, server_updated_at INTEGER NOT NULL
        )
      """);
      await customStatement("""
        CREATE TABLE IF NOT EXISTS local_cashier_shift_cache (
          id TEXT PRIMARY KEY, user_id TEXT NOT NULL, location_id TEXT NOT NULL,
          business_date TEXT NOT NULL, status TEXT NOT NULL, opened_at TEXT,
          closed_at TEXT, is_deleted INTEGER NOT NULL, server_updated_at INTEGER NOT NULL
        )
      """);
      await customStatement(
        'CREATE INDEX IF NOT EXISTS shift_cache_user ON local_cashier_shift_cache(user_id,status)',
      );
      await customStatement("""
        CREATE TABLE IF NOT EXISTS local_finance_customer_payments (
          id TEXT PRIMARY KEY, customer_id TEXT NOT NULL, invoice_id TEXT NOT NULL,
          amount TEXT NOT NULL, currency TEXT NOT NULL, method TEXT NOT NULL, paid_at TEXT NOT NULL,
          is_deleted INTEGER NOT NULL, server_updated_at INTEGER NOT NULL
        )
      """);
      await customStatement("""
        CREATE TABLE IF NOT EXISTS local_mobile_payment_requests (
          id TEXT PRIMARY KEY, kind TEXT NOT NULL, invoice_id TEXT NOT NULL, party_id TEXT NOT NULL,
          actor_id TEXT NOT NULL, amount TEXT NOT NULL, currency TEXT NOT NULL,
          expected_due TEXT NOT NULL, state TEXT NOT NULL, server_id TEXT, error TEXT,
          created_at INTEGER NOT NULL
        )
      """);
      await customStatement(
        'CREATE INDEX IF NOT EXISTS payment_requests_invoice ON local_mobile_payment_requests(kind,invoice_id)',
      );
      await customStatement("""
        CREATE TABLE IF NOT EXISTS local_mobile_catalog_requests (
          id TEXT PRIMARY KEY, actor_id TEXT NOT NULL, brand TEXT NOT NULL,
          code TEXT NOT NULL, barcode TEXT, state TEXT NOT NULL,
          server_id TEXT, error TEXT, created_at INTEGER NOT NULL
        )
      """);
      await customStatement("""
        CREATE TABLE IF NOT EXISTS local_mobile_writeoffs (
          id TEXT PRIMARY KEY, batch_id TEXT NOT NULL, actor_id TEXT NOT NULL,
          quantity TEXT NOT NULL, reason TEXT NOT NULL, state TEXT NOT NULL,
          server_id TEXT, error TEXT, created_at INTEGER NOT NULL
        )
      """);
      await customStatement("""
        CREATE TABLE IF NOT EXISTS local_stock_movement_history (
          id TEXT PRIMARY KEY, batch_id TEXT NOT NULL, medicine_id TEXT NOT NULL,
          location_id TEXT NOT NULL, type TEXT NOT NULL, delta TEXT NOT NULL,
          balance TEXT NOT NULL, source_id TEXT NOT NULL, occurred_at TEXT NOT NULL,
          is_deleted INTEGER NOT NULL, server_updated_at INTEGER NOT NULL
        )
      """);
      await customStatement(
        'CREATE INDEX IF NOT EXISTS stock_movement_history_location ON local_stock_movement_history(location_id,occurred_at)',
      );
      await customStatement('PRAGMA foreign_keys = ON');
      await customStatement('PRAGMA journal_mode = WAL');
    },
  );
}
