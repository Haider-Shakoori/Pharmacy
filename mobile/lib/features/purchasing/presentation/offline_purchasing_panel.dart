import 'dart:convert';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_providers.dart';
import 'package:businessos_pharmacy/core/database/database_providers.dart';
import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/localization/module_strings.dart';
import 'package:businessos_pharmacy/features/purchasing/data/purchase_receiving_summary.dart';
import 'package:businessos_pharmacy/features/purchasing/presentation/goods_receipt_worksheet.dart';
import 'package:drift/drift.dart' hide Column;
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

/// Synced purchasing records are read-only; receiving can be queued offline.
/// The server remains authoritative for posting stock.
class OfflinePurchasingPanel extends ConsumerWidget {
  const OfflinePurchasingPanel({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final ModuleStrings strings = ModuleStrings.of(context);
    final registration = ref.watch(mobileRegistrationProvider);
    return registration.when(
      loading: () => const Center(child: CircularProgressIndicator()),
      error: (error, _) => Text('${strings.registerToViewPurchasing}: $error'),
      data: (MobileRegistration? user) {
        if (user == null) {
          return Text(strings.registerToViewPurchasing);
        }
        if (!user.permissions.contains('purchases.manage') &&
            !user.permissions.contains('inventory.manage')) {
          return Text(strings.purchasingNotPermitted);
        }
        return ref
            .watch(pharmacyDatabaseProvider)
            .when(
              loading: () => const Center(child: CircularProgressIndicator()),
              error: (error, _) => Text('Offline database error: $error'),
              data: (PharmacyDatabase db) => _PurchasingBrowser(
                database: db,
                canReceive: user.permissions.contains('purchases.manage'),
              ),
            );
      },
    );
  }
}

class _PurchasingBrowser extends StatefulWidget {
  const _PurchasingBrowser({required this.database, required this.canReceive});
  final PharmacyDatabase database;
  final bool canReceive;

  @override
  State<_PurchasingBrowser> createState() => _PurchasingBrowserState();
}

class _PurchasingBrowserState extends State<_PurchasingBrowser> {
  final _search = TextEditingController();
  bool _orders = false;
  int _page = 0;
  static const int _pageSize = 30;
  late Future<List<QueryRow>> _rows;
  late Future<List<QueryRow>> _receipts;
  bool _retryingReceipt = false;

  Future<void> _retryReceipt(String key) async {
    if (_retryingReceipt || !widget.canReceive) return;
    setState(() => _retryingReceipt = true);
    try {
      await widget.database.customStatement(
        '''
        UPDATE sync_outbox_entries
        SET status = 'retry', next_attempt_at = NULL,
            updated_at = ?
        WHERE idempotency_key = ?
          AND event_type = 'goods_receipt.create'
          AND status = 'retry'
      ''',
        <Object?>[DateTime.now().millisecondsSinceEpoch ~/ 1000, key],
      );
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(
            content: Text('Receipt is ready for the next synchronization.'),
          ),
        );
      }
    } catch (error) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text('Unable to retry receipt: $error')),
        );
      }
    } finally {
      if (mounted) {
        setState(() {
          _retryingReceipt = false;
          _refresh();
        });
      }
    }
  }

  @override
  void initState() {
    super.initState();
    _refresh();
  }

  void _refresh() {
    _rows = _load();
    _receipts = widget.database.customSelect('''
      SELECT idempotency_key, status, attempt_count, last_error, created_at
      FROM sync_outbox_entries
      WHERE event_type = 'goods_receipt.create'
      ORDER BY created_at DESC, idempotency_key DESC
      LIMIT 30
    ''').get();
  }

  Future<List<QueryRow>> _load() {
    final pattern =
        '%${_search.text.trim().replaceAll('!', '!!').replaceAll('%', '!%').replaceAll('_', '!_')}%';
    final sql = _orders
        ? '''
          SELECT p.id, p.number AS title, p.status AS subtitle,
                 p.grand_total AS amount, p.currency,
                 p.order_date, p.expected_date, p.lines_json,
                 COALESCE(s.name, 'Unknown supplier') AS supplier
          FROM local_purchase_orders p
          LEFT JOIN local_suppliers s ON s.id = p.supplier_id
          WHERE p.is_deleted = 0
            AND (p.number LIKE ? ESCAPE '!' OR
                 s.name LIKE ? ESCAPE '!')
          ORDER BY p.order_date DESC, p.id DESC
          LIMIT ? OFFSET ?
          '''
        : '''
          SELECT id, name AS title, COALESCE(code, '') AS subtitle,
                 phone, contact_person, is_active
          FROM local_suppliers
          WHERE is_deleted = 0
            AND (name LIKE ? ESCAPE '!' OR
                 COALESCE(code, '') LIKE ? ESCAPE '!' OR
                 COALESCE(phone, '') LIKE ? ESCAPE '!')
          ORDER BY name COLLATE NOCASE, id
          LIMIT ? OFFSET ?
          ''';
    return widget.database
        .customSelect(
          sql,
          variables: <Variable<Object>>[
            Variable<String>(pattern),
            Variable<String>(pattern),
            if (!_orders) Variable<String>(pattern),
            Variable<int>(_pageSize + 1),
            Variable<int>(_page * _pageSize),
          ],
        )
        .get();
  }

  void _change({bool? orders}) {
    setState(() {
      if (orders != null) _orders = orders;
      _page = 0;
      _refresh();
    });
  }

  @override
  void dispose() {
    _search.dispose();
    super.dispose();
  }

  void _details(QueryRow row) {
    final lines = _orders
        ? (jsonDecode(row.read<String>('lines_json')) as List<dynamic>)
        : <dynamic>[];
    final receiving = _orders
        ? PurchaseReceivingSummary.fromLines(lines)
        : null;
    showModalBottomSheet<void>(
      context: context,
      isScrollControlled: true,
      showDragHandle: true,
      builder: (context) => SafeArea(
        child: Padding(
          padding: const EdgeInsets.all(20),
          child: ListView(
            shrinkWrap: true,
            children: <Widget>[
              Text(
                row.read<String>('title'),
                style: Theme.of(context).textTheme.titleLarge,
              ),
              const SizedBox(height: 12),
              if (_orders) ...<Widget>[
                Text('Supplier: ${row.read<String>('supplier')}'),
                Text('Status: ${row.read<String>('subtitle')}'),
                Text(
                  'Total: ${row.read<String>('amount')} ${row.read<String>('currency')}',
                ),
                Text(
                  'Order date: ${row.readNullable<String>('order_date') ?? '—'}',
                ),
                Text(
                  'Expected: ${row.readNullable<String>('expected_date') ?? '—'}',
                ),
                const Divider(),
                if (receiving != null) ...<Widget>[
                  Text('Ordered quantity: ${receiving.ordered.compact}'),
                  Text('Received quantity: ${receiving.received.compact}'),
                  Text(
                    'Outstanding quantity: ${receiving.outstanding.compact}',
                  ),
                  Text('Lines awaiting receipt: ${receiving.linesOutstanding}'),
                  if (receiving.overReceived.isPositive)
                    Text(
                      'Over-received quantity: ${receiving.overReceived.compact}',
                    ),
                  const SizedBox(height: 8),
                ],
                Text(
                  'Order lines',
                  style: Theme.of(context).textTheme.titleMedium,
                ),
                if (widget.canReceive &&
                    lines.isNotEmpty &&
                    (row.read<String>('subtitle') == 'approved' ||
                        row.read<String>('subtitle') == 'partially_received'))
                  Padding(
                    padding: const EdgeInsets.symmetric(vertical: 8),
                    child: OutlinedButton.icon(
                      onPressed: () async {
                        await Navigator.of(context).push(
                          MaterialPageRoute<void>(
                            builder: (_) => GoodsReceiptWorksheet(
                              database: widget.database,
                              purchaseOrderId: row.read<String>('id'),
                              orderNumber: row.read<String>('title'),
                              orderStatus: row.read<String>('subtitle'),
                              lines: lines,
                            ),
                          ),
                        );
                        if (mounted) setState(_refresh);
                      },
                      icon: const Icon(Icons.inventory_outlined),
                      label: const Text('Open receiving worksheet'),
                    ),
                  ),
                if (lines.isEmpty) const Text('No lines synced.'),
                for (final raw in lines)
                  if (raw is Map)
                    ListTile(
                      dense: true,
                      title: Text(
                        raw['description']?.toString() ??
                            raw['medicine_id']?.toString() ??
                            'Medicine',
                      ),
                      subtitle: Text(
                        'Ordered: ${raw['ordered_quantity'] ?? '0'}  •  Received: ${raw['received_quantity'] ?? '0'}',
                      ),
                      trailing: Text(raw['line_total']?.toString() ?? '0'),
                    ),
              ] else ...<Widget>[
                Text('Code: ${row.read<String>('subtitle')}'),
                Text('Phone: ${row.readNullable<String>('phone') ?? '—'}'),
                Text(
                  'Contact: ${row.readNullable<String>('contact_person') ?? '—'}',
                ),
                Text(
                  row.read<int>('is_active') == 1
                      ? 'Active supplier'
                      : 'Inactive supplier',
                ),
              ],
              const SizedBox(height: 12),
              const Text(
                'Purchase orders and stock reflect the last completed server pull. '
                'Queued receipts do not update stock until the server accepts them and inventory is synchronized.',
              ),
            ],
          ),
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final ModuleStrings strings = ModuleStrings.of(context);
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: <Widget>[
        Text(
          strings.purchasing,
          style: Theme.of(context).textTheme.headlineSmall,
        ),
        const SizedBox(height: 6),
        Text(strings.purchasingSubtitle),
        Align(
          alignment: Alignment.centerRight,
          child: TextButton.icon(
            onPressed: () => setState(_refresh),
            icon: const Icon(Icons.refresh),
            label: Text(strings.refreshPurchasing),
          ),
        ),
        if (_orders)
          FutureBuilder<List<QueryRow>>(
            future: _receipts,
            builder: (context, snapshot) {
              if (snapshot.hasError) {
                return Text(
                  'Unable to load queued receipts: ${snapshot.error}',
                );
              }
              if (!snapshot.hasData) {
                return const LinearProgressIndicator();
              }
              final receipts = snapshot.data!;
              if (receipts.isEmpty) {
                return const Text(
                  'No goods receipts awaiting synchronization.',
                );
              }
              return ExpansionTile(
                title: Text('Offline goods receipts (${receipts.length})'),
                subtitle: const Text(
                  'Pending receipts do not change stock until server posting.',
                ),
                children: <Widget>[
                  for (final receipt in receipts)
                    ListTile(
                      dense: true,
                      title: Text(
                        'Receipt ${receipt.read<String>('idempotency_key')}',
                      ),
                      trailing:
                          widget.canReceive &&
                              receipt.read<String>('status') == 'retry'
                          ? IconButton(
                              tooltip: 'Retry on next sync',
                              icon: const Icon(Icons.refresh),
                              onPressed: _retryingReceipt
                                  ? null
                                  : () => _retryReceipt(
                                      receipt.read<String>('idempotency_key'),
                                    ),
                            )
                          : null,
                      subtitle: Text(
                        'Status: ${receipt.read<String>('status')} • '
                        'Attempts: ${receipt.read<int>('attempt_count')}'
                        '${receipt.readNullable<String>('last_error') == null ? '' : ' • ${receipt.readNullable<String>('last_error')}'}',
                      ),
                    ),
                  TextButton.icon(
                    onPressed: () => setState(_refresh),
                    icon: const Icon(Icons.refresh),
                    label: const Text('Refresh queue'),
                  ),
                ],
              );
            },
          ),
        const SizedBox(height: 12),
        SegmentedButton<bool>(
          segments: <ButtonSegment<bool>>[
            ButtonSegment(
              value: false,
              label: Text(strings.suppliers),
              icon: Icon(Icons.local_shipping_outlined),
            ),
            ButtonSegment(
              value: true,
              label: Text(strings.orders),
              icon: Icon(Icons.receipt_long_outlined),
            ),
          ],
          selected: <bool>{_orders},
          onSelectionChanged: (values) => _change(orders: values.first),
        ),
        const SizedBox(height: 12),
        TextField(
          controller: _search,
          decoration: InputDecoration(
            prefixIcon: const Icon(Icons.search),
            hintText: _orders ? strings.searchOrder : strings.searchSupplier,
            border: const OutlineInputBorder(),
          ),
          onChanged: (_) => _change(),
        ),
        const SizedBox(height: 12),
        FutureBuilder<List<QueryRow>>(
          future: _rows,
          builder: (context, snapshot) {
            if (snapshot.hasError) {
              return Text(
                'Unable to read offline purchasing records: ${snapshot.error}',
              );
            }
            if (!snapshot.hasData) {
              return const Center(child: CircularProgressIndicator());
            }
            final all = snapshot.data!;
            final hasMore = all.length > _pageSize;
            final rows = all.take(_pageSize).toList();
            return Column(
              children: <Widget>[
                if (rows.isEmpty)
                  const Padding(
                    padding: EdgeInsets.all(20),
                    child: Text(
                      'No synced records found. Connect and synchronize first.',
                    ),
                  ),
                for (final row in rows)
                  Card(
                    child: ListTile(
                      title: Text(row.read<String>('title')),
                      subtitle: Text(
                        _orders
                            ? '${row.read<String>('supplier')} • ${row.read<String>('subtitle')}'
                            : row.read<String>('subtitle'),
                      ),
                      trailing: _orders
                          ? Text(
                              '${row.read<String>('amount')} ${row.read<String>('currency')}',
                            )
                          : const Icon(Icons.chevron_right),
                      onTap: () => _details(row),
                    ),
                  ),
                Row(
                  mainAxisAlignment: MainAxisAlignment.spaceBetween,
                  children: <Widget>[
                    Text('Page ${_page + 1}'),
                    Row(
                      children: <Widget>[
                        IconButton(
                          tooltip: 'Previous page',
                          onPressed: _page == 0
                              ? null
                              : () {
                                  setState(() {
                                    _page--;
                                    _refresh();
                                  });
                                },
                          icon: const Icon(Icons.chevron_left),
                        ),
                        IconButton(
                          tooltip: 'Next page',
                          onPressed: hasMore
                              ? () {
                                  setState(() {
                                    _page++;
                                    _refresh();
                                  });
                                }
                              : null,
                          icon: const Icon(Icons.chevron_right),
                        ),
                      ],
                    ),
                  ],
                ),
              ],
            );
          },
        ),
      ],
    );
  }
}
