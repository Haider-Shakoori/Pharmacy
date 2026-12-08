import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_providers.dart';
import 'package:businessos_pharmacy/core/database/database_providers.dart';
import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_engine.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_repository.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_transport.dart';
import 'package:businessos_pharmacy/features/catalog/data/inventory_workspace_repository.dart';
import 'package:businessos_pharmacy/features/catalog/data/native_stock_transfer_api.dart';
import 'package:businessos_pharmacy/features/finance/data/mobile_payment_queue.dart';
import 'package:businessos_pharmacy/features/medicines/presentation/medicine_ui_strings.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:http/http.dart' as http;
import 'package:uuid/uuid.dart';

class NativeStockTransferWorkspace extends ConsumerWidget {
  const NativeStockTransferWorkspace({required this.user, super.key});
  final MobileRegistration user;
  @override
  Widget build(BuildContext context, WidgetRef ref) => ref
      .watch(pharmacyDatabaseProvider)
      .when(
        loading: () => const LinearProgressIndicator(),
        error: (_, _) => Text(
          medicineText(
            context,
            'Unable to load local stock',
            'موجودی محلی در دسترس نیست',
            'ځايي زېرمه نشته',
          ),
        ),
        data: (db) =>
            _TransferBody(key: ValueKey((db, user.userId)), db: db, user: user),
      );
}

class _TransferBody extends ConsumerStatefulWidget {
  const _TransferBody({required this.db, required this.user, super.key});
  final PharmacyDatabase db;
  final MobileRegistration user;
  @override
  ConsumerState<_TransferBody> createState() => _TransferBodyState();
}

class _TransferBodyState extends ConsumerState<_TransferBody> {
  late Future<Map<String, String>> locations;
  late Future<InventoryBatchPage> batches;
  String? source, destination;
  String search = '';
  int page = 0;
  bool busy = false;
  DateTime? postedAt;
  String t(String en, String fa, String ps) =>
      medicineText(context, en, fa, ps);
  @override
  void initState() {
    super.initState();
    locations = MobilePaymentQueue(widget.db).locations();
    _load();
  }

  void _load() {
    batches = InventoryWorkspaceRepository(widget.db)
        .load(location: source, search: search, page: page);
  }

  Future<void> _post(InventoryBatchView batch) async {
    if (busy ||
        destination == null ||
        source == null ||
        batch.location != source ||
        MobileSyncEngine.isRunning) {
      return;
    }
    setState(() => busy = true);
    final client = http.Client();
    try {
      final repo = MobileSyncRepository(widget.db);
      final status = await repo.status();
      if (status.pending > 0 || status.rejected > 0) {
        throw StateError('Resolve pending and rejected transactions first.');
      }
      if (postedAt != null &&
          (status.lastSyncedAt == null ||
              !status.lastSyncedAt!.isAfter(postedAt!))) {
        throw StateError(
          'Synchronize after the previous transfer before continuing.',
        );
      }
      var quantity = '', reason = '';
      if (!mounted) return;
      final approved = await showDialog<bool>(
        context: context,
        builder: (ctx) => AlertDialog(
          title: Text(t('Review transfer', 'بررسی انتقال', 'لېږد وګورئ')),
          content: SingleChildScrollView(
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                Text(
                  '${batch.medicine} · ${batch.number} · ${batch.quantity.compact} ${batch.unit}',
                ),
                Text(
                  t(
                    'Confirm physical stock is ready to move. The server posts both movements together.',
                    'آمادگی انتقال فزیکی را تایید کنید. سرور هر دو حرکت را یکجا ثبت می‌کند.',
                    'فزیکي زېرمه د لېږد لپاره تایید کړئ. سرور دواړه حرکتونه یوځای ثبتوي.',
                  ),
                ),
                TextFormField(
                  keyboardType: const TextInputType.numberWithOptions(
                    decimal: true,
                  ),
                  onChanged: (v) => quantity = v,
                  decoration: InputDecoration(
                    labelText: t('Quantity', 'مقدار', 'اندازه'),
                  ),
                ),
                TextFormField(
                  maxLength: 200,
                  onChanged: (v) => reason = v,
                  decoration: InputDecoration(
                    labelText: t('Reason', 'دلیل', 'دلیل'),
                  ),
                ),
              ],
            ),
          ),
          actions: [
            TextButton(
              onPressed: () => Navigator.pop(ctx, false),
              child: Text(MaterialLocalizations.of(ctx).cancelButtonLabel),
            ),
            FilledButton(
              onPressed: () => Navigator.pop(ctx, true),
              child: Text(t('Transfer online', 'انتقال آنلاین', 'آنلاین لېږد')),
            ),
          ],
        ),
      );
      if (approved != true || !mounted) return;
      final current = await ref
          .read(mobileRegistrationRepositoryProvider)
          .load();
      final fresh = await repo.status();
      if (current == null ||
          current.tenantId != widget.user.tenantId ||
          current.userId != widget.user.userId ||
          current.activationId != widget.user.activationId ||
          fresh.pending > 0 ||
          fresh.rejected > 0 ||
          MobileSyncEngine.isRunning) {
        throw StateError('Registration or synchronization state changed.');
      }
      postedAt = DateTime.now();
      await NativeStockTransferApi(HttpMobileSyncTransport(client)).post(
        user: current,
        key: const Uuid().v4(),
        batch: batch,
        destination: destination!,
        quantity: quantity,
        reason: reason,
      );
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            content: Text(
              t(
                'Transfer accepted. Synchronize to refresh both locations.',
                'انتقال تایید شد؛ برای تازه کردن هر دو محل همگام کنید.',
                'لېږد تایید شو؛ دواړه ځایونه همغږي کړئ.',
              ),
            ),
          ),
        );
      }
    } catch (error) {
      if (mounted) {
        ScaffoldMessenger.of(context)
            .showSnackBar(SnackBar(content: Text(error.toString())));
      }
    } finally {
      client.close();
      if (mounted) setState(() => busy = false);
    }
  }

  @override
  Widget build(BuildContext context) => FutureBuilder<Map<String, String>>(
    future: locations,
    builder: (context, s) {
      if (s.hasError) {
        return Text(
          t(
            'Unable to load locations',
            'محل‌ها در دسترس نیستند',
            'ځایونه نشته',
          ),
        );
      }
      if (!s.hasData) return const LinearProgressIndicator();
      final choices = s.data!;
      if (choices.length < 2) {
        return Text(
          t(
            'Two active stock locations are required.',
            'دو محل ذخیره فعال لازم است.',
            'دوه فعال د زېرمې ځایونه اړین دي.',
          ),
        );
      }
      return Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text(
            t(
              'Online transfer; synchronize all devices first.',
              'انتقال آنلاین؛ ابتدا همه دستگاه‌ها را همگام کنید.',
              'آنلاین لېږد؛ لومړی ټولې وسیلې همغږي کړئ.',
            ),
          ),
          DropdownButtonFormField<String>(
            initialValue: source,
            isExpanded: true,
            decoration: InputDecoration(
              labelText: t('Source', 'مبدا', 'سرچینه'),
            ),
            items: [
              for (final e in choices.entries)
                DropdownMenuItem(
                  value: e.key,
                  child: Text(e.value, overflow: TextOverflow.ellipsis),
                ),
            ],
            onChanged: busy
                ? null
                : (v) => setState(() {
                    source = v;
                    if (destination == source) destination = null;
                    page = 0;
                    _load();
                  }),
          ),
          DropdownButtonFormField<String>(
            key: ValueKey(source),
            initialValue: destination,
            isExpanded: true,
            decoration: InputDecoration(
              labelText: t('Destination', 'مقصد', 'موخه'),
            ),
            items: [
              for (final e in choices.entries)
                if (e.key != source)
                  DropdownMenuItem(
                    value: e.key,
                    child: Text(e.value, overflow: TextOverflow.ellipsis),
                  ),
            ],
            onChanged: busy ? null : (v) => setState(() => destination = v),
          ),
          TextField(
            enabled: !busy,
            decoration: InputDecoration(
              labelText: t(
                'Search medicine or batch',
                'جستجوی دوا یا بچ',
                'درمل یا بسته ولټوئ',
              ),
            ),
            onSubmitted: (v) => setState(() {
              search = v;
              page = 0;
              _load();
            }),
          ),
          IconButton(
            onPressed: busy ? null : () => setState(_load),
            icon: const Icon(Icons.refresh),
          ),
          if (source != null)
            FutureBuilder<InventoryBatchPage>(
              future: batches,
              builder: (context, s) {
                if (s.hasError) {
                  return Text(
                    t(
                      'Unable to load batches',
                      'بچ‌ها در دسترس نیستند',
                      'بستې نشته',
                    ),
                  );
                }
                if (!s.hasData) return const LinearProgressIndicator();
                return Column(
                  children: [
                    for (final b in s.data!.rows)
                      if (b.status == 'active' &&
                          b.quantity.isPositive &&
                          b.band != InventoryExpiryBand.expired)
                        ListTile(
                          title: Text('${b.medicine} · ${b.number}'),
                          subtitle: Text('${b.quantity.compact} ${b.unit}'),
                          trailing: IconButton(
                            tooltip: t('Transfer', 'انتقال', 'لېږد'),
                            icon: const Icon(Icons.swap_horiz),
                            onPressed: busy || destination == null
                                ? null
                                : () => _post(b),
                          ),
                        ),
                    Wrap(
                      children: [
                        IconButton(
                          onPressed: busy || page == 0
                              ? null
                              : () => setState(() {
                                  page--;
                                  _load();
                                }),
                          icon: const Icon(Icons.chevron_left),
                        ),
                        IconButton(
                          onPressed: busy || !s.data!.hasNext
                              ? null
                              : () => setState(() {
                                  page++;
                                  _load();
                                }),
                          icon: const Icon(Icons.chevron_right),
                        ),
                      ],
                    ),
                  ],
                );
              },
            ),
        ],
      );
    },
  );
}
