#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
platform="${1:?android or ios}"
case "$platform" in android|ios) ;; *) exit 2 ;; esac
key="${OFFLINE_PUBLIC_KEY:-}"
if [[ -n "$key" ]]; then
  python3 - "$key" <<'PY'
import base64, sys
assert len(base64.b64decode(sys.argv[1], validate=True)) == 32, 'Expected 32-byte Ed25519 public key'
PY
  offline=public-key-configured
else
  offline=disabled-missing-public-key
  echo "::warning::No trusted offline public key configured; standalone activation cannot work in this candidate."
fi
release_key="${RELEASE_PUBLIC_KEY:-}"
release_minimum="${RELEASE_MINIMUM_VERSION:-}"
release_integrity="$(python3 tool/release_trust_pins.py)"
out="build/release-candidate/$platform"
mkdir -p "$out"
args=(--release --dart-define=API_BASE_URL=https://darmaltoon.com "--dart-define=DARMALTOON_OFFLINE_PUBLIC_KEY_B64=$key" "--dart-define=DARMALTOON_RELEASE_PUBLIC_KEY_B64=$release_key" "--dart-define=DARMALTOON_RELEASE_MINIMUM_VERSION=$release_minimum")
if [[ "$platform" == android ]]; then
  unset DARMALTOON_ANDROID_KEYSTORE DARMALTOON_ANDROID_STORE_PASSWORD DARMALTOON_ANDROID_KEY_ALIAS DARMALTOON_ANDROID_KEY_PASSWORD
  # Flutter 3.47 regenerates native plugin registrants in release mode
  # only when pub/tooling regeneration is enabled. --no-pub would leave
  # integration_test in GeneratedPluginRegistrant.java even though Gradle
  # correctly excludes dev-only plugins from the release classpath.
  # Keep the checked-in lockfile authoritative and reject resolution drift.
  flutter pub get --enforce-lockfile
  flutter build apk --pub "${args[@]}"
  git diff --exit-code HEAD -- pubspec.lock pubspec.yaml
  registrant=android/app/src/main/java/io/flutter/plugins/GeneratedPluginRegistrant.java
  test -s "$registrant"
  if grep -q 'dev.flutter.plugins.integration_test' "$registrant"; then
    echo 'Dev-only integration_test plugin leaked into release registrant' >&2
    exit 1
  fi
  apk=build/app/outputs/flutter-apk/app-release.apk
  if [[ ! -f "$apk" ]]; then
    apk=build/app/outputs/apk/release/app-release-unsigned.apk
  fi
  test -f "$apk"
  file="$out/Darmaltoon-2.0.5-Unsigned.apk"
  cp "$apk" "$file"
  unzip -tq "$file"
  sdk="${ANDROID_SDK_ROOT:-${ANDROID_HOME:-}}"
  signer="$(find "$sdk/build-tools" -name apksigner -type f | sort | tail -1)"
  test -n "$signer"
  if "$signer" verify "$file"; then
    echo 'Unexpected APK signature' >&2; exit 1
  fi
else
  flutter build ios --no-pub "${args[@]}" --no-codesign
  app=build/ios/iphoneos/Runner.app
  test -d "$app"
  if codesign -dv "$app" >/dev/null 2>&1; then
    echo 'Unexpected iOS app signature' >&2; exit 1
  fi
  tmp="$(mktemp -d)"
  trap 'rm -rf "$tmp"' EXIT
  mkdir "$tmp/Payload"
  cp -R "$app" "$tmp/Payload/Runner.app"
  file="$out/Darmaltoon-2.0.5-Unsigned.ipa"
  destination="$(pwd)/$file"
  (cd "$tmp" && zip -qr -y "$destination" Payload)
  unzip -tq "$file"
fi
(
  cd "$out"
  shasum -a 256 "$(basename "$file")" > SHA256SUMS.txt
)
printf 'version=2.0.5+7\ncommit=%s\nplatform=%s\nsigning=unsigned\nstandalone_license=%s\nrelease_integrity=%s\nproduction_ready=false\n' "$(git rev-parse HEAD)" "$platform" "$offline" "$release_integrity" > "$out/release-metadata.txt"
