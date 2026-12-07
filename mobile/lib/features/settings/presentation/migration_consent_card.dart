import 'dart:convert';

import 'package:businessos_pharmacy/core/auth/mobile_registration_providers.dart';
import 'package:businessos_pharmacy/core/licensing/released_mobile_protocol.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:http/http.dart' as http;

/// Hosted mobile owner decision only. No local data export or upload.
class MigrationConsentCard extends ConsumerStatefulWidget {
  const MigrationConsentCard({super.key});

  static const enabled = bool.fromEnvironment(
    'DARMALTOON_MOBILE_MIGRATION_REVIEW',
  );

  @override
  ConsumerState<MigrationConsentCard> createState() =>
      _MigrationConsentCardState();
}

class _MigrationConsentCardState extends ConsumerState<MigrationConsentCard> {
  final _manifest = TextEditingController();
  bool _busy = false;
  String? _status;

  @override
  void dispose() {
    _manifest.dispose();
    super.dispose();
  }

  String _t(String en, String fa, String ps) =>
      switch (Localizations.localeOf(context).languageCode) {
        'fa' => fa,
        'ps' => ps,
        _ => en,
      };

  Future<void> _review() async {
    final current = ref.read(mobileRegistrationProvider).asData?.value;
    if (_busy || current == null || !current.releasedProtocol) return;
    final manifest = _manifest.text.trim();
    if (!RegExp(r'^[0-9a-f]{64}$').hasMatch(manifest)) return;
    setState(() {
      _busy = true;
      _status = null;
    });
    final client = http.Client();
    try {
      final protocol = ReleasedMobileProtocol();
      final review = await protocol.reviewMigration(client, current, manifest);
      if (!mounted) return;
      final decision = await showDialog<bool>(
        context: context,
        builder: (dialogContext) => AlertDialog(
          title: Text(_t('Review subscription', 'بررسی اشتراک', 'ګډون وڅېړئ')),
          content: SingleChildScrollView(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              mainAxisSize: MainAxisSize.min,
              children: [
                Text(
                  _t(
                    'Consent records your decision only. No pharmacy data is uploaded and no edition is activated.',
                    'رضایت فقط تصمیم شما را ثبت می‌کند. داده‌ها ارسال نمی‌شوند و اشتراک فعال نمی‌شود.',
                    'رضایت یوازې پرېکړه ثبتوي. معلومات نه لېږل کېږي او ګډون نه فعالېږي.',
                  ),
                ),
                const SizedBox(height: 12),
                Text(_t('Current policy', 'شرایط فعلی', 'اوسنۍ پالیسي')),
                SelectableText(
                  const JsonEncoder.withIndent('  ').convert(review['current']),
                ),
                Text(
                  _t('Proposed policy', 'شرایط پیشنهادی', 'وړاندیز شوې پالیسي'),
                ),
                SelectableText(
                  const JsonEncoder.withIndent('  ')
                      .convert(review['proposed']),
                ),
                SelectableText(manifest),
              ],
            ),
          ),
          actions: [
            TextButton(
              onPressed: () => Navigator.pop(dialogContext),
              child: Text(_t('Cancel', 'لغو', 'لغوه')),
            ),
            TextButton(
              onPressed: () => Navigator.pop(dialogContext, false),
              child: Text(
                _t('Withdraw', 'پس‌گرفتن رضایت', 'رضایت بېرته واخلئ'),
              ),
            ),
            FilledButton(
              onPressed: () => Navigator.pop(dialogContext, true),
              child: Text(_t('Consent', 'رضایت', 'رضایت')),
            ),
          ],
        ),
      );
      if (decision == null || !mounted) return;
      final password = await showDialog<String>(
        context: context,
        builder: (dialogContext) => _OwnerPasswordDialog(
          title: _t(
            'Confirm owner password',
            'تأیید رمز مالک',
            'د مالک پټنوم تایید کړئ',
          ),
          cancel: _t('Cancel', 'لغو', 'لغوه'),
          confirm: _t('Confirm', 'تأیید', 'تایید'),
        ),
      );
      if (password == null || !mounted) return;
      final active = ref.read(mobileRegistrationProvider).asData?.value;
      if (active == null || active.accessToken != current.accessToken) {
        throw const FormatException('Session changed.');
      }
      await protocol.decideMigration(
        client,
        current,
        review,
        decision,
        password,
      );
      if (mounted) {
        setState(
          () => _status = _t(
            'Decision recorded. No data transfer or subscription change.',
            'تصمیم ثبت شد. داده‌ها ارسال نشدند و اشتراک تغییر نکرد.',
            'پرېکړه ثبت شوه. معلومات نه لېږل کېږي او ګډون نه بدلېږي.',
          ),
        );
      }
    } on Object {
      if (mounted) {
        setState(
          () => _status = _t(
            'Decision could not be confirmed. Contact support before retrying.',
            'تصمیم تأیید نشد. پیش از تلاش دوباره با پشتیبانی تماس بگیرید.',
            'پرېکړه تایید نه شوه. له بیا هڅې مخکې له ملاتړ سره اړیکه ونیسئ.',
          ),
        );
      }
    } finally {
      client.close();
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final current = ref.watch(mobileRegistrationProvider).asData?.value;
    if (!MigrationConsentCard.enabled ||
        current?.releasedProtocol != true ||
        current?.permissions.contains('settings.manage') != true) {
      return const SizedBox.shrink();
    }
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              _t('Subscription transition', 'تغییر اشتراک', 'د ګډون بدلون'),
              style: Theme.of(context).textTheme.titleMedium,
            ),
            Text(
              _t(
                'Enter the source manifest digest supplied by support.',
                'شناسه داده ارائه‌شده توسط پشتیبانی را وارد کنید.',
                'د ملاتړ له خوا ورکړل شوی پېژند دننه کړئ.',
              ),
            ),
            TextField(
              controller: _manifest,
              enabled: !_busy,
              maxLength: 64,
              autocorrect: false,
              decoration: const InputDecoration(labelText: 'SHA-256'),
            ),
            FilledButton(
              onPressed: _busy ? null : _review,
              child: Text(
                _t('Review transition', 'بررسی تغییر', 'بدلون وڅېړئ'),
              ),
            ),
            if (_status != null) Text(_status!),
          ],
        ),
      ),
    );
  }
}

class _OwnerPasswordDialog extends StatefulWidget {
  const _OwnerPasswordDialog({
    required this.title,
    required this.cancel,
    required this.confirm,
  });
  final String title;
  final String cancel;
  final String confirm;

  @override
  State<_OwnerPasswordDialog> createState() => _OwnerPasswordDialogState();
}

class _OwnerPasswordDialogState extends State<_OwnerPasswordDialog> {
  final _controller = TextEditingController();
  @override
  void dispose() {
    _controller.clear();
    _controller.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => AlertDialog(
    title: Text(widget.title),
    content: TextField(
      controller: _controller,
      obscureText: true,
      maxLength: 200,
      autocorrect: false,
      enableSuggestions: false,
    ),
    actions: [
      TextButton(
        onPressed: () => Navigator.pop(context),
        child: Text(widget.cancel),
      ),
      FilledButton(
        onPressed: () {
          if (_controller.text.isNotEmpty) {
            Navigator.pop(context, _controller.text);
          }
        },
        child: Text(widget.confirm),
      ),
    ],
  );
}
