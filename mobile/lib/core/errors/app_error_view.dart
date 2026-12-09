import 'package:businessos_pharmacy/core/errors/app_failures.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

String failureText(BuildContext context, String en, String fa, String ps) =>
    switch (Localizations.maybeLocaleOf(context)?.languageCode) {
      'fa' => fa,
      'ps' => ps,
      _ => en,
    };

String failureMessage(BuildContext context, FailureKind kind) => switch (kind) {
  FailureKind.connection || FailureKind.timeout => failureText(
    context,
    'Connection unavailable. Check your network and try again.',
    'اتصال در دسترس نیست. شبکه را بررسی و دوباره تلاش کنید.',
    'اړیکه نشته. شبکه وګورئ او بیا هڅه وکړئ.',
  ),
  FailureKind.authorization => failureText(
    context,
    'Access could not be verified. Check your license and permissions.',
    'دسترسی تأیید نشد. جواز و صلاحیت‌ها را بررسی کنید.',
    'لاسرسی تایید نه شو. جواز او اجازې وګورئ.',
  ),
  FailureKind.validation => failureText(
    context,
    'The information is invalid or incomplete. Review the details.',
    'اطلاعات نادرست یا ناقص است. جزئیات را بررسی کنید.',
    'معلومات ناسم یا نیمګړي دي. جزئیات وګورئ.',
  ),
  FailureKind.conflict => failureText(
    context,
    'Records changed. Refresh and review before submitting again.',
    'سوابق تغییر کرده‌اند. پیش از ثبت دوباره بررسی کنید.',
    'ریکارډونه بدل شوي. له بیا ثبت مخکې یې وګورئ.',
  ),
  FailureKind.unavailable => failureText(
    context,
    'The service is temporarily unavailable.',
    'سرویس موقتاً در دسترس نیست.',
    'خدمت لنډمهاله نشته.',
  ),
  FailureKind.device => failureText(
    context,
    'The device feature is unavailable. Check permissions and settings.',
    'امکان دستگاه در دسترس نیست. اجازه‌ها و تنظیمات را بررسی کنید.',
    'د وسیلې ځانګړنه نشته. اجازې او تنظیمات وګورئ.',
  ),
  FailureKind.storage => failureText(
    context,
    'Local storage is unavailable. Do not reset or reinstall the app.',
    'ذخیره محلی در دسترس نیست. برنامه را حذف یا بازنشانی نکنید.',
    'ځايي زېرمه نشته. اپ مه ړنګوئ او مه یې بیا تنظیموئ.',
  ),
  FailureKind.unexpected => failureText(
    context,
    'Something went wrong. Review recent transactions before repeating an action.',
    'مشکلی رخ داد. پیش از تکرار عملیات، معاملات اخیر را بررسی کنید.',
    'ستونزه رامنځته شوه. له بیا هڅې مخکې وروستۍ راکړې ورکړې وګورئ.',
  ),
};

class AppErrorView extends StatelessWidget {
  const AppErrorView({required this.failure, this.onRetry, super.key});
  final FailureKind failure;
  final VoidCallback? onRetry;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.all(16),
      child: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          const Icon(Icons.warning_amber_rounded),
          const SizedBox(height: 8),
          Text(failureMessage(context, failure)),
          if (onRetry != null)
            TextButton(
              onPressed: onRetry,
              child: Text(
                failureText(context, 'Retry', 'تلاش دوباره', 'بیا هڅه'),
              ),
            ),
        ],
      ),
    );
  }
}

/// A minimal framework fallback deliberately avoids routing, providers,
/// database access, theme-dependent layout and automatic mutation retry.
class SafeRenderFailure extends StatelessWidget {
  const SafeRenderFailure({super.key});

  @override
  Widget build(BuildContext context) => const Directionality(
    textDirection: TextDirection.ltr,
    child: ColoredBox(
      color: Color(0xfff6f6f6),
      child: Center(
        child: Text(
          'Darmaltoon: this view is unavailable.\nCheck recent transactions before retrying.',
          textAlign: TextAlign.center,
          style: TextStyle(color: Color(0xff222222), fontSize: 14),
        ),
      ),
    ),
  );
}

class AppFailureNotice extends StatelessWidget {
  const AppFailureNotice({required this.child, super.key});
  final Widget child;

  @override
  Widget build(BuildContext context) {
    return ValueListenableBuilder<FailureRecord?>(
      valueListenable: AppFailures.instance.notice,
      builder: (context, record, _) {
        return Column(
          children: [
            if (record != null)
              Material(
                color: Theme.of(context).colorScheme.errorContainer,
                child: SafeArea(
                  bottom: false,
                  child: ListTile(
                    title: Text(failureMessage(context, record.kind)),
                    subtitle: Text(record.code),
                    trailing: IconButton(
                      tooltip: failureText(context, 'Dismiss', 'بستن', 'بندول'),
                      onPressed: () => AppFailures.instance.dismiss(record),
                      icon: const Icon(Icons.close),
                    ),
                  ),
                ),
              ),
            Expanded(key: const ValueKey('app-content'), child: child),
          ],
        );
      },
    );
  }
}

class AppDiagnosticsView extends StatelessWidget {
  const AppDiagnosticsView({super.key});

  @override
  Widget build(
    BuildContext context,
  ) => ValueListenableBuilder<List<FailureRecord>>(
    valueListenable: AppFailures.instance.history,
    builder: (context, entries, _) => Scaffold(
      appBar: AppBar(
        title: Text(
          failureText(context, 'Diagnostics', 'عیب‌یابی', 'ستونزې موندنه'),
        ),
        actions: [
          IconButton(
            tooltip: failureText(
              context,
              'Copy diagnostics',
              'کاپی گزارش',
              'راپور کاپي کړئ',
            ),
            onPressed: entries.isEmpty
                ? null
                : () async {
                    try {
                      await Clipboard.setData(
                        ClipboardData(
                          text: entries
                              .map(
                                (e) =>
                                    '${e.at.toIso8601String()} ${e.code} ${e.kind.name} ${e.source ?? ''}',
                              )
                              .join('\n'),
                        ),
                      );
                    } on Object catch (error) {
                      AppFailures.instance.record(
                        FailureArea.provider,
                        error,
                        notify: true,
                      );
                    }
                  },
            icon: const Icon(Icons.copy),
          ),
        ],
      ),
      body: ListView(
        children: [
          Padding(
            padding: const EdgeInsets.all(16),
            child: Text(
              failureText(
                context,
                'This session only. No patient data, passwords or automatic uploads.',
                'فقط این نشست؛ بدون اطلاعات بیمار، رمز عبور یا ارسال خودکار.',
                'یوازې دا ناسته؛ د ناروغ معلومات، پټنوم او اتومات لېږد نشته.',
              ),
            ),
          ),
          for (final entry in entries.reversed)
            ListTile(
              title: Text(entry.code),
              subtitle: Text(
                '${entry.at.toLocal()} · ${failureMessage(context, entry.kind)}',
              ),
            ),
        ],
      ),
    ),
  );
}
