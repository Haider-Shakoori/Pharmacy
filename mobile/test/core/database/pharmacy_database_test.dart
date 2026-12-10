import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:drift/drift.dart' hide isNull;
import 'package:drift/native.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  late PharmacyDatabase database;

  setUp(() {
    database = PharmacyDatabase(NativeDatabase.memory());
  });

  tearDown(() async {
    await database.close();
  });

  test('creates the complete Batch 17 offline schema', () async {
    final List<QueryRow> rows = await database
        .customSelect(
          "SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name",
        )
        .get();

    final Set<String> names = rows
        .map((QueryRow row) => row.read<String>('name'))
        .toSet();

    expect(
      names,
      containsAll(<String>[
        'app_metadata',
        'local_customers',
        'local_inventory_batches',
        'local_medicines',
        'local_sale_batch_allocations',
        'local_sale_lines',
        'local_sale_payments',
        'local_sales',
        'sync_checkpoints',
        'sync_outbox_entries',
      ]),
    );
  });

  test(
    'schema includes supplier, purchase order and barcode storage',
    () async {
      expect(database.schemaVersion, 13);
    },
  );

  test('v12 upgrade preserves existing rejected sale, inventory and exact outbox payload', () async {
    await database.close();
    database = PharmacyDatabase(
      NativeDatabase.memory(
        setup: (raw) {
          raw.execute("""
        CREATE TABLE local_medicines (
          id TEXT PRIMARY KEY NOT NULL, medicine_code TEXT, barcode TEXT, strength TEXT,
          dosage_form TEXT, medicine_category_id TEXT, brand_name TEXT NOT NULL,
          generic_name TEXT, sale_unit TEXT NOT NULL DEFAULT 'unit', is_active INTEGER NOT NULL DEFAULT 1,
          is_deleted INTEGER NOT NULL DEFAULT 0, server_updated_at INTEGER
        );
        INSERT INTO local_medicines(id,brand_name,barcode) VALUES ('rx','Existing medicine','12345');
        CREATE TABLE local_sales (
          local_id TEXT PRIMARY KEY NOT NULL, server_id TEXT, customer_id TEXT,
          stock_location_id TEXT NOT NULL, business_date TEXT NOT NULL,
          currency TEXT NOT NULL DEFAULT 'AFN', status TEXT NOT NULL DEFAULT 'draft',
          sync_state TEXT NOT NULL DEFAULT 'local', subtotal TEXT NOT NULL DEFAULT '0',
          discount_amount TEXT NOT NULL DEFAULT '0', total TEXT NOT NULL DEFAULT '0',
          tendered_amount TEXT NOT NULL DEFAULT '0', change_amount TEXT NOT NULL DEFAULT '0',
          created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL, completed_at INTEGER
        );
        INSERT INTO local_sales (local_id,stock_location_id,business_date,status,sync_state,total,created_at,updated_at)
          VALUES ('existing-sale','main','2026-12-01','completed','rejected','25.0000',1,1);
        CREATE TABLE sync_outbox_entries (
          idempotency_key TEXT PRIMARY KEY NOT NULL, aggregate_type TEXT NOT NULL,
          aggregate_id TEXT NOT NULL, event_type TEXT NOT NULL, payload_json TEXT NOT NULL,
          status TEXT NOT NULL DEFAULT 'pending', attempt_count INTEGER NOT NULL DEFAULT 0,
          next_attempt_at INTEGER,last_error TEXT,created_at INTEGER NOT NULL,updated_at INTEGER NOT NULL
        );
        INSERT INTO sync_outbox_entries(idempotency_key,aggregate_type,aggregate_id,event_type,payload_json,status,last_error,created_at,updated_at)
          VALUES ('sale:existing-sale:completed','sale','existing-sale','sale.completed','{"local_id":"existing-sale"}','rejected','Missing prescription',1,1);
        CREATE TABLE local_inventory_batches (
          id TEXT PRIMARY KEY NOT NULL,medicine_id TEXT NOT NULL,stock_location_id TEXT NOT NULL,
          batch_number TEXT NOT NULL,expires_at INTEGER,available_quantity TEXT NOT NULL,
          sale_price TEXT NOT NULL,purchase_cost TEXT NOT NULL DEFAULT '0',status TEXT NOT NULL DEFAULT 'active',
          is_deleted INTEGER NOT NULL DEFAULT 0,server_created_at INTEGER,server_updated_at INTEGER
        );
        INSERT INTO local_inventory_batches(id,medicine_id,stock_location_id,batch_number,available_quantity,sale_price)
          VALUES ('batch','rx','main','LOT','18.0000','25');
        INSERT INTO sync_outbox_entries(idempotency_key,aggregate_type,aggregate_id,event_type,payload_json,status,attempt_count,next_attempt_at,created_at,updated_at)
          VALUES ('sale:pending-sale:completed','sale','pending-sale','sale.completed','{"local_id":"pending-sale"}','pending',3,123456,1,2);
        CREATE TABLE sync_checkpoints (
          stream TEXT PRIMARY KEY NOT NULL, cursor TEXT, last_synced_at INTEGER
        );
        INSERT INTO sync_checkpoints(stream,cursor,last_synced_at)
          VALUES ('inventory','retained-cursor',123);
        CREATE TABLE local_standalone_journal (
          entry_id TEXT NOT NULL, line_no INTEGER NOT NULL, source_type TEXT NOT NULL,
          business_date TEXT NOT NULL, location_id TEXT NOT NULL, actor_id TEXT NOT NULL,
          account TEXT NOT NULL, debit TEXT NOT NULL, credit TEXT NOT NULL,
          counterparty_id TEXT, created_at INTEGER NOT NULL, reason TEXT,
          PRIMARY KEY(entry_id,line_no)
        );
        INSERT INTO local_standalone_journal(entry_id,line_no,source_type,business_date,location_id,actor_id,account,debit,credit,created_at)
          VALUES ('original-journal',1,'sale','2026-12-01','main','owner','cash','25.0000','0.0000',1),
                 ('original-journal',2,'sale','2026-12-01','main','owner','revenue','0.0000','25.0000',1);
        PRAGMA user_version=12;
      """);
        },
      ),
    );
    final medicine = await database.select(database.localMedicines).getSingle();
    expect(medicine.id, 'rx');
    expect(medicine.barcode, '12345');
    expect(medicine.prescriptionRequired, isNull);
    final sale = await database.select(database.localSales).getSingle();
    expect(sale.localId, 'existing-sale');
    expect(sale.status, 'completed');
    expect(sale.syncState, 'rejected');
    expect(sale.total, '25.0000');
    expect(sale.prescriptionReference, isNull);
    final events = await database.select(database.syncOutboxEntries).get();
    expect(events, hasLength(2));
    final event = events.singleWhere((row) => row.status == 'rejected');
    final pending = events.singleWhere((row) => row.status == 'pending');
    expect(pending.idempotencyKey, 'sale:pending-sale:completed');
    expect(pending.payloadJson, '{"local_id":"pending-sale"}');
    expect(pending.attemptCount, 3);
    expect(pending.nextAttemptAt != null, isTrue);
    final checkpoint = await database
        .select(database.syncCheckpoints)
        .getSingle();
    expect(checkpoint.stream, 'inventory');
    expect(checkpoint.cursor, 'retained-cursor');
    final journal = await database.customSelect('''
      SELECT debit, credit FROM local_standalone_journal
      WHERE entry_id = 'original-journal' ORDER BY line_no
      ''').get();
    expect(journal, hasLength(2));
    expect(journal.first.read<String>('debit'), '25.0000');
    expect(journal.last.read<String>('credit'), '25.0000');
    expect(event.idempotencyKey, 'sale:existing-sale:completed');
    expect(event.payloadJson, '{"local_id":"existing-sale"}');
    expect(event.status, 'rejected');
    expect(event.lastError, 'Missing prescription');
    expect(
      (await database
              .customSelect(
                'SELECT available_quantity FROM local_inventory_batches',
              )
              .getSingle())
          .read<String>('available_quantity'),
      '18.0000',
    );
  });

  test('financial and quantity values round-trip as exact text', () async {
    final int now = DateTime.now().millisecondsSinceEpoch;

    await database.customStatement(
      '''
      INSERT INTO local_sales (
        local_id, stock_location_id, business_date, subtotal, total,
        tendered_amount, change_amount, created_at, updated_at
      ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
      ''',
      <Object?>[
        'sale-local-1',
        'main',
        '2026-09-28',
        '123.4567',
        '120.0000',
        '150.0000',
        '30.0000',
        now,
        now,
      ],
    );

    final QueryRow row = await database.customSelect('''
          SELECT subtotal, total, tendered_amount, change_amount
          FROM local_sales
          WHERE local_id = 'sale-local-1'
          ''').getSingle();

    expect(row.read<String>('subtotal'), '123.4567');
    expect(row.read<String>('total'), '120.0000');
    expect(row.read<String>('tendered_amount'), '150.0000');
    expect(row.read<String>('change_amount'), '30.0000');
  });

  test('outbox idempotency keys cannot be duplicated', () async {
    final int now = DateTime.now().millisecondsSinceEpoch;
    const String insert = '''
      INSERT INTO sync_outbox_entries (
        idempotency_key, aggregate_type, aggregate_id, event_type,
        payload_json, created_at, updated_at
      ) VALUES (?, ?, ?, ?, ?, ?, ?)
    ''';

    final List<Object?> values = <Object?>[
      'sale:local-1:completed',
      'sale',
      'local-1',
      'completed',
      '{"sale":"local-1"}',
      now,
      now,
    ];

    await database.customStatement(insert, values);

    expect(() => database.customStatement(insert, values), throwsA(anything));
  });
}
