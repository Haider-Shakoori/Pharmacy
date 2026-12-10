import 'dart:async';
import 'dart:convert';

import 'package:businessos_pharmacy/core/auth/mobile_registration_providers.dart';
import 'package:businessos_pharmacy/core/database/database_providers.dart';
import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/errors/app_error_boundary.dart';
import 'package:businessos_pharmacy/core/errors/app_error_view.dart';
import 'package:businessos_pharmacy/core/errors/app_failures.dart';
import 'package:businessos_pharmacy/core/licensing/offline_lease_authorizer.dart';
import 'package:businessos_pharmacy/core/localization/module_strings.dart';
import 'package:businessos_pharmacy/core/theme/darmaltoon_widgets.dart';
import 'package:businessos_pharmacy/features/medicines/presentation/medicine_ui_strings.dart';
import 'package:businessos_pharmacy/features/purchasing/data/purchase_receiving_summary.dart';
import 'package:businessos_pharmacy/features/purchasing/presentation/goods_receipt_worksheet.dart';
import 'package:drift/drift.dart' hide Column;
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

class OfflinePurchasingPanel extends ConsumerWidget {
  const OfflinePurchasingPanel({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final s = ModuleStrings.of(context);
    return ref
        .watch(mobileRegistrationProvider)
        .when(
          loading: () => const LinearProgressIndicator(),
          error: (_, _) => Text(s.registerToViewStock),
          data: (user) {
            if (user == null) return Text(s.registerToViewStock);
            if (!user.permissions.any(
              (p) => ['purchases.manage', 'inventory.manage'].contains(p),
            )) {
              return Text(s.stockNotPermitted);
            }
            return ref
                .watch(pharmacyDatabaseProvider)
                .when(
                  loading: () => const LinearProgressIndicator(),
                  error: (_, _) => Text(s.stockNotPermitted),
                  data: (db) {
                    final registrationRepository = ref.read(
                      mobileRegistrationRepositoryProvider,
                    );
                    return _PurchasingBrowser(
                      key: ValueKey((db, user.userId)),
                      database: db,
                      canReceive: user.permissions.contains('purchases.manage'),
                      authorize: () async {
                        final current = await registrationRepository.load();
                        if (current == null ||
                            current.tenantId != user.tenantId ||
                            current.userId != user.userId ||
                            !current.permissions.contains('purchases.manage')) {
                          throw StateError(
                            'Purchasing authorization has changed.',
                          );
                        }
                        await OfflineLeaseAuthorizer(
                          database: db,
                          registrationRepository: registrationRepository,
                        ).assertCanTransact();
                        final verified = await registrationRepository.load();
                        if (verified == null ||
                            verified.tenantId != user.tenantId ||
                            verified.userId != user.userId ||
                            !verified.permissions.contains(
                              'purchases.manage',
                            )) {
                          throw StateError(
                            'Purchasing authorization has changed.',
                          );
                        }
                      },
                    );
                  },
                );
          },
        );
  }
}

class _PurchasingData {
  const _PurchasingData(
    this.orders,
    this.open,
    this.suppliers,
    this.queue,
    this.rows,
  );
  final int orders, open, suppliers, queue;
  final List<QueryRow> rows;
}

class _PurchasingBrowser extends StatefulWidget {
  const _PurchasingBrowser({
    required this.database,
    required this.canReceive,
    required this.authorize,
    super.key,
  });
  final PharmacyDatabase database;
  final bool canReceive;
  final Future<void> Function() authorize;
  @override
  State<_PurchasingBrowser> createState() => _PurchasingBrowserState();
}

class _PurchasingBrowserState extends State<_PurchasingBrowser> {
  final _search = TextEditingController();
  Timer? _debounce;
  int _tab = 0, _page = 0;
  bool _openOnly = false, _retrying = false;
  static const _pageSize = 30;
  late Future<_PurchasingData> _future;

  String _t(String en, String fa, String ps) =>
      medicineText(context, en, fa, ps);

  @override
  void initState() {
    super.initState();
    _reload();
  }

  @override
  void dispose() {
    _debounce?.cancel();
    _search.dispose();
    super.dispose();
  }

  void _reload() {
    _future = _load(_tab, _page, _search.text, _openOnly);
  }

  void _change(VoidCallback action) {
    _debounce?.cancel();
    setState(() {
      action();
      _page = 0;
      _reload();
    });
  }

  Future<_PurchasingData> _load(
    int tab,
    int page,
    String search,
    bool openOnly,
  ) async {
    final db = widget.database;
    Future<int> count(String sql) async =>
        (await db.customSelect(sql).getSingle()).read<int>('n');
    final orders = await count(
      'SELECT COUNT(*) AS n FROM local_purchase_orders WHERE is_deleted = 0',
    );
    final open = await count(
      "SELECT COUNT(*) AS n FROM local_purchase_orders WHERE is_deleted = 0 AND status IN ('approved','partially_received')",
    );
    final suppliers = await count(
      'SELECT COUNT(*) AS n FROM local_suppliers WHERE is_deleted = 0',
    );
    final queue = await count(
      "SELECT COUNT(*) AS n FROM sync_outbox_entries WHERE event_type = 'goods_receipt.create'",
    );
    final pattern =
        '%${search.trim().replaceAll('!', '!!').replaceAll('%', '!%').replaceAll('_', '!_')}%';
    final sql = switch (tab) {
      0 =>
        """
        SELECT p.id, p.number AS title, p.status AS subtitle, p.grand_total AS amount, p.currency,
               p.order_date, p.expected_date, p.lines_json, COALESCE(s.name,p.supplier_id) AS supplier
        FROM local_purchase_orders p LEFT JOIN local_suppliers s ON s.id = p.supplier_id AND s.is_deleted = 0
        WHERE p.is_deleted = 0 AND (p.number LIKE ? ESCAPE '!' OR COALESCE(s.name,p.supplier_id) LIKE ? ESCAPE '!')
        ${openOnly ? "AND p.status IN ('approved','partially_received')" : ''}
        ORDER BY p.order_date DESC,p.id DESC LIMIT ? OFFSET ?
      """,
      1 =>
        """
        SELECT id,name AS title,COALESCE(code,'') AS subtitle,phone,contact_person,is_active
        FROM local_suppliers WHERE is_deleted = 0 AND (name LIKE ? ESCAPE '!' OR
          COALESCE(code,'') LIKE ? ESCAPE '!' OR COALESCE(phone,'') LIKE ? ESCAPE '!')
        ORDER BY name COLLATE NOCASE,id LIMIT ? OFFSET ?
      """,
      _ =>
        """
        SELECT idempotency_key,status,attempt_count,last_error,created_at,payload_json
        FROM sync_outbox_entries WHERE event_type = 'goods_receipt.create'
        ORDER BY created_at DESC,idempotency_key DESC LIMIT ? OFFSET ?
      """,
    };
    final rows = await db
        .customSelect(
          sql,
          variables: [
            if (tab < 2) ...[
              Variable<String>(pattern),
              Variable<String>(pattern),
            ],
            if (tab == 1) Variable<String>(pattern),
            Variable<int>(_pageSize + 1),
            Variable<int>(page * _pageSize),
          ],
        )
        .get();
    return _PurchasingData(orders, open, suppliers, queue, rows);
  }

  Future<void> _retry(String key) async {
    if (_retrying || !widget.canReceive) return;
    setState(() => _retrying = true);
    try {
      await widget.authorize();
      await widget.database.customStatement(
        """
        UPDATE sync_outbox_entries SET next_attempt_at = NULL, updated_at = ?
        WHERE idempotency_key = ? AND event_type = 'goods_receipt.create' AND status = 'retry'
      """,
        [DateTime.now().millisecondsSinceEpoch ~/ 1000, key],
      );
    } catch (error) {
      reportAppFailure(FailureArea.purchasing, error);
      if (mounted) {
        ScaffoldMessenger.maybeOf(context)?.showSnackBar(
          SnackBar(
            content: Text(failureMessage(context, classifyFailure(error))),
          ),
        );
      }
    } finally {
      if (mounted) {
        setState(() {
          _retrying = false;
          _reload();
        });
      }
    }
  }

  String _status(String raw) => switch (raw) {
    'approved' => _t('Approved', 'تأیید شده', 'تایید شوی'),
    'partially_received' => _t(
      'Partially received',
      'قسمتاً دریافت شده',
      'یوه برخه ترلاسه شوې',
    ),
    'received' => _t('Received', 'دریافت شده', 'ترلاسه شوی'),
    'draft' => _t('Draft', 'پیش‌نویس', 'مسوده'),
    'pending' => _t('Pending', 'در انتظار', 'په تمه'),
    'retry' => _t('Retry', 'تلاش مجدد', 'بیا هڅه'),
    'sending' => _t('Sending', 'در حال ارسال', 'لېږل کېږي'),
    'rejected' => _t('Rejected', 'رد شده', 'رد شوی'),
    _ => raw,
  };

  Future<void> _order(QueryRow row) async {
    try {
      final raw = jsonDecode(row.read<String>('lines_json'));
      if (raw is! List || raw.any((line) => line is! Map)) {
        throw const FormatException('Invalid cached order lines.');
      }
      final summary = PurchaseReceivingSummary.fromLines(raw);
      final status = row.read<String>('subtitle');
      final canReceive =
          widget.canReceive &&
          ['approved', 'partially_received'].contains(status) &&
          summary.linesOutstanding > 0;
      await showModalBottomSheet<void>(
        context: context,
        isScrollControlled: true,
        showDragHandle: true,
        builder: (sheet) => SafeArea(
          child: ListView(
            shrinkWrap: true,
            padding: const EdgeInsets.all(16),
            children: [
              Text(
                row.read<String>('title'),
                style: Theme.of(sheet).textTheme.titleLarge,
              ),
              Text(row.read<String>('supplier')),
              Text(_status(status)),
              Text(
                '${row.read<String>('currency')} ${row.read<String>('amount')}',
              ),
              Text(
                '${_t('Order date', 'تاریخ سفارش', 'د غوښتنې نېټه')}: ${row.readNullable<String>('order_date') ?? '—'}',
              ),
              Text(
                '${_t('Expected', 'تاریخ متوقع', 'تمه')}: ${row.readNullable<String>('expected_date') ?? '—'}',
              ),
              const Divider(),
              Text(
                '${_t('Lines awaiting receipt', 'اقلام در انتظار دریافت', 'د ترلاسه کولو په تمه کرښې')}: ${summary.linesOutstanding}',
              ),
              if (canReceive)
                FilledButton.icon(
                  onPressed: () async {
                    Navigator.pop(sheet);
                    if (!mounted) return;
                    await Navigator.of(context).push(
                      MaterialPageRoute<void>(
                        builder: (_) => GoodsReceiptWorksheet(
                          database: widget.database,
                          purchaseOrderId: row.read<String>('id'),
                          orderNumber: row.read<String>('title'),
                          orderStatus: status,
                          lines: raw,
                          authorize: widget.authorize,
                        ),
                      ),
                    );
                    if (mounted) setState(_reload);
                  },
                  icon: const Icon(Icons.inventory_2_outlined),
                  label: Text(
                    _t(
                      'Open receiving worksheet',
                      'فورم دریافت',
                      'د ترلاسه کولو فورمه',
                    ),
                  ),
                ),
              for (final line in raw.cast<Map<dynamic, dynamic>>())
                DarmaltoonCard(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        line['description']?.toString() ??
                            line['medicine_id']?.toString() ??
                            '—',
                        style: const TextStyle(fontWeight: FontWeight.w700),
                      ),
                      Text(
                        '${_t('Ordered', 'سفارش', 'غوښتل شوي')}: ${line['ordered_quantity'] ?? '0'} · ${_t('Received', 'دریافت', 'ترلاسه شوي')}: ${line['received_quantity'] ?? '0'}',
                      ),
                    ],
                  ),
                ),
            ],
          ),
        ),
      );
    } catch (error) {
      reportAppFailure(FailureArea.purchasing, error);
      if (mounted) {
        ScaffoldMessenger.maybeOf(context)?.showSnackBar(
          SnackBar(
            content: Text(failureMessage(context, classifyFailure(error))),
          ),
        );
      }
    }
  }

  void _supplier(QueryRow row) {
    showModalBottomSheet<void>(
      context: context,
      showDragHandle: true,
      builder: (_) => SafeArea(
        child: Padding(
          padding: const EdgeInsets.all(16),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Text(
                row.read<String>('title'),
                style: Theme.of(context).textTheme.titleLarge,
              ),
              Text(row.read<String>('subtitle')),
              Text(row.readNullable<String>('phone') ?? '—'),
              Text(row.readNullable<String>('contact_person') ?? '—'),
              Text(
                row.read<int>('is_active') == 1
                    ? _t('Active', 'فعال', 'فعال')
                    : _t('Inactive', 'غیرفعال', 'غیرفعال'),
              ),
            ],
          ),
        ),
      ),
    );
  }

  String _receiptOrder(QueryRow row) {
    try {
      final data = jsonDecode(row.read<String>('payload_json'));
      return data is Map ? data['purchase_order_id']?.toString() ?? '—' : '—';
    } catch (_) {
      return '—';
    }
  }

  @override
  Widget build(BuildContext context) {
    final s = ModuleStrings.of(context);
    return FutureBuilder<_PurchasingData>(
      future: _future,
      builder: (context, snapshot) {
        final data = snapshot.connectionState == ConnectionState.done
            ? snapshot.data
            : null;
        return Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Row(
              children: [
                Expanded(
                  child: Text(
                    s.modulePurchases,
                    style: Theme.of(context).textTheme.headlineSmall
                        ?.copyWith(fontWeight: FontWeight.w800),
                  ),
                ),
                IconButton(
                  tooltip: s.refresh,
                  onPressed: () => setState(_reload),
                  icon: const Icon(Icons.refresh),
                ),
              ],
            ),
            Text(
              _t(
                'Cached purchase orders and suppliers. Receipts update stock only after server posting and synchronization.',
                'سفارش‌ها و تأمین‌کنندگان محلی؛ موجودی پس از ثبت رسید در سرور و همگام‌سازی تغییر می‌کند.',
                'ځايي غوښتنې او عرضه کوونکي؛ زېرمه یوازې د سرور له ثبت او همغږۍ وروسته بدلېږي.',
              ),
            ),
            Wrap(
              spacing: 8,
              runSpacing: 4,
              children: [
                for (final (i, label, count) in [
                  (0, _t('Orders', 'سفارش‌ها', 'غوښتنې'), data?.orders),
                  (1, s.moduleSuppliers, data?.suppliers),
                  (
                    2,
                    _t('Receipt queue', 'صف رسیدها', 'د رسیدونو کتار'),
                    data?.queue,
                  ),
                ])
                  ChoiceChip(
                    label: Text('$label${count == null ? '' : ' $count'}'),
                    selected: _tab == i,
                    onSelected: (_) => _change(() => _tab = i),
                  ),
              ],
            ),
            if (_tab == 0)
              FilterChip(
                label: Text(
                  '${_t('Ready to receive', 'آماده دریافت', 'ترلاسه کولو ته چمتو')}${data == null ? '' : ' ${data.open}'}',
                ),
                selected: _openOnly,
                onSelected: (v) => _change(() => _openOnly = v),
              ),
            if (_tab < 2)
              TextField(
                controller: _search,
                decoration: InputDecoration(
                  prefixIcon: const Icon(Icons.search),
                  hintText: _tab == 0
                      ? _t(
                          'Search order or supplier',
                          'جستجوی سفارش یا تأمین‌کننده',
                          'غوښتنه یا عرضه کوونکی ولټوئ',
                        )
                      : _t(
                          'Search supplier, code or phone',
                          'جستجوی نام، کود یا شماره',
                          'نوم، کوډ یا شمېره ولټوئ',
                        ),
                ),
                onChanged: (_) {
                  _debounce?.cancel();
                  _debounce = Timer(const Duration(milliseconds: 250), () {
                    if (mounted) _change(() {});
                  });
                },
                onSubmitted: (_) => _change(() {}),
              ),
            const SizedBox(height: 8),
            if (snapshot.connectionState != ConnectionState.done)
              const LinearProgressIndicator()
            else if (snapshot.hasError)
              Text(
                _t(
                  'Unable to load purchasing data. Refresh to retry.',
                  'بارگیری خریدها ناکام شد؛ دوباره تلاش کنید.',
                  'پېرودنې پورته نه شوې؛ بیا هڅه وکړئ.',
                ),
              )
            else if (data != null) ...[
              if (data.rows.isEmpty)
                Text(
                  _t(
                    'No matching local records',
                    'سوابق محلی یافت نشد',
                    'ځايي سوابق ونه موندل شول',
                  ),
                ),
              for (final row in data.rows.take(_pageSize))
                if (_tab == 2)
                  DarmaltoonCard(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(
                          '${_t('Order', 'سفارش', 'غوښتنه')}: ${_receiptOrder(row)}',
                          style: const TextStyle(fontWeight: FontWeight.w800),
                        ),
                        Text(_status(row.read<String>('status'))),
                        Text(
                          '${_t('Attempts', 'تلاش‌ها', 'هڅې')}: ${row.read<int>('attempt_count')}',
                        ),
                        if (row.readNullable<String>('last_error') != null)
                          Text(row.read<String>('last_error')),
                        if (widget.canReceive &&
                            row.read<String>('status') == 'retry')
                          TextButton(
                            onPressed: _retrying
                                ? null
                                : () => _retry(
                                    row.read<String>('idempotency_key'),
                                  ),
                            child: Text(
                              _t(
                                'Retry on next sync',
                                'تلاش در همگام‌سازی بعدی',
                                'په بله همغږۍ کې هڅه',
                              ),
                            ),
                          ),
                      ],
                    ),
                  )
                else
                  DarmaltoonCard(
                    padding: const EdgeInsets.all(4),
                    child: ListTile(
                      title: Text(row.read<String>('title')),
                      subtitle: Text(
                        _tab == 0
                            ? '${row.read<String>('supplier')} · ${_status(row.read<String>('subtitle'))}\n${row.read<String>('currency')} ${row.read<String>('amount')}'
                            : row.read<String>('subtitle'),
                      ),
                      trailing: const Icon(Icons.chevron_right),
                      onTap: () => _tab == 0 ? _order(row) : _supplier(row),
                    ),
                  ),
              Wrap(
                alignment: WrapAlignment.center,
                crossAxisAlignment: WrapCrossAlignment.center,
                children: [
                  IconButton(
                    tooltip: s.previousPage,
                    onPressed: _page == 0
                        ? null
                        : () => setState(() {
                            _page--;
                            _reload();
                          }),
                    icon: const Icon(Icons.chevron_left),
                  ),
                  Text(s.pageNumber(_page + 1)),
                  IconButton(
                    tooltip: s.nextPage,
                    onPressed: data.rows.length <= _pageSize
                        ? null
                        : () => setState(() {
                            _page++;
                            _reload();
                          }),
                    icon: const Icon(Icons.chevron_right),
                  ),
                ],
              ),
            ],
          ],
        );
      },
    );
  }
}
