#!/usr/bin/env bash
# Explicitly invoked by manual licensing-v2 candidate builds.
# No credentials are generated, no production network calls or publication.
set -euo pipefail

python3 - <<'PY' || { return 1 2>/dev/null || exit 1; }
import base64
import os
import re

for name in ("DARMALTOON_LICENSE_PUBLIC_KEY", "DARMALTOON_RELEASE_PUBLIC_KEY_B64"):
    encoded = os.environ.get(name, "")
    try:
        raw = base64.b64decode(encoded, validate=True)
        if len(raw) != 32 or base64.b64encode(raw).decode("ascii") != encoded:
            raise ValueError()
    except ValueError:
        raise SystemExit("Invalid canonical Ed25519 public key: " + name)

if os.environ["DARMALTOON_LICENSE_PUBLIC_KEY"] == os.environ["DARMALTOON_RELEASE_PUBLIC_KEY_B64"]:
    raise SystemExit("Licensing and release verification keys must differ.")

def version(name):
    value = os.environ.get(name, "")
    if not re.fullmatch(r"(?:0|[1-9][0-9]{0,8})(?:\.(?:0|[1-9][0-9]{0,8})){2}", value):
        raise SystemExit("Invalid version: " + name)
    return tuple(map(int, value.split(".")))

if version("DARMALTOON_CANDIDATE_VERSION") < version("DARMALTOON_RELEASE_MINIMUM_VERSION"):
    raise SystemExit("Candidate is below the independently approved release floor.")
PY

licensing_v2_args=(
    "--build-name=$DARMALTOON_CANDIDATE_VERSION"
    "--dart-define=DARMALTOON_RELEASED_MOBILE=true"
    "--dart-define=DARMALTOON_LICENSE_PUBLIC_KEY=$DARMALTOON_LICENSE_PUBLIC_KEY"
    "--dart-define=DARMALTOON_RELEASE_PUBLIC_KEY_B64=$DARMALTOON_RELEASE_PUBLIC_KEY_B64"
    "--dart-define=DARMALTOON_RELEASE_MINIMUM_VERSION=$DARMALTOON_RELEASE_MINIMUM_VERSION"
    "--dart-define=API_BASE_URL=https://darmaltoon.com"
)
