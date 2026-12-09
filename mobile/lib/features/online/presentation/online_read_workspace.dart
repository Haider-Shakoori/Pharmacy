import 'package:businessos_pharmacy/core/errors/app_error_boundary.dart';
import 'package:businessos_pharmacy/core/errors/app_error_view.dart';
import 'package:businessos_pharmacy/core/errors/app_failures.dart';
import 'package:businessos_pharmacy/core/network/online_mobile_client.dart';
import 'package:flutter/material.dart';

/// Read-only operational projections. Never writes to a local pharmacy store.
class OnlineReadWorkspace extends StatefulWidget {
  const OnlineReadWorkspace({
    required this.connect,
    required this.branch,
    required this.location,
    required this.revision,
    required this.permissions,
    super.key,
  });

  final Future<OnlineMobileClient> Function() connect;
  final String branch;
  final String location;
  final String revision;
  final Set<String> permissions;

  @override
  State<OnlineReadWorkspace> createState() => _OnlineReadWorkspaceState();
}

class _OnlineReadWorkspaceState extends State<OnlineReadWorkspace> {
  Map<String, dynamic>? _data;
  String? _kind, _error;
  bool _busy = false;
  DateTime _from = DateTime.now();
  DateTime _to = DateTime.now();
  final _search = TextEditingController();

  String t(String en, String fa, String ps) => failureText(context, en, fa, ps);
  bool has(String permission) => widget.permissions.contains(permission);
  String _date(DateTime value) => value.toIso8601String().substring(0, 10);

  @override
  void dispose() {
    _search.dispose();
    super.dispose();
  }

  Future<void> _load(String kind, {String? after}) async {
    if (_busy || !mounted) return;
    setState(() {
      _busy = true;
      _error = null;
      _kind = kind;
      _data = null;
    });
    try {
      final client = await widget.connect();
      final value = ['stock', 'finance', 'transfers'].contains(kind)
          ? await client.workspace(
              kind: kind,
              branch: widget.branch,
              location: widget.location,
              revision: widget.revision,
              search: _search.text.trim(),
            )
          : await client.report(
              kind: kind == 'financial_report' ? 'finance' : kind,
              branch: widget.branch,
              location: widget.location,
              revision: widget.revision,
              from: _date(_from),
              to: _date(_to),
              after: after,
            );
      if (mounted) setState(() => _data = value);
    } on Object catch (error) {
      reportAppFailure(FailureArea.reports, error);
      if (mounted) {
        setState(
          () => _error = failureMessage(context, classifyFailure(error)),
        );
      }
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Widget _button(String kind, String label) => OutlinedButton(
    onPressed: _busy ? null : () => _load(kind),
    child: Text(label),
  );

  Future<void> _pick(bool start) async {
    final value = await showDatePicker(
      context: context,
      initialDate: start ? _from : _to,
      firstDate: DateTime(2000),
      lastDate: DateTime.now(),
    );
    if (value != null && mounted) {
      setState(() {
        if (start) {
          _from = value;
          if (_to.isBefore(value)) _to = value;
        } else {
          _to = value;
          if (_from.isAfter(value)) _from = value;
        }
        _data = null;
      });
    }
  }

  List<Widget> _rows(String field, List<String> keys) {
    final rows = _data?[field];
    if (rows is! List) return [];
    return [
      for (final row in rows.whereType<Map<String, dynamic>>())
        ListTile(
          title: Text(row[keys.first]?.toString() ?? '—'),
          subtitle: Text(
            keys.skip(1).map((key) => row[key]?.toString() ?? '—').join(' · '),
          ),
        ),
    ];
  }

  @override
  Widget build(BuildContext context) {
    final data = _data;
    return Scaffold(
      appBar: AppBar(
        title: Text(t('Online operations', 'عملیات آنلاین', 'انلاین چارې')),
      ),
      body: SafeArea(
        child: ListView(
          padding: const EdgeInsets.all(16),
          children: [
            Text(
              t(
                'Read only · Live server data',
                'فقط مشاهده · اطلاعات سرور',
                'یوازې لوستل · د سرور معلومات',
              ),
            ),
            if (has('inventory.adjust') ||
                (has('purchases.manage') && has('accounting.manage'))) ...[
              TextField(
                controller: _search,
                enabled: !_busy,
                decoration: InputDecoration(
                  labelText: t(
                    'Search stock or invoice',
                    'جستجوی موجودی یا فاکتور',
                    'زېرمه یا بل ولټوئ',
                  ),
                ),
              ),
              _button(
                'stock',
                t('Inventory and purchases', 'موجودی و خرید', 'زېرمه او پېرود'),
              ),
            ],
            if (has('accounting.manage') ||
                has('reports.view') ||
                has('daily_closing.perform') ||
                has('daily_closing.approve'))
              _button(
                'finance',
                t('Finance and closing', 'مالی و بستن روز', 'مالي او تړل'),
              ),
            if (widget.permissions.any(
              (permission) => permission.startsWith('transfers.'),
            ))
              _button(
                'transfers',
                t('Stock transfers', 'انتقال موجودی', 'د زېرمې لېږد'),
              ),
            if (has('reports.view')) ...[
              Wrap(
                spacing: 8,
                children: [
                  OutlinedButton(
                    onPressed: _busy ? null : () => _pick(true),
                    child: Text('${t('From', 'از', 'له')} ${_date(_from)}'),
                  ),
                  OutlinedButton(
                    onPressed: _busy ? null : () => _pick(false),
                    child: Text('${t('To', 'تا', 'تر')} ${_date(_to)}'),
                  ),
                ],
              ),
              Wrap(
                spacing: 8,
                children: [
                  _button('sales', t('Sales', 'فروش', 'پلور')),
                  _button('returns', t('Returns', 'برگشتی', 'بېرته ستنول')),
                  _button('purchases', t('Purchases', 'خرید', 'پېرود')),
                  _button(
                    'movements',
                    t('Movements', 'گردش موجودی', 'د زېرمې حرکت'),
                  ),
                  _button(
                    'financial_report',
                    t('Financial report', 'گزارش مالی', 'مالي راپور'),
                  ),
                ],
              ),
            ],
            if (_busy) const LinearProgressIndicator(),
            if (_error != null) Text(_error!),
            if (data != null) ...[
              const Divider(),
              if (_kind == 'stock') ...[
                Text(t('Stock batches', 'بچ‌های موجودی', 'د زېرمې بستې')),
                ..._rows('batches', [
                  'medicine',
                  'batch_number',
                  'available',
                  'expires_at',
                ]),
                Text(t('Purchase invoices', 'فاکتورهای خرید', 'د پېرود بلونه')),
                ..._rows('invoices', [
                  'number',
                  'total',
                  'paid',
                  'due',
                  'status',
                ]),
              ] else if (_kind == 'finance') ...[
                Text(t('Expenses', 'مصارف', 'لګښتونه')),
                ..._rows('expenses', ['expense_number', 'amount', 'status']),
                if (data['closing'] is Map<String, dynamic>)
                  Text(
                    '${t('Closing', 'بستن روز', 'تړل')}: ${(data['closing'] as Map<String, dynamic>)['status']}',
                  ),
                if (data['shift'] is Map<String, dynamic>)
                  Text(
                    '${t('Shift', 'شیفت', 'نوبت')}: ${(data['shift'] as Map<String, dynamic>)['status']}',
                  ),
              ] else if (_kind == 'transfers')
                ..._rows('items', [
                  'status',
                  'source_location_id',
                  'destination_location_id',
                ])
              else if (data['rows'] is List) ...[
                Text((data['columns'] as List? ?? []).join(' · ')),
                for (final row in (data['rows'] as List).whereType<Map<String, dynamic>>())
                  ListTile(
                    title: Text((row['values'] as List? ?? []).join(' · ')),
                  ),
                if (data['next_cursor'] is String)
                  OutlinedButton(
                    onPressed: _busy
                        ? null
                        : () => _load(
                            _kind!,
                            after: data['next_cursor'] as String,
                          ),
                    child: Text(t('Next page', 'صفحه بعد', 'بله پاڼه')),
                  ),
              ] else if (data['metrics'] is Map<String, dynamic>)
                for (final entry in (data['metrics'] as Map<String, dynamic>).entries)
                  ListTile(
                    title: Text(entry.key.toString()),
                    trailing: Text(entry.value.toString()),
                  ),
              if (data['has_more'] == true ||
                  data['batches_has_more'] == true ||
                  data['invoices_has_more'] == true ||
                  data['expenses_has_more'] == true)
                Text(
                  t(
                    'More records exist. Refine your search or date range.',
                    'سوابق بیشتری وجود دارد. جستجو یا تاریخ را محدود کنید.',
                    'نور ریکارډونه شته. لټون یا نېټه محدوده کړئ.',
                  ),
                ),
            ],
          ],
        ),
      ),
    );
  }
}
