#!/usr/bin/env bash
set -euo pipefail
if [[ $# -ne 2 ]]; then
  echo 'Usage: bash verify-android-signature.sh approved.apk expected-certificate-sha256' >&2
  exit 1
fi
apk=$1
expected=$2
[[ -f "$apk" && ! -L "$apk" && "$apk" == *.apk && "$expected" =~ ^[a-f0-9]{64}$ ]] || {
  echo 'A regular local APK and approved certificate digest are required.' >&2; exit 1;
}
[[ "$apk" = /* ]] || apk="$PWD/$apk"
# Use the trusted Android SDK build-tools apksigner on the release workstation.
report=$(apksigner verify --verbose --print-certs "$apk")
mapfile -t digests < <(printf '%s\n' "$report" | sed -nE 's/^Signer #[0-9]+ certificate SHA-256 digest: ([a-fA-F0-9]{64})$/\1/p')
[[ ${#digests[@]} -eq 1 && "${digests[0],,}" == "$expected" ]] || {
  echo 'APK signer does not match the approved single signing certificate.' >&2; exit 1;
}
echo 'Android APK signature and approved certificate verified.'
