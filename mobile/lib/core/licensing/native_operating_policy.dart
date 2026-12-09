/// Interprets only an already signature-verified version-2 policy.
/// Does not verify a signature, select an installation, or grant access.
/// Legacy callers must continue through their original verification path.
enum NativeOperatingMode {
  disabled,
  standaloneOffline,
  onlineOnly,
  hybrid;

  static NativeOperatingMode parse(Object? value) => switch (value) {
    'disabled' => disabled,
    'standalone_offline' => standaloneOffline,
    'online_only' => onlineOnly,
    'hybrid' => hybrid,
    _ => throw const FormatException('Unsupported native operating mode.'),
  };

  bool get allowsLocalTransactions =>
      this == standaloneOffline || this == hybrid;
  bool get allowsCloudOperations => this == onlineOnly || this == hybrid;
  bool get allowsSynchronization => this == hybrid;
}

class NativeOperatingPolicy {
  const NativeOperatingPolicy._(this.desktop, this.mobile);

  final NativeOperatingMode desktop;
  final NativeOperatingMode mobile;

  factory NativeOperatingPolicy.fromVerifiedClaims(
    Map<String, Object?> claims,
  ) {
    if (claims['schema_version'] != 2) {
      throw const FormatException('Explicit operating mode policy required.');
    }
    final desktop = NativeOperatingMode.parse(claims['desktop_mode']);
    final mobile = NativeOperatingMode.parse(claims['mobile_mode']);
    final offline = claims['offline_verification_seconds'];
    final lan = claims['max_lan_terminals'];
    if (claims['desktop'] != (desktop != NativeOperatingMode.disabled) ||
        claims['mobile'] != (mobile != NativeOperatingMode.disabled) ||
        claims['desktop_cloud_sync'] != desktop.allowsSynchronization ||
        offline is! int ||
        offline < 0 ||
        offline > 604800 ||
        (desktop.allowsLocalTransactions || mobile.allowsLocalTransactions) &&
            offline == 0 ||
        lan is! int ||
        lan < 0 ||
        lan > 0 && !desktop.allowsLocalTransactions) {
      throw const FormatException('Inconsistent native operating mode policy.');
    }
    return NativeOperatingPolicy._(desktop, mobile);
  }
}
