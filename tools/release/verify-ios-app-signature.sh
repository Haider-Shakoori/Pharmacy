#!/usr/bin/env bash
set -euo pipefail
if [[ $# -ne 3 ]]; then
  echo 'Usage: bash verify-ios-app-signature.sh exported.app expected-team-id expected-bundle-id' >&2
  exit 1
fi
app=$1
team=$2
bundle=$3
[[ -d "$app" && ! -L "$app" && "$app" == *.app && "$team" =~ ^[A-Z0-9]{10}$ && "$bundle" =~ ^[A-Za-z0-9.-]+$ ]] || {
  echo 'An exported local app bundle and approved team and bundle IDs are required.' >&2; exit 1;
}
[[ "$app" = /* ]] || app="$PWD/$app"
/usr/bin/codesign --verify --deep --strict --verbose=2 "$app"
details=$(/usr/bin/codesign -d --verbose=4 "$app" 2>&1)
actual_team=$(printf '%s\n' "$details" | sed -n 's/^TeamIdentifier=//p')
actual_identifier=$(printf '%s\n' "$details" | sed -n 's/^Identifier=//p')
[[ "$actual_team" == "$team" && "$actual_identifier" == "$bundle" ]] || {
  echo 'The iOS signing team or bundle identity differs from the approved target.' >&2; exit 1;
}
echo 'Exported iOS app signature and identity verified. Distribution provisioning and exact IPA archive checks remain required.'
