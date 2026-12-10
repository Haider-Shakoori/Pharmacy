import 'dart:async';
import 'dart:io';

import 'package:businessos_pharmacy/core/auth/mobile_registration_client.dart';
import 'package:businessos_pharmacy/core/sync/sync_models.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';
import 'package:http/http.dart' as http;
import 'package:sqlite3/sqlite3.dart';

enum FailureKind {
  connection,
  timeout,
  authorization,
  validation,
  conflict,
  unavailable,
  device,
  storage,
  unexpected,
}

enum FailureArea {
  startup,
  framework,
  asynchronous,
  navigation,
  provider,
  authentication,
  database,
  foregroundSync,
  backgroundSync,
  checkout,
  receipt,
  inventory,
  medicines,
  purchasing,
  finance,
  reports,
  settings,
  branches,
}

FailureKind classifyFailure(Object error) {
  if (error is TimeoutException) return FailureKind.timeout;
  if (error is SocketException || error is http.ClientException) {
    return FailureKind.connection;
  }
  if (error is MobileSyncException && error.statusCode != null) {
    return switch (error.statusCode!) {
      401 || 403 => FailureKind.authorization,
      400 || 422 => FailureKind.validation,
      409 => FailureKind.conflict,
      408 => FailureKind.timeout,
      429 || >= 500 => FailureKind.unavailable,
      _ => FailureKind.unexpected,
    };
  }
  if (error is MobileRegistrationException) {
    return error.retryable
        ? FailureKind.unavailable
        : FailureKind.authorization;
  }
  if (error is FormatException) return FailureKind.validation;
  if (error is PlatformException || error is MissingPluginException) {
    return FailureKind.device;
  }
  if (error is FileSystemException || error is SqliteException) {
    return FailureKind.storage;
  }
  return FailureKind.unexpected;
}

@immutable
class FailureRecord {
  const FailureRecord(this.code, this.area, this.kind, this.at, this.source);
  final String code;
  final FailureArea area;
  final FailureKind kind;
  final DateTime at;
  final String? source;
}

/// Bounded session-only diagnostic history. Never retain exception text, stack
/// values, URLs, tokens, patient records, or database contents. Only a validated
/// application package source path and line number may be retained. No upload.
class AppFailures {
  AppFailures({this.capacity = 40}) : assert(capacity > 0);

  static final instance = AppFailures();
  final int capacity;
  final ValueNotifier<List<FailureRecord>> history = ValueNotifier(const []);
  final ValueNotifier<FailureRecord?> notice = ValueNotifier(null);
  int _sequence = 0;
  FailureRecord? _lastNotified;

  static String? sourceOf(StackTrace? stack) {
    if (stack == null) return null;
    final pattern = RegExp(
      r'package:businessos_pharmacy/([a-zA-Z0-9_/-]+\.dart):([0-9]{1,7})',
    );
    for (final match in pattern.allMatches(stack.toString())) {
      final path = match.group(1)!;
      if (path.startsWith('core/errors/')) continue;
      return '$path:${match.group(2)}';
    }
    return null;
  }

  FailureRecord record(
    FailureArea area,
    Object error, {
    FailureKind? kind,
    StackTrace? stack,
    bool notify = false,
  }) {
    final category = kind ?? classifyFailure(error);
    final source = sourceOf(stack);
    final now = DateTime.now().toUtc();
    // Avoid repeated failing renders causing a notification/rebuild loop.
    final prior = history.value.lastOrNull;
    if (prior != null &&
        prior.area == area &&
        prior.kind == category &&
        prior.source == source &&
        now.difference(prior.at) < const Duration(seconds: 2)) {
      if (notify) _publishNotice(prior);
      return prior;
    }
    final record = FailureRecord(
      'DM-${area.name.toUpperCase()}-${++_sequence}',
      area,
      category,
      now,
      source,
    );
    final entries = [...history.value, record];
    history.value = List.unmodifiable(
      entries.skip(entries.length > capacity ? entries.length - capacity : 0),
    );
    debugPrint('Darmaltoon ${record.code} ${record.kind.name}');
    if (notify) _publishNotice(record);
    return record;
  }

  void _publishNotice(FailureRecord record) {
    if (identical(_lastNotified, record)) return;
    _lastNotified = record;
    notice.value = record;
  }

  void dismiss(FailureRecord record) {
    if (identical(notice.value, record)) notice.value = null;
  }
}
