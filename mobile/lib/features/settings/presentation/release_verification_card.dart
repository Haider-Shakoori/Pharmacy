import 'dart:convert';
import 'dart:io';

import 'package:businessos_pharmacy/core/licensing/release_download.dart';
import 'package:businessos_pharmacy/core/licensing/release_integrity.dart';
import 'package:flutter/material.dart';
import 'package:package_info_plus/package_info_plus.dart';

/// Explicit support-assisted verification, not an installer.
class ReleaseVerificationCard extends StatefulWidget {
  const ReleaseVerificationCard({super.key});

  static const _publicKey = String.fromEnvironment(
    'DARMALTOON_RELEASE_PUBLIC_KEY_B64',
  );
  static const _minimumVersion = String.fromEnvironment(
    'DARMALTOON_RELEASE_MINIMUM_VERSION',
  );

  static bool get available =>
      (Platform.isAndroid || Platform.isIOS) &&
      _publicKey.isNotEmpty &&
      _minimumVersion.isNotEmpty;

  @override
  State<ReleaseVerificationCard> createState() =>
      _ReleaseVerificationCardState();
}

class _ReleaseVerificationCardState extends State<ReleaseVerificationCard> {
  final _version = TextEditingController();
  final _manifest = TextEditingController();
  final _signature = TextEditingController();
  bool _busy = false;
  bool? _verified;

  @override
  void dispose() {
    _version.dispose();
    _manifest.dispose();
    _signature.dispose();
    super.dispose();
  }

  String _t(String en, String fa, String ps) {
    return switch (Localizations.localeOf(context).languageCode) {
      'fa' => fa,
      'ps' => ps,
      _ => en,
    };
  }

  Future<void> _verify() async {
    if (_busy || !ReleaseVerificationCard.available) return;
    setState(() {
      _busy = true;
      _verified = null;
    });
    Directory? spool;
    try {
      final version = _version.text.trim();
      final manifest = utf8.encode(_manifest.text);
      final signatureText = _signature.text.trim();
      if (manifest.length > 16384 || signatureText.length != 88) {
        throw const FormatException('Invalid release metadata size.');
      }
      final signature = base64Decode(signatureText);
      if (base64Encode(signature) != signatureText) {
        throw const FormatException('Invalid signature encoding.');
      }
      final platform = Platform.isAndroid ? 'android' : 'ios';
      final installed = (await PackageInfo.fromPlatform()).version;
      final integrity = ReleaseIntegrity();
      final (name, size, _) = await integrity.verifyMetadata(
        canonicalManifest: manifest,
        detachedSignature: signature,
        platform: platform,
        channel: 'stable',
        expectedVersion: version,
        minimumVersion: ReleaseVerificationCard._minimumVersion,
      );
      await integrity.verifyMetadata(
        canonicalManifest: manifest,
        detachedSignature: signature,
        platform: platform,
        channel: 'stable',
        expectedVersion: version,
        minimumVersion: installed,
      );
      if (!mounted) return;
      final notice = _t(
        'Download for verification only. No update will be installed.',
        'دانلود فقط برای بررسی است. به‌روزرسانی نصب نمی‌شود.',
        'ډاونلوډ یوازې د تایید لپاره دی. نوې نسخه نه نصبېږي.',
      );
      final confirmed = await showDialog<bool>(
        context: context,
        builder: (dialogContext) => AlertDialog(
          title: Text(
            _t(
              'Verify release download?',
              'دانلود نسخه تأیید شود؟',
              'د نسخې ډاونلوډ تایید کړئ؟',
            ),
          ),
          content: Text('$name\n$size bytes\n\n$notice'),
          actions: [
            TextButton(
              onPressed: () => Navigator.pop(dialogContext, false),
              child: Text(
                MaterialLocalizations.of(dialogContext).cancelButtonLabel,
              ),
            ),
            FilledButton(
              onPressed: () => Navigator.pop(dialogContext, true),
              child: Text(
                MaterialLocalizations.of(dialogContext).okButtonLabel,
              ),
            ),
          ],
        ),
      );
      if (confirmed != true || !mounted) return;
      spool = await Directory.systemTemp.createTemp('darmaltoon-release-');
      await ReleaseDownload(integrity).prepare(
        canonicalManifest: manifest,
        detachedSignature: signature,
        platform: platform,
        channel: 'stable',
        expectedVersion: version,
        minimumVersion: ReleaseVerificationCard._minimumVersion,
        privateSpool: spool,
      );
      // Never expose an executable or imply platform installation authority.
      await spool.delete(recursive: true);
      spool = null;
      if (mounted) setState(() => _verified = true);
    } on Object {
      if (mounted) setState(() => _verified = false);
    } finally {
      if (spool != null) {
        try {
          await spool.delete(recursive: true);
        } on Object {
          // Temporary verification bytes are never executed.
        }
      }
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    if (!ReleaseVerificationCard.available) return const SizedBox.shrink();
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(20),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              _t('Application integrity', 'صحت برنامه', 'د اپلېکېشن بشپړتیا'),
              style: Theme.of(context).textTheme.titleMedium,
            ),
            const SizedBox(height: 8),
            Text(
              _t(
                'Use approved release metadata from Darmaltoon support. Verification does not install an update.',
                'از اطلاعات انتشار تأییدشده توسط پشتیبانی درملتون استفاده کنید. به‌روزرسانی نصب نمی‌شود.',
                'د درملتون د ملاتړ تایید شوي معلومات وکاروئ. نوې نسخه نه نصبېږي.',
              ),
            ),
            const SizedBox(height: 12),
            TextField(
              controller: _version,
              enabled: !_busy,
              maxLength: 29,
              decoration: InputDecoration(
                labelText: _t(
                  'Release version',
                  'نسخه انتشار',
                  'د خپرونې نسخه',
                ),
              ),
            ),
            TextField(
              controller: _manifest,
              enabled: !_busy,
              maxLength: 16384,
              minLines: 2,
              maxLines: 4,
              autocorrect: false,
              enableSuggestions: false,
              decoration: InputDecoration(
                labelText: _t(
                  'Canonical JSON manifest',
                  'فهرست اصلی JSON',
                  'اصلي JSON لېست',
                ),
              ),
            ),
            TextField(
              controller: _signature,
              enabled: !_busy,
              maxLength: 88,
              autocorrect: false,
              enableSuggestions: false,
              decoration: InputDecoration(
                labelText: _t(
                  'Base64 release signature',
                  'امضای Base64 انتشار',
                  'د خپرونې Base64 لاسلیک',
                ),
              ),
            ),
            const SizedBox(height: 12),
            FilledButton.icon(
              onPressed: _busy ? null : _verify,
              icon: const Icon(Icons.verified_user_outlined),
              label: Text(
                _busy
                    ? _t('Verifying…', 'در حال تأیید…', 'تایید روان دی…')
                    : _t(
                        'Download and verify',
                        'دانلود و تأیید',
                        'ډاونلوډ او تایید',
                      ),
              ),
            ),
            if (_verified != null) ...[
              const SizedBox(height: 12),
              Text(
                _verified!
                    ? _t(
                        'Release signature and bytes verified. No update installed.',
                        'امضا و فایل انتشار تأیید شدند. به‌روزرسانی نصب نشد.',
                        'د خپرونې لاسلیک او فایل تایید شول. نوې نسخه نصب نه شوه.',
                      )
                    : _t(
                        'Verification did not complete. Check the metadata and connection with support.',
                        'تأیید کامل نشد. اطلاعات انتشار و اتصال را با پشتیبانی بررسی کنید.',
                        'تایید بشپړ نه شو. د خپرونې معلومات او اړیکه له ملاتړ سره وګورئ.',
                      ),
              ),
            ],
          ],
        ),
      ),
    );
  }
}
