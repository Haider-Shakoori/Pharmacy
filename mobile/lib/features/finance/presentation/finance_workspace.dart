import 'dart:async';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_providers.dart';
import 'package:businessos_pharmacy/core/database/database_providers.dart';
import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/decimal/fixed_decimal.dart';
import 'package:businessos_pharmacy/core/errors/app_error_boundary.dart';
import 'package:businessos_pharmacy/core/errors/app_error_view.dart';
import 'package:businessos_pharmacy/core/errors/app_failures.dart';
import 'package:businessos_pharmacy/core/licensing/offline_lease_authorizer.dart';
import 'package:businessos_pharmacy/core/localization/app_strings.dart';
import 'package:businessos_pharmacy/core/localization/module_strings.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_engine.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_repository.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_transport.dart';
import 'package:businessos_pharmacy/core/theme/app_theme.dart';
import 'package:businessos_pharmacy/core/theme/darmaltoon_widgets.dart';
import 'package:businessos_pharmacy/features/finance/data/finance_repository.dart';
import 'package:businessos_pharmacy/features/finance/data/mobile_payment_queue.dart';
import 'package:businessos_pharmacy/features/finance/data/mobile_payment_reversal_api.dart';
import 'package:businessos_pharmacy/features/finance/data/native_supplier_credit_api.dart';
import 'package:businessos_pharmacy/features/finance/presentation/mobile_payment_dialog.dart';
import 'package:businessos_pharmacy/features/medicines/presentation/medicine_ui_strings.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:http/http.dart' as http;
import 'package:url_launcher/url_launcher.dart';
import 'package:uuid/uuid.dart';

enum FinanceSection { customers, suppliers, overview }

class FinanceWorkspace extends ConsumerWidget {
  const FinanceWorkspace({required this.section, super.key});
  final FinanceSection section;
  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final a = AppStrings.of(context);
    return ref
        .watch(mobileRegistrationProvider)
        .when(
          loading: () => const LinearProgressIndicator(),
          error: (_, _) => Text(a.registrationRequired),
          data: (user) {
            if (user == null) return Text(a.registrationRequired);
            final permitted = switch (section) {
              FinanceSection.customers => user.permissions.any(
                (p) => ['customers.manage', 'pos.sell'].contains(p),
              ),
              FinanceSection.suppliers => user.permissions.any(
                (p) => ['purchases.manage', 'purchases.pay'].contains(p),
              ),
              FinanceSection.overview => user.permissions.contains(
                'accounting.manage',
              ),
            };
            if (!permitted) return Text(a.catalogPermissionDenied);
            return ref
                .watch(pharmacyDatabaseProvider)
                .when(
                  loading: () => const LinearProgressIndicator(),
                  error: (_, _) => Text(a.catalogPermissionDenied),
                  data: (db) => section == FinanceSection.overview
                      ? _FinanceOverview(
                          key: ValueKey((db, user.userId)),
                          db: db,
                          user: user,
                        )
                      : _PartyBrowser(
                          key: ValueKey((db, user.userId, section)),
                          db: db,
                          user: user,
                          supplier: section == FinanceSection.suppliers,
                        ),
                );
          },
        );
  }
}

String _t(BuildContext context, String en, String fa, String ps) =>
    medicineText(context, en, fa, ps);

Future<void> _launch(BuildContext context, Uri uri) async {
  var opened = false;
  try {
    opened = await launchUrl(uri, mode: LaunchMode.externalApplication);
  } catch (_) {}
  if (!opened && context.mounted) {
    ScaffoldMessenger.of(context).showSnackBar(
      SnackBar(
        content: Text(
          _t(
            context,
            'Unable to open the external app.',
            'باز کردن برنامه ممکن نشد.',
            'بهرنۍ برنامه خلاصه نه شوه.',
          ),
        ),
      ),
    );
  }
}

class _PartyBrowser extends StatefulWidget {
  const _PartyBrowser({
    required this.db,
    required this.user,
    required this.supplier,
    super.key,
  });
  final PharmacyDatabase db;
  final MobileRegistration user;
  final bool supplier;
  @override
  State<_PartyBrowser> createState() => _PartyBrowserState();
}

class _PartyBrowserState extends State<_PartyBrowser> {
  final search = TextEditingController();
  Timer? debounce;
  int page = 0;
  late Future<AccountPartyPage> future;
  @override
  void initState() {
    super.initState();
    load();
  }

  void load() {
    future = FinanceRepository(widget.db)
        .parties(supplier: widget.supplier, search: search.text, page: page);
  }

  void reload() {
    debounce?.cancel();
    setState(() {
      page = 0;
      load();
    });
  }

  @override
  void dispose() {
    debounce?.cancel();
    search.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final s = ModuleStrings.of(context);
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Row(
          children: [
            Expanded(
              child: Text(
                widget.supplier ? s.moduleSuppliers : s.moduleCustomers,
                style: Theme.of(context).textTheme.headlineSmall
                    ?.copyWith(fontWeight: FontWeight.w800),
              ),
            ),
            IconButton(
              tooltip: s.refresh,
              onPressed: reload,
              icon: const Icon(Icons.refresh),
            ),
          ],
        ),
        TextField(
          controller: search,
          decoration: InputDecoration(
            prefixIcon: const Icon(Icons.search),
            hintText: _t(
              context,
              'Search name or phone',
              'جستجوی نام یا شماره',
              'نوم یا شمېره ولټوئ',
            ),
          ),
          onChanged: (_) {
            debounce?.cancel();
            debounce = Timer(const Duration(milliseconds: 250), () {
              if (mounted) reload();
            });
          },
          onSubmitted: (_) => reload(),
        ),
        const SizedBox(height: 8),
        FutureBuilder<AccountPartyPage>(
          future: future,
          builder: (context, snapshot) {
            if (snapshot.connectionState != ConnectionState.done) {
              return const LinearProgressIndicator();
            }
            if (snapshot.hasError) {
              return Text(
                _t(
                  context,
                  'Unable to load accounts. Refresh to retry.',
                  'بارگیری حساب‌ها ناکام شد؛ دوباره تلاش کنید.',
                  'حسابونه پورته نه شول؛ بیا هڅه وکړئ.',
                ),
              );
            }
            final data = snapshot.data!;
            return Column(
              children: [
                if (data.items.isEmpty)
                  Text(
                    _t(
                      context,
                      'No matching local accounts',
                      'حساب محلی یافت نشد',
                      'ځايي حساب ونه موندل شو',
                    ),
                  ),
                for (final item in data.items)
                  DarmaltoonCard(
                    padding: const EdgeInsets.all(4),
                    child: ListTile(
                      leading: CircleAvatar(
                        backgroundColor: AppColors.primaryContainer,
                        foregroundColor: AppColors.primary,
                        child: Icon(
                          widget.supplier
                              ? Icons.local_shipping_outlined
                              : Icons.person_outline,
                        ),
                      ),
                      title: Text(
                        item.name,
                        style: const TextStyle(fontWeight: FontWeight.w700),
                      ),
                      subtitle: Text(item.phone.isEmpty ? '—' : item.phone),
                      trailing: const Icon(Icons.chevron_right),
                      onTap: () async {
                        await Navigator.of(context).push<void>(
                          MaterialPageRoute(
                            builder: (_) => _PartyDetail(
                              db: widget.db,
                              user: widget.user,
                              party: item,
                              supplier: widget.supplier,
                            ),
                          ),
                        );
                        if (mounted) setState(load);
                      },
                    ),
                  ),
                Wrap(
                  crossAxisAlignment: WrapCrossAlignment.center,
                  alignment: WrapAlignment.center,
                  children: [
                    IconButton(
                      tooltip: s.previousPage,
                      onPressed: page == 0
                          ? null
                          : () => setState(() {
                              page--;
                              load();
                            }),
                      icon: const Icon(Icons.chevron_left),
                    ),
                    Text(s.pageNumber(page + 1)),
                    IconButton(
                      tooltip: s.nextPage,
                      onPressed: !data.hasNext
                          ? null
                          : () => setState(() {
                              page++;
                              load();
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
  }
}

class _PartyDetail extends ConsumerStatefulWidget {
  const _PartyDetail({
    required this.db,
    required this.user,
    required this.party,
    required this.supplier,
  });
  final PharmacyDatabase db;
  final MobileRegistration user;
  final AccountParty party;
  final bool supplier;
  @override
  ConsumerState<_PartyDetail> createState() => _PartyDetailState();
}

class _PartyDetailState extends ConsumerState<_PartyDetail> {
  int page = 0;
  bool reversing = false;
  bool returning = false;
  final submittedReturns = <String>{};
  final confirmedReversals = <String>{};
  late Future<AccountDetail> future;
  late Future<List<PaymentRequestView>> paymentRequests;
  @override
  void initState() {
    super.initState();
    load();
  }

  void load() {
    paymentRequests = MobilePaymentQueue(widget.db)
        .requests(supplier: widget.supplier, partyId: widget.party.id);
    future = FinanceRepository(
      widget.db,
    ).detail(supplier: widget.supplier, partyId: widget.party.id, page: page);
  }

  bool get authorized {
    final u = ref.read(mobileRegistrationProvider).asData?.value;
    return u != null &&
        u.tenantId == widget.user.tenantId &&
        u.userId == widget.user.userId &&
        (widget.supplier
            ? u.permissions.any(
                (p) => ['purchases.manage', 'purchases.pay'].contains(p),
              )
            : u.permissions.any(
                (p) => ['customers.manage', 'pos.sell'].contains(p),
              ));
  }

  Future<void> _returnToSupplier(AccountEntry entry) async {
    if (!authorized ||
        returning ||
        submittedReturns.contains(entry.id) ||
        MobileSyncEngine.isRunning) {
      return;
    }
    setState(() => returning = true);
    final client = http.Client();
    try {
      final repo = MobileSyncRepository(widget.db);
      final status = await repo.status();
      if (status.pending > 0 || status.rejected > 0) {
        throw StateError(
          'Resolve pending and rejected transactions before a supplier return.',
        );
      }
      final batches = await NativeSupplierCreditApi.batches(
        widget.db,
        widget.party.id,
        entry.id,
      );
      if (batches.isEmpty) {
        throw StateError(
          'No matching invoice receipt batches are available. Synchronize inventory and invoices.',
        );
      }
      if (!mounted) return;
      ReturnBatch? batch;
      var quantity = '', reason = '';
      final approved = await showDialog<bool>(
        context: context,
        builder: (dialog) => StatefulBuilder(
          builder: (dialog, update) {
            FixedDecimal? credit;
            try {
              if (batch != null) {
                credit = FixedDecimal.parse(quantity).multiply(batch!.cost);
              }
            } on FormatException {
              /* Incomplete quantity input has no preview. */
            }
            return AlertDialog(
              title: Text(
                _t(
                  context,
                  'Supplier return / credit note',
                  'برگشت به تامین‌کننده / سند اعتباری',
                  'عرضه کوونکي ته بېرته لېږل / اعتباري سند',
                ),
              ),
              content: SingleChildScrollView(
                child: Column(
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    Text('${entry.number} · AFN ${entry.due.compact}'),
                    Text(
                      _t(
                        context,
                        'Return only after the supplier confirms the goods and credit. No automatic refund is made.',
                        'فقط پس از تایید کالا و اعتبار توسط تامین‌کننده برگشت دهید. بازپرداخت خودکار انجام نمی‌شود.',
                        'یوازې د عرضه کوونکي له تایید وروسته توکي بېرته ورکړئ. اتومات بېرته تادیه نه کېږي.',
                      ),
                    ),
                    DropdownButtonFormField<ReturnBatch>(
                      initialValue: batch,
                      isExpanded: true,
                      items: [
                        for (final b in batches)
                          DropdownMenuItem(
                            value: b,
                            child: Text(
                              '${b.name} · ${b.number} · ${b.location} (${b.available.compact})',
                              overflow: TextOverflow.ellipsis,
                            ),
                          ),
                      ],
                      onChanged: (v) => update(() => batch = v),
                      decoration: InputDecoration(
                        labelText: _t(
                          context,
                          'Exact batch',
                          'بچ مشخص',
                          'کره بسته',
                        ),
                      ),
                    ),
                    TextFormField(
                      keyboardType: const TextInputType.numberWithOptions(
                        decimal: true,
                      ),
                      onChanged: (v) => update(() => quantity = v),
                      decoration: InputDecoration(
                        labelText: _t(
                          context,
                          'Return quantity',
                          'مقدار برگشت',
                          'بېرته ورکړل شوې اندازه',
                        ),
                      ),
                    ),
                    Text(
                      '${_t(context, "Credit note", "سند اعتباری", "اعتباري سند")}: AFN ${credit?.compact ?? "—"}',
                    ),
                    TextFormField(
                      maxLength: 200,
                      onChanged: (v) => reason = v,
                      decoration: InputDecoration(
                        labelText: _t(context, 'Reason', 'دلیل', 'دلیل'),
                      ),
                    ),
                  ],
                ),
              ),
              actions: [
                TextButton(
                  onPressed: () => Navigator.pop(dialog, false),
                  child: Text(
                    MaterialLocalizations.of(dialog).cancelButtonLabel,
                  ),
                ),
                FilledButton(
                  onPressed:
                      batch == null ||
                          credit == null ||
                          !credit.isPositive ||
                          credit.compareTo(entry.due) > 0
                      ? null
                      : () => Navigator.pop(dialog, true),
                  child: Text(
                    _t(
                      context,
                      'Post credit note',
                      'ثبت سند اعتباری',
                      'اعتباري سند ثبت کړئ',
                    ),
                  ),
                ),
              ],
            );
          },
        ),
      );
      if (approved != true || !mounted || batch == null) return;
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
      setState(() => submittedReturns.add(entry.id));
      await NativeSupplierCreditApi(HttpMobileSyncTransport(client)).post(
        user: current,
        key: const Uuid().v4(),
        supplier: widget.party.id,
        invoice: entry.id,
        due: entry.due,
        batch: batch!,
        quantity: quantity,
        reason: reason,
      );
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            content: Text(
              _t(
                context,
                'Credit note accepted. Synchronize before another payment or return.',
                'سند اعتباری تایید شد. پیش از پرداخت یا برگشت دیگر همگام کنید.',
                'اعتباري سند تایید شو. له بلې تادیې یا بېرته ورکولو مخکې همغږي وکړئ.',
              ),
            ),
          ),
        );
      }
    } catch (error) {
      reportAppFailure(FailureArea.finance, error);
      if (mounted) {
        ScaffoldMessenger.maybeOf(context)?.showSnackBar(
          SnackBar(
            content: Text(failureMessage(context, classifyFailure(error))),
          ),
        );
      }
    } finally {
      client.close();
      if (mounted) setState(() => returning = false);
    }
  }

  Future<void> _reversePayment(AccountEntry entry) async {
    if (!authorized || reversing || confirmedReversals.contains(entry.id)) {
      return;
    }
    setState(() => reversing = true);
    final client = http.Client();
    try {
      var reason = '';
      final approved = await showDialog<bool>(
        context: context,
        builder: (dialog) => AlertDialog(
          title: Text(
            _t(
              context,
              'Reverse recorded payment',
              'برگشت پرداخت ثبت‌شده',
              'ثبت شوې تادیه بېرته واړوئ',
            ),
          ),
          content: SingleChildScrollView(
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                Text(
                  '${entry.currency} ${entry.total.compact} · ${widget.party.name}',
                ),
                Text(
                  _t(
                    context,
                    'This posts an accounting reversal on the pharmacy server. It does not refund money automatically.',
                    'این تعدیل حسابداری در سرور ثبت می‌شود؛ پول خودکار برگشت داده نمی‌شود.',
                    'دا په سرور کې حسابداري بېرته اړوي؛ پیسې په خپله نه ستنېږي.',
                  ),
                ),
                TextFormField(
                  maxLength: 500,
                  onChanged: (v) => reason = v,
                  decoration: InputDecoration(
                    labelText: _t(context, 'Reason', 'دلیل', 'دلیل'),
                  ),
                ),
              ],
            ),
          ),
          actions: [
            TextButton(
              onPressed: () => Navigator.pop(dialog, false),
              child: Text(MaterialLocalizations.of(dialog).cancelButtonLabel),
            ),
            FilledButton(
              onPressed: () => Navigator.pop(dialog, true),
              child: Text(
                _t(
                  context,
                  'Confirm reversal',
                  'تایید برگشت',
                  'بېرته اړول تایید کړئ',
                ),
              ),
            ),
          ],
        ),
      );
      if (approved != true || !mounted) return;
      final current = await ref
          .read(mobileRegistrationRepositoryProvider)
          .load();
      if (current == null ||
          current.tenantId != widget.user.tenantId ||
          current.userId != widget.user.userId ||
          current.activationId != widget.user.activationId) {
        throw StateError('Registration changed.');
      }
      await MobilePaymentReversalApi(HttpMobileSyncTransport(client)).reverse(
        user: current,
        supplier: widget.supplier,
        paymentId: entry.id,
        partyId: widget.party.id,
        reason: reason,
      );
      if (mounted) {
        setState(() => confirmedReversals.add(entry.id));
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            content: Text(
              _t(
                context,
                'Reversal accepted. Synchronize before recording another payment.',
                'برگشت تایید شد؛ قبل از پرداخت دیگر همگام کنید.',
                'بېرته اړول تایید شول؛ له بلې تادیې مخکې همغږي وکړئ.',
              ),
            ),
          ),
        );
      }
    } catch (error) {
      reportAppFailure(FailureArea.finance, error);
      if (mounted) {
        ScaffoldMessenger.maybeOf(context)?.showSnackBar(
          SnackBar(
            content: Text(failureMessage(context, classifyFailure(error))),
          ),
        );
      }
    } finally {
      client.close();
      if (mounted) setState(() => reversing = false);
    }
  }

  Future<void> _queuePayment(AccountEntry entry) async {
    if (!authorized) return;
    final repo = ref.read(mobileRegistrationRepositoryProvider);
    final secure = ref.read(secureStoreProvider);
    final queue = MobilePaymentQueue(widget.db);
    final current = await repo.load();
    if (!mounted ||
        current == null ||
        current.tenantId != widget.user.tenantId ||
        current.userId != widget.user.userId ||
        !MobilePaymentQueue.permitted(current, widget.supplier) ||
        current.serverBusinessDate == null) {
      return;
    }
    final locations = widget.supplier
        ? await queue.locations()
        : <String, String>{};
    if (!mounted) return;
    final result = await showDialog<bool>(
      context: context,
      barrierDismissible: false,
      builder: (_) => MobilePaymentDialog(
        supplier: widget.supplier,
        invoice: entry.number,
        currency: entry.currency,
        due: entry.due,
        businessDate: current.serverBusinessDate!,
        locations: locations,
        enqueue: (amount, method, location, reference) async {
          await queue.enqueue(
            user: current,
            supplier: widget.supplier,
            partyId: widget.party.id,
            invoiceId: entry.id,
            expectedBalance: entry.due,
            currency: entry.currency,
            amount: amount,
            method: method,
            locationId: location,
            reference: reference,
            authorize: () async {
              final fresh = await repo.load();
              if (fresh == null ||
                  fresh.tenantId != current.tenantId ||
                  fresh.userId != current.userId ||
                  fresh.activationId != current.activationId ||
                  fresh.serverBusinessDate != current.serverBusinessDate ||
                  !MobilePaymentQueue.permitted(fresh, widget.supplier)) {
                throw StateError('Registration or permissions changed.');
              }
              await OfflineLeaseAuthorizer(
                database: widget.db,
                registrationRepository: repo,
                secureStore: secure,
              ).assertCanTransact();
            },
          );
        },
      ),
    );
    if (mounted && result == true) setState(load);
  }

  Future<void> _web(List<String> path) async {
    if (!authorized) return;
    final u = ref.read(mobileRegistrationProvider).asData!.value!;
    final url = financeWebUrl(u.cloudBaseUrl, path);
    if (url != null) await _launch(context, url);
  }

  Future<void> _remind() async {
    if (!authorized) return;
    final phone = reminderPhone(widget.party.phone);
    if (phone == null) return;
    // No balance included: cached amounts may be stale; user reviews recipient and text.
    final message = _t(
      context,
      'Hello, please contact ${widget.user.tenantName} to review your outstanding account. Thank you.',
      'سلام، لطفاً برای بررسی حساب باقی‌مانده با ${widget.user.tenantName} تماس بگیرید. تشکر.',
      'سلام، د پاتې حساب د کتلو لپاره له ${widget.user.tenantName} سره اړیکه ونیسئ. مننه.',
    );
    var reviewedMessage = message;
    String? approved;
    try {
      approved = await showDialog<String>(
        context: context,
        builder: (dialog) => AlertDialog(
          title: Text(
            _t(context, 'Review reminder', 'بررسی یادآوری', 'یادونه وګورئ'),
          ),
          content: SingleChildScrollView(
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                Text(widget.party.name),
                Text('+$phone'),
                TextFormField(
                  initialValue: message,
                  onChanged: (value) => reviewedMessage = value,
                  maxLines: 5,
                  maxLength: 500,
                ),
                Text(
                  _t(
                    context,
                    'Opens WhatsApp; you choose whether to send.',
                    'واتساپ باز می‌شود؛ ارسال با شماست.',
                    'واټس‌اپ خلاصیږي؛ لېږل ستاسو پرېکړه ده.',
                  ),
                ),
              ],
            ),
          ),
          actions: [
            TextButton(
              onPressed: () => Navigator.pop(dialog),
              child: Text(MaterialLocalizations.of(dialog).cancelButtonLabel),
            ),
            FilledButton(
              onPressed: () => Navigator.pop(dialog, reviewedMessage.trim()),
              child: Text(
                _t(
                  context,
                  'Open WhatsApp',
                  'باز کردن واتساپ',
                  'واټس‌اپ خلاص کړئ',
                ),
              ),
            ),
          ],
        ),
      );
    } finally {
      // No retained controller or message history.
    }
    if (!mounted || !authorized || approved == null || approved.isEmpty) return;
    await _launch(context, Uri.https('wa.me', '/$phone', {'text': approved}));
  }

  @override
  Widget build(BuildContext context) {
    final s = ModuleStrings.of(context);
    final u = ref.watch(mobileRegistrationProvider).asData?.value;
    final same =
        u != null &&
        u.tenantId == widget.user.tenantId &&
        u.userId == widget.user.userId;
    final allowed =
        same &&
        (widget.supplier
            ? u.permissions.any(
                (p) => ['purchases.manage', 'purchases.pay'].contains(p),
              )
            : u.permissions.any(
                (p) => ['customers.manage', 'pos.sell'].contains(p),
              ));
    if (!allowed) {
      return Scaffold(
        appBar: AppBar(),
        body: Text(AppStrings.of(context).catalogPermissionDenied),
      );
    }
    final root = widget.supplier ? 'suppliers' : 'customers';
    final canStatement = u.permissions.contains(
      widget.supplier ? 'purchases.manage' : 'customers.manage',
    );
    final canPay = widget.supplier
        ? canStatement && u.permissions.contains('purchases.pay')
        : canStatement && u.permissions.contains('pos.sell');
    final statement = financeWebUrl(u.cloudBaseUrl, [
      root,
      widget.party.id,
      'statement',
    ]);
    return Scaffold(
      appBar: AppBar(
        title: Text(widget.party.name),
        actions: [
          if (reminderPhone(widget.party.phone) != null)
            IconButton(
              tooltip: _t(context, 'Call', 'تماس', 'زنګ'),
              onPressed: () => _launch(
                context,
                Uri(
                  scheme: 'tel',
                  path: '+${reminderPhone(widget.party.phone)}',
                ),
              ),
              icon: const Icon(Icons.call_outlined),
            ),
          IconButton(
            tooltip: s.refresh,
            onPressed: () => setState(load),
            icon: const Icon(Icons.refresh),
          ),
        ],
      ),
      body: SafeArea(
        child: FutureBuilder<AccountDetail>(
          future: future,
          builder: (context, snapshot) {
            if (snapshot.connectionState != ConnectionState.done) {
              return const Center(child: CircularProgressIndicator());
            }
            if (snapshot.hasError) {
              return Center(
                child: Text(
                  _t(
                    context,
                    'Unable to load account. Refresh to retry.',
                    'بارگیری حساب ناکام شد.',
                    'حساب پورته نه شو.',
                  ),
                ),
              );
            }
            final data = snapshot.data!;
            return ListView(
              padding: const EdgeInsets.all(16),
              children: [
                DarmaltoonCard(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                      Row(
                        children: [
                          CircleAvatar(
                            backgroundColor: AppColors.primaryContainer,
                            foregroundColor: AppColors.primary,
                            child: Icon(
                              widget.supplier
                                  ? Icons.local_shipping_outlined
                                  : Icons.person_outline,
                            ),
                          ),
                          const SizedBox(width: 8),
                          Expanded(
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Text(
                                  widget.party.name,
                                  style: Theme.of(context).textTheme.titleLarge
                                      ?.copyWith(fontWeight: FontWeight.w800),
                                ),
                                if (widget.party.phone.isNotEmpty)
                                  Text(widget.party.phone),
                                if (widget.party.email.isNotEmpty)
                                  Text(widget.party.email),
                              ],
                            ),
                          ),
                        ],
                      ),
                      if (widget.party.createdAt != null)
                        Text(
                          '${_t(context, 'Since', 'از', 'له')}: ${widget.party.createdAt!.split('T').first}',
                        ),
                      const Divider(),
                      _AccountTotalsView(
                        data: data,
                        supplier: widget.supplier,
                        creditLimit: widget.party.creditLimit,
                      ),
                      Wrap(
                        spacing: 8,
                        runSpacing: 8,
                        children: [
                          if (canPay && statement != null)
                            FilledButton.icon(
                              onPressed: () => _web(
                                financePaymentPath(
                                  widget.supplier,
                                  widget.party.id,
                                ),
                              ),
                              icon: const Icon(Icons.payments_outlined),
                              label: Text(
                                _t(
                                  context,
                                  'Record payment on web',
                                  'ثبت پرداخت در وب',
                                  'په وېب کې تادیه ثبت کړئ',
                                ),
                              ),
                            ),
                          if (canStatement && statement != null)
                            OutlinedButton.icon(
                              onPressed: () =>
                                  _web([root, widget.party.id, 'statement']),
                              icon: const Icon(Icons.receipt_long_outlined),
                              label: Text(
                                _t(
                                  context,
                                  'Statement / print',
                                  'صورت حساب / چاپ',
                                  'حساب / چاپ',
                                ),
                              ),
                            ),
                          if (!widget.supplier &&
                              canStatement &&
                              reminderPhone(widget.party.phone) != null &&
                              data.complete &&
                              data.totals.values.any((t) => t.due.isPositive))
                            OutlinedButton.icon(
                              onPressed: _remind,
                              icon: const Icon(Icons.chat_outlined),
                              label: Text(
                                _t(context, 'Remind', 'یادآوری', 'یادونه'),
                              ),
                            ),
                        ],
                      ),
                      if (canPay)
                        Text(
                          _t(
                            context,
                            'Payment opens the authenticated web workflow. Refresh after synchronization.',
                            'پرداخت در مسیر مجاز وب ثبت می‌شود؛ پس از همگام‌سازی تازه کنید.',
                            'تادیه په مجاز وېب کې ثبتېږي؛ له همغږۍ وروسته تازه کړئ.',
                          ),
                          style: Theme.of(context).textTheme.bodySmall,
                        ),
                    ],
                  ),
                ),
                const SizedBox(height: 12),
                Text(
                  _t(context, 'History', 'تاریخچه', 'تاریخچه'),
                  style: Theme.of(context).textTheme.titleLarge,
                ),
                Text(
                  widget.supplier
                      ? _t(
                          context,
                          'Synced invoices and recorded supplier payments; use the web statement for reversals.',
                          'بل‌ها و پرداخت‌های ثبت‌شده؛ برای برگشت پرداخت از صورت حساب وب استفاده کنید.',
                          'همغږي شوي بلونه او ثبت شوې تادیې؛ د بېرته ګرځولو لپاره وېب حساب وګورئ.',
                        )
                      : _t(
                          context,
                          'Synced sales and recorded customer settlements. Use the web statement for reversals.',
                          'فروش‌ها و تصفیه‌های ثبت‌شده؛ برای برگشت پرداخت از صورت حساب وب استفاده کنید.',
                          'همغږي شوي پلورونه او ثبت شوې تصفیې؛ د بېرته ګرځولو لپاره وېب حساب وګورئ.',
                        ),
                ),
                if (!data.paymentHistoryComplete)
                  Text(
                    _t(
                      context,
                      'Payment history is not fully synchronized.',
                      'تاریخچه پرداخت کامل همگام نشده است.',
                      'د تادیو تاریخچه بشپړه همغږي نه ده.',
                    ),
                  ),
                if (data.entries.isEmpty)
                  Text(
                    _t(
                      context,
                      'No cached transactions',
                      'معامله محلی موجود نیست',
                      'ځايي راکړه ورکړه نشته',
                    ),
                  ),
                FutureBuilder<List<PaymentRequestView>>(
                  future: paymentRequests,
                  builder: (context, snapshot) {
                    if (snapshot.hasError) {
                      return Text(
                        _t(
                          context,
                          'Unable to read payment requests',
                          'درخواست‌های پرداخت قابل خواندن نیست',
                          'د تادیې غوښتنې نه لوستل کېږي',
                        ),
                      );
                    }
                    if (!snapshot.hasData) {
                      return const LinearProgressIndicator();
                    }
                    return Column(
                      crossAxisAlignment: CrossAxisAlignment.stretch,
                      children: [
                        for (final request in snapshot.data!)
                          DarmaltoonCard(
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Text(
                                  '${request.invoice} · ${request.currency} ${request.amount}',
                                ),
                                Text(switch (request.state) {
                                  'accepted' => _t(
                                    context,
                                    'Accepted — waiting for updated balance',
                                    'تأیید شد — در انتظار مانده جدید',
                                    'تایید شو — د نوي حساب په تمه',
                                  ),
                                  'rejected' => _t(
                                    context,
                                    'Rejected — reconcile on web',
                                    'رد شد — در وب بررسی کنید',
                                    'رد شو — په وېب کې یې حل کړئ',
                                  ),
                                  _ => _t(
                                    context,
                                    'Pending payment request — not posted',
                                    'درخواست معلق — ثبت نشده',
                                    'پاتې غوښتنه — نه ده ثبت شوې',
                                  ),
                                }),
                                if (request.error != null) Text(request.error!),
                              ],
                            ),
                          ),
                      ],
                    );
                  },
                ),
                for (final entry in data.entries) ...[
                  _EntryCard(entry: entry),
                  if (entry.kind == 'payment' &&
                      u.supportsPaymentReversal &&
                      u.permissions.contains('accounting.manage') &&
                      data.paymentHistoryComplete)
                    OutlinedButton(
                      onPressed:
                          reversing || confirmedReversals.contains(entry.id)
                          ? null
                          : () => _reversePayment(entry),
                      child: Text(
                        confirmedReversals.contains(entry.id)
                            ? _t(
                                context,
                                'Reversal accepted — sync required',
                                'برگشت تایید شد — همگام کنید',
                                'تایید شو — همغږي وکړئ',
                              )
                            : _t(
                                context,
                                'Reverse payment online',
                                'برگشت پرداخت آنلاین',
                                'تادیه آنلاین بېرته واړوئ',
                              ),
                      ),
                    ),
                  if (widget.supplier &&
                      NativeSupplierCreditApi.permitted(u) &&
                      data.complete &&
                      entry.kind != 'payment' &&
                      entry.currency == 'AFN' &&
                      entry.due.isPositive)
                    OutlinedButton.icon(
                      onPressed:
                          returning || submittedReturns.contains(entry.id)
                          ? null
                          : () => _returnToSupplier(entry),
                      icon: const Icon(Icons.assignment_return_outlined),
                      label: Text(
                        _t(
                          context,
                          'Return batch / credit note online',
                          'برگشت بچ / سند اعتباری آنلاین',
                          'بسته بېرته ورکړئ / آنلاین اعتباري سند',
                        ),
                      ),
                    ),
                  if (canPay &&
                      u.supportsInvoicePayments &&
                      data.complete &&
                      entry.kind != 'payment' &&
                      entry.due.isPositive)
                    OutlinedButton.icon(
                      onPressed:
                          returning || submittedReturns.contains(entry.id)
                          ? null
                          : () => _queuePayment(entry),
                      icon: const Icon(Icons.payments_outlined),
                      label: Text(
                        _t(
                          context,
                          'Queue payment for this invoice',
                          'درخواست پرداخت این بل',
                          'د دې بل تادیه کتار ته واچوئ',
                        ),
                      ),
                    ),
                ],
                Wrap(
                  alignment: WrapAlignment.center,
                  crossAxisAlignment: WrapCrossAlignment.center,
                  children: [
                    IconButton(
                      tooltip: s.previousPage,
                      onPressed: page == 0
                          ? null
                          : () => setState(() {
                              page--;
                              load();
                            }),
                      icon: const Icon(Icons.chevron_left),
                    ),
                    Text(s.pageNumber(page + 1)),
                    IconButton(
                      tooltip: s.nextPage,
                      onPressed: !data.hasNext
                          ? null
                          : () => setState(() {
                              page++;
                              load();
                            }),
                      icon: const Icon(Icons.chevron_right),
                    ),
                  ],
                ),
              ],
            );
          },
        ),
      ),
    );
  }
}

class _AccountTotalsView extends StatelessWidget {
  const _AccountTotalsView({
    required this.data,
    required this.supplier,
    this.creditLimit,
  });
  final AccountDetail data;
  final bool supplier;
  final FixedDecimal? creditLimit;
  @override
  Widget build(BuildContext context) {
    if (!data.complete) {
      return Text(
        _t(
          context,
          'Balance unavailable until synchronization completes.',
          'مانده تا تکمیل همگام‌سازی در دسترس نیست.',
          'پاتې حساب تر بشپړې همغږۍ نه ښکاري.',
        ),
      );
    }
    final amounts = data.totals.isEmpty
        ? {'AFN': AccountTotals()}
        : data.totals;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Text(
          supplier
              ? _t(context, 'Payable', 'قابل پرداخت', 'ورکول کېدونکي')
              : _t(
                  context,
                  'Outstanding credit (qarz)',
                  'باقی قرض',
                  'پاتې پور',
                ),
        ),
        for (final currency in amounts.keys) ...[
          Text(
            '$currency ${amounts[currency]!.due.compact}',
            style: Theme.of(context).textTheme.headlineMedium?.copyWith(
              color: amounts[currency]!.due.isPositive
                  ? AppColors.danger
                  : AppColors.success,
              fontWeight: FontWeight.w900,
            ),
          ),
          if (!supplier &&
              currency == 'AFN' &&
              amounts.length == 1 &&
              creditLimit != null &&
              creditLimit!.isPositive) ...[
            LinearProgressIndicator(
              value:
                  (double.parse(amounts[currency]!.due.toString()) /
                          double.parse(creditLimit!.toString()))
                      .clamp(0.0, 1.0),
              color: AppColors.warning,
            ),
            Text(
              '${_t(context, 'Credit limit', 'حد اعتبار', 'د اعتبار حد')}: AFN ${creditLimit!.compact} · ${(double.parse(amounts[currency]!.due.toString()) / double.parse(creditLimit!.toString()) * 100).toStringAsFixed(0)}%',
            ),
          ],
          if (amounts[currency]!.oldest != null)
            Text(
              '${_t(context, 'Oldest unpaid transaction', 'قدیمی‌ترین معامله پرداخت‌نشده', 'تر ټولو پخوانۍ ناتادیه معامله')}: ${amounts[currency]!.oldest}',
            ),
          Text(
            '${_t(context, 'This year', 'امسال', 'سږکال')}: $currency ${amounts[currency]!.yearly.compact}',
          ),
        ],
        if (data.asOf != null)
          Text(
            '${_t(context, 'Cached as of', 'معلومات محلی تا', 'ځايي معلومات تر')}: ${MaterialLocalizations.of(context).formatShortDate(data.asOf!)} ${TimeOfDay.fromDateTime(data.asOf!).format(context)}',
            style: Theme.of(context).textTheme.bodySmall,
          ),
        if (data.pendingLocal > 0)
          Text(
            '${_t(context, 'Local sales not in server history', 'فروش محلی در تاریخچه سرور نیست', 'ځايي پلور په سرور تاریخچه کې نشته')}: ${data.pendingLocal}',
            style: const TextStyle(color: AppColors.warning),
          ),
      ],
    );
  }
}

class _EntryCard extends StatelessWidget {
  const _EntryCard({required this.entry});
  final AccountEntry entry;
  @override
  Widget build(BuildContext context) {
    final payment = entry.kind == 'payment';
    final title = switch (entry.kind) {
      'payment' => _t(context, 'Payment', 'پرداخت', 'تادیه'),
      'invoice' => _t(context, 'Purchase invoice', 'بل خرید', 'د پېر بل'),
      _ => _t(context, 'Sale', 'فروش', 'پلور'),
    };
    return DarmaltoonCard(
      padding: const EdgeInsets.all(12),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Icon(
                payment ? Icons.payments_outlined : Icons.receipt_long_outlined,
                color: payment ? AppColors.success : AppColors.primary,
              ),
              const SizedBox(width: 8),
              Expanded(
                child: Text(
                  '$title · ${entry.number}',
                  style: const TextStyle(fontWeight: FontWeight.w700),
                ),
              ),
            ],
          ),
          Text(
            '${entry.date.isEmpty ? '—' : entry.date.split('T').first}${entry.detail.isEmpty ? '' : ' · ${entry.detail}'}',
          ),
          Text(
            '${entry.currency} ${entry.total.compact}',
            style: const TextStyle(fontWeight: FontWeight.w800),
          ),
          if (!payment && entry.due.isPositive)
            Text(
              '${_t(context, 'Unpaid', 'باقی', 'پاتې')}: ${entry.currency} ${entry.due.compact}',
              style: const TextStyle(color: AppColors.danger),
            ),
        ],
      ),
    );
  }
}

class _FinanceOverview extends StatefulWidget {
  const _FinanceOverview({required this.db, required this.user, super.key});
  final PharmacyDatabase db;
  final MobileRegistration user;
  @override
  State<_FinanceOverview> createState() => _FinanceOverviewState();
}

class _FinanceOverviewState extends State<_FinanceOverview> {
  late Future<List<AccountDetail>> future;
  @override
  void initState() {
    super.initState();
    load();
  }

  void load() {
    final repo = FinanceRepository(widget.db);
    future = Future.wait([
      repo.detail(supplier: false),
      repo.detail(supplier: true),
    ]);
  }

  @override
  Widget build(BuildContext context) {
    final s = ModuleStrings.of(context);
    final url = financeWebUrl(widget.user.cloudBaseUrl, ['accounting']);
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Row(
          children: [
            Expanded(
              child: Text(
                s.moduleFinance,
                style: Theme.of(context).textTheme.headlineSmall
                    ?.copyWith(fontWeight: FontWeight.w800),
              ),
            ),
            IconButton(
              tooltip: s.refresh,
              onPressed: () => setState(load),
              icon: const Icon(Icons.refresh),
            ),
          ],
        ),
        Text(
          _t(
            context,
            'Cached operational totals, not a general ledger or profit statement.',
            'جمع عملیاتی محلی، نه دفتر کل یا صورت سود.',
            'ځايي عملیاتي مجموعه، نه عمومي دفتر یا د ګټې راپور.',
          ),
        ),
        FutureBuilder<List<AccountDetail>>(
          future: future,
          builder: (context, snapshot) {
            if (snapshot.connectionState != ConnectionState.done) {
              return const LinearProgressIndicator();
            }
            if (snapshot.hasError) {
              return Text(
                _t(
                  context,
                  'Unable to load finance summary',
                  'بارگیری خلاصه مالی ناکام شد',
                  'مالي لنډیز پورته نه شو',
                ),
              );
            }
            return Column(
              children: [
                for (var i = 0; i < 2; i++)
                  DarmaltoonCard(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.stretch,
                      children: [
                        Text(
                          i == 0
                              ? _t(
                                  context,
                                  'Receivables and sales',
                                  'مطالبات و فروش',
                                  'ترلاسه کېدونکي او پلور',
                                )
                              : _t(
                                  context,
                                  'Payables and purchases',
                                  'بدهی و خرید',
                                  'ورکول کېدونکي او پېر',
                                ),
                          style: Theme.of(context).textTheme.titleMedium,
                        ),
                        _AccountTotalsView(
                          data: snapshot.data![i],
                          supplier: i == 1,
                        ),
                      ],
                    ),
                  ),
              ],
            );
          },
        ),
        if (url != null)
          FilledButton.icon(
            onPressed: () => _launch(context, url),
            icon: const Icon(Icons.open_in_new),
            label: Text(
              _t(context, 'Open web accounting', 'حسابداری وب', 'وېب حسابداري'),
            ),
          ),
      ],
    );
  }
}
