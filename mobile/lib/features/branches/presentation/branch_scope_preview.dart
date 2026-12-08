import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_providers.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_scope.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_transport.dart';
import 'package:businessos_pharmacy/features/medicines/presentation/medicine_ui_strings.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:http/http.dart' as http;

/// Staged, online-only branch metadata preview. No local DB access or writes.
class BranchScopePreview extends ConsumerStatefulWidget {
  const BranchScopePreview({super.key, required this.registration});
  final MobileRegistration registration;

  @override
  ConsumerState<BranchScopePreview> createState() => _BranchScopePreviewState();
}

class _BranchScopePreviewState extends ConsumerState<BranchScopePreview> {
  MobileBranchScope? _scope;
  String? _branch;
  bool _busy = false;
  bool _failed = false;
  int _generation = 0;

  @override
  void didUpdateWidget(covariant BranchScopePreview oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (oldWidget.registration.tenantId != widget.registration.tenantId ||
        oldWidget.registration.userId != widget.registration.userId ||
        oldWidget.registration.activationId !=
            widget.registration.activationId ||
        oldWidget.registration.accessToken != widget.registration.accessToken) {
      _generation++;
      _scope = null;
      _branch = null;
      _busy = false;
      _failed = false;
    }
  }

  Future<void> _refresh() async {
    final generation = ++_generation;
    final identity = widget.registration;
    setState(() {
      _scope = null;
      _branch = null;
      _failed = false;
      _busy = true;
    });
    final client = http.Client();
    try {
      final scope = await HttpMobileSyncTransport(client)
          .branchScope(registration: identity);
      if (!mounted || generation != _generation) return;
      final current = await ref
          .read(mobileRegistrationRepositoryProvider)
          .load();
      if (!mounted || generation != _generation) return;
      if (current == null ||
          !scope.matches(current) ||
          current.accessToken != identity.accessToken) {
        setState(() {
          _busy = false;
          _failed = true;
        });
        return;
      }
      setState(() {
        _scope = scope;
        _branch = scope.defaultBranchId;
        _busy = false;
      });
    } catch (_) {
      if (mounted && generation == _generation) {
        setState(() {
          _busy = false;
          _failed = true;
        });
      }
    } finally {
      client.close();
    }
  }

  @override
  Widget build(BuildContext context) {
    final scope = _scope;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        const Divider(),
        Text(
          medicineText(
            context,
            'Branch access preview',
            'پیش‌نمایش دسترسی شعبه',
            'د څانګې د لاسرسي مخکتنه',
          ),
          style: Theme.of(context).textTheme.titleMedium,
        ),
        Text(
          medicineText(
            context,
            'Online preview only. This does not change POS or offline permissions.',
            'فقط پیش‌نمایش آنلاین؛ دسترسی فروش و آفلاین تغییر نمی‌کند.',
            'یوازې انلاین مخکتنه؛ د پلور او افلاین اجازه نه بدلوي.',
          ),
        ),
        Text(
          medicineText(
            context,
            'Create and manage branches in the Darmaltoon web app.',
            'ایجاد و مدیریت شعبات در برنامه وب درملتون انجام می‌شود.',
            'څانګې په درملتون وېب اپلېکېشن کې جوړېږي او اداره کېږي.',
          ),
        ),
        OutlinedButton.icon(
          onPressed: _busy ? null : _refresh,
          icon: const Icon(Icons.account_tree_outlined),
          label: Text(
            medicineText(
              context,
              'Check branch assignments',
              'بررسی شعبات تعیین‌شده',
              'ټاکل شوې څانګې وګورئ',
            ),
          ),
        ),
        if (_busy) const LinearProgressIndicator(),
        if (_failed)
          Text(
            medicineText(
              context,
              'Branch access could not be verified. Refresh online.',
              'دسترسی شعبه تایید نشد. آنلاین تازه‌سازی کنید.',
              'د څانګې لاسرسی تایید نه شو. انلاین تازه یې کړئ.',
            ),
          ),
        if (scope != null) ...[
          if (scope.branches.isEmpty)
            Text(
              medicineText(
                context,
                'No authorized branches.',
                'هیچ شعبه مجاز نیست.',
                'هیڅ مجازه څانګه نشته.',
              ),
            ),
          if (scope.branches.isNotEmpty)
            DropdownButton<String>(
              isExpanded: true,
              value: _branch,
              hint: Text(
                medicineText(
                  context,
                  'Select branch',
                  'انتخاب شعبه',
                  'څانګه وټاکئ',
                ),
              ),
              items: scope.branches.entries
                  .map(
                    (entry) => DropdownMenuItem(
                      value: entry.key,
                      child: Text(entry.value),
                    ),
                  )
                  .toList(),
              onChanged: (branch) => setState(() => _branch = branch),
            ),
          if (_branch != null)
            for (final id in scope.locationsFor(_branch!))
              ListTile(
                dense: true,
                leading: const Icon(Icons.warehouse_outlined),
                title: Text(scope.locations[id]!.name),
              ),
        ],
      ],
    );
  }
}
