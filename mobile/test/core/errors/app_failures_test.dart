import 'dart:async';
import 'dart:io';

import 'package:businessos_pharmacy/core/errors/app_error_view.dart';
import 'package:businessos_pharmacy/core/errors/app_failures.dart';
import 'package:businessos_pharmacy/core/sync/sync_models.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  test('classifies recoverable errors without interpreting private text', () {
    expect(classifyFailure(TimeoutException('private')), FailureKind.timeout);
    expect(
      classifyFailure(const SocketException('secret')),
      FailureKind.connection,
    );
    expect(
      classifyFailure(const MobileSyncException('private', statusCode: 401)),
      FailureKind.authorization,
    );
    expect(
      classifyFailure(const MobileSyncException('private', statusCode: 409)),
      FailureKind.conflict,
    );
    expect(
      classifyFailure(const MobileSyncException('private', statusCode: 503)),
      FailureKind.unavailable,
    );
    expect(
      classifyFailure(PlatformException(code: 'sensitive')),
      FailureKind.device,
    );
    expect(
      classifyFailure(const FileSystemException('private')),
      FailureKind.storage,
    );
    expect(classifyFailure(StateError('private')), FailureKind.unexpected);
  });

  test('source diagnostics keep only app package file and line', () {
    final stack = StackTrace.fromString(
      '#0 token=SECRET /private/user/credentials\n'
      '#1 checkout (package:businessos_pharmacy/features/pos/checkout.dart:42:5)',
    );
    expect(AppFailures.sourceOf(stack), 'features/pos/checkout.dart:42');
    expect(
      AppFailures.sourceOf(StackTrace.fromString('/private/SECRET')),
      isNull,
    );
  });

  test('diagnostics are bounded and notice dismisses only its own record', () {
    final failures = AppFailures(capacity: 2);
    addTearDown(failures.history.dispose);
    addTearDown(failures.notice.dispose);
    final first = failures.record(
      FailureArea.checkout,
      StateError('SECRET'),
      notify: true,
    );
    final second = failures.record(
      FailureArea.receipt,
      PlatformException(code: 'SECRET'),
      notify: true,
    );
    failures.record(FailureArea.database, const FileSystemException('SECRET'));
    expect(failures.history.value, hasLength(2));
    expect(failures.history.value.first, same(second));
    expect(
      failures.history.value.map((e) => e.code).join(),
      isNot(contains('SECRET')),
    );
    failures.dismiss(first);
    expect(failures.notice.value, same(second));
    failures.dismiss(second);
    expect(failures.notice.value, isNull);
  });

  test('silent duplicate escalates once without reopening dismissed notice', () {
    final failures = AppFailures();
    addTearDown(failures.history.dispose);
    addTearDown(failures.notice.dispose);
    final first = failures.record(FailureArea.checkout, StateError('PRIVATE'));
    expect(failures.notice.value, isNull);
    final duplicate = failures.record(
      FailureArea.checkout,
      StateError('PRIVATE'),
      notify: true,
    );
    expect(duplicate, same(first));
    expect(failures.notice.value, same(first));
    expect(failures.history.value, hasLength(1));
    failures.dismiss(first);
    failures.record(
      FailureArea.checkout,
      StateError('PRIVATE'),
      notify: true,
    );
    expect(failures.notice.value, isNull);
    expect(failures.history.value, hasLength(1));
  });

  testWidgets(
    'read retry is explicit and error does not expose exception text',
    (tester) async {
      var retries = 0;
      await tester.pumpWidget(
        MaterialApp(
          home: Scaffold(
            body: AppErrorView(
              failure: FailureKind.storage,
              onRetry: () => retries++,
            ),
          ),
        ),
      );
      expect(retries, 0);
      expect(find.textContaining('Do not reset'), findsOneWidget);
      await tester.tap(find.text('Retry'));
      expect(retries, 1);
    },
  );

  testWidgets(
    'global notice preserves existing input and never retries a write',
    (tester) async {
      final failures = AppFailures.instance;
      failures.notice.value = null;
      addTearDown(() => failures.notice.value = null);
      await tester.pumpWidget(
        MaterialApp(
          home: Scaffold(body: AppFailureNotice(child: TextField())),
        ),
      );
      await tester.enterText(find.byType(TextField), 'retained input');
      final record = failures.record(
        FailureArea.checkout,
        StateError('PRIVATE'),
        notify: true,
      );
      await tester.pump();
      expect(find.text('retained input'), findsOneWidget);
      expect(find.text(record.code), findsOneWidget);
      expect(find.textContaining('PRIVATE'), findsNothing);
      await tester.tap(find.byTooltip('Dismiss'));
      await tester.pump();
      expect(find.text('retained input'), findsOneWidget);
      expect(find.text(record.code), findsNothing);
    },
  );
}
