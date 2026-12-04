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
out="build/release-candidate/$platform"
mkdir -p "$out"
args=(--release --no-pub --dart-define=API_BASE_URL=https://darmaltoon.com "--dart-define=DARMALTOON_OFFLINE_PUBLIC_KEY_B64=$key")
if [[ "$platform" == android ]]; then
  unset DARMALTOON_ANDROID_KEYSTORE DARMALTOON_ANDROID_STORE_PASSWORD DARMALTOON_ANDROID_KEY_ALIAS DARMALTOON_ANDROID_KEY_PASSWORD
  flutter build apk "${args[@]}"
  apk=build/app/outputs/flutter-apk/app-release.apk
  if [[ ! -f "$apk" ]]; then
    apk=build/app/outputs/apk/release/app-release-unsigned.apk
  fi
  test -f "$apk"
  file="$out/Darmaltoon-2.0.0-Unsigned.apk"
  cp "$apk" "$file"
  unzip -tq "$file"
  sdk="${ANDROID_SDK_ROOT:-${ANDROID_HOME:-}}"
  signer="$(find "$sdk/build-tools" -name apksigner -type f | sort | tail -1)"
  test -n "$signer"
  if "$signer" verify "$file"; then
    echo 'Unexpected APK signature' >&2; exit 1
  fi
else
  flutter build ios "${args[@]}" --no-codesign
  app=build/ios/iphoneos/Runner.app
  test -d "$app"
  if codesign -dv "$app" >/dev/null 2>&1; then
    echo 'Unexpected iOS app signature' >&2; exit 1
  fi
  tmp="$(mktemp -d)"
  trap 'rm -rf "$tmp"' EXIT
  mkdir "$tmp/Payload"
  cp -R "$app" "$tmp/Payload/Runner.app"
  file="$out/Darmaltoon-2.0.0-Unsigned.ipa"
  destination="$(pwd)/$file"
  (cd "$tmp" && zip -qr -y "$destination" Payload)
  unzip -tq "$file"
fi
(
  cd "$out"
  shasum -a 256 "$(basename "$file")" > SHA256SUMS.txt
)
printf 'version=2.0.0+2\ncommit=%s\nplatform=%s\nsigning=unsigned\nstandalone_license=%s\nproduction_ready=false\n' "$(git rev-parse HEAD)" "$platform" "$offline" > "$out/release-metadata.txt"
