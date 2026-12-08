"""Validate optional, independent public release trust pins; never sign or build."""
import base64
import binascii
import os
import re
import sys
from pathlib import Path


def version(value):
    if not re.fullmatch(r"(0|[1-9][0-9]{0,8})\.(0|[1-9][0-9]{0,8})\.(0|[1-9][0-9]{0,8})", value):
        raise ValueError("Invalid release version floor")
    return tuple(map(int, value.split(".")))


def public_key(value):
    try:
        raw = base64.b64decode(value, validate=True)
    except (ValueError, binascii.Error):
        raise ValueError("Invalid public key encoding") from None
    if len(raw) != 32 or base64.b64encode(raw).decode("ascii") != value:
        raise ValueError("Expected canonical 32-byte Ed25519 public key")
    return raw


def validate(release_key, floor, offline_key, candidate):
    if not release_key and not floor:
        return "disabled-missing-public-pins"
    if not release_key or not floor or not offline_key:
        raise ValueError("Release verification requires complete independent public pins")
    if public_key(release_key) == public_key(offline_key):
        raise ValueError("Release and offline licensing trust keys must differ")
    if version(floor) > version(candidate):
        raise ValueError("Release floor exceeds candidate version")
    return "independent-public-pins-configured"


def main():
    try:
        pubspec = (Path(__file__).resolve().parents[1] / "pubspec.yaml").read_text()
        match = re.search(r"^version: ([^\s+]+)(?:\+[0-9]+)?$", pubspec, re.MULTILINE)
        if not match:
            raise ValueError("Missing canonical candidate version")
        print(validate(os.environ.get("RELEASE_PUBLIC_KEY", ""),
                       os.environ.get("RELEASE_MINIMUM_VERSION", ""),
                       os.environ.get("OFFLINE_PUBLIC_KEY", ""), match.group(1)))
        return 0
    except ValueError as error:
        print(str(error), file=sys.stderr)
        return 1


if __name__ == "__main__":
    sys.exit(main())
