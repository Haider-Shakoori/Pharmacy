import 'dart:convert';

/// Persist before a worker starts: termination counts as an interrupted attempt.
/// No transaction data or credentials are stored in scheduler state.
class BackgroundRetry {
  const BackgroundRetry(this.identity, this.attempts, this.notBefore);
  final String identity;
  final int attempts;
  final DateTime notBefore;

  static BackgroundRetry? decode(String? raw, String identity) {
    if (raw == null) return null;
    try {
      final data = jsonDecode(raw);
      if (data is! Map ||
          data['identity'] != identity ||
          data['attempts'] is! int ||
          (data['attempts'] as int) < 0 ||
          (data['attempts'] as int) > 8 ||
          data['not_before'] is! int) {
        return null;
      }
      return BackgroundRetry(
        identity,
        data['attempts'] as int,
        DateTime.fromMillisecondsSinceEpoch(
          data['not_before'] as int,
          isUtc: true,
        ),
      );
    } on Object {
      return null;
    }
  }

  BackgroundRetry next(DateTime now) {
    final count = (attempts + 1).clamp(1, 8);
    // iOS has no guaranteed retry cadence. This is only an earliest request.
    final minutes = (15 * (1 << (count - 1))).clamp(15, 360);
    return BackgroundRetry(
      identity,
      count,
      now.toUtc().add(Duration(minutes: minutes)),
    );
  }

  String encode() => jsonEncode({
    'identity': identity,
    'attempts': attempts,
    'not_before': notBefore.millisecondsSinceEpoch,
  });
}
