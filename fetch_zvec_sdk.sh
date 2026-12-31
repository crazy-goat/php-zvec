#!/bin/bash
# Downloads the official prebuilt zvec SDK (github.com/alibaba/zvec releases)
# for the current platform into sdk/. Skips the download when sdk/ already
# holds the requested version.
set -e

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
cd "$SCRIPT_DIR"

ZVEC_VERSION="${1:-v0.9.0}"
SDK_DIR="${ZVEC_SDK_DIR:-$SCRIPT_DIR/sdk}"
STAMP_FILE="$SDK_DIR/.zvec_sdk_version"

OS="$(uname -s)"
ARCH="$(uname -m)"

# Detect the libc the SDK must match. Do NOT test for the mere presence of
# /lib/ld-musl-*.so.1: glibc distributions that also ship the musl package
# (Ubuntu/Debian with musl-tools installed) pass that check, and we would then
# download a musl SDK that a glibc process cannot dlopen -- it fails at runtime
# with "libc.musl-x86_64.so.1: cannot open shared object file".
#
# The authoritative signal is the loader of the binary that will load the SDK.
# For local development that is php; fall back to the dynamic loader itself.
is_musl() {
    command -v ldd >/dev/null 2>&1 || return 1

    # Prefer the binary that will actually load the SDK. `command -v` yields an
    # absolute path; a bare "php" is only a valid argument to ldd when a php
    # happens to sit in the current directory, so resolve it first.
    local probe
    probe="$(command -v "${PHP_BINARY:-php}" 2>/dev/null)" || probe=""
    if [ -z "$probe" ]; then
        # No php available (e.g. a pure build container): ask the dynamic linker.
        probe="/bin/sh"
    fi

    local deps
    deps="$(ldd "$probe" 2>/dev/null)" || return 1
    # musl-linked binaries list libc.musl-*.so.1 and no plain libc.so.
    if printf '%s' "$deps" | grep -qi musl; then
        return 0
    fi
    if printf '%s' "$deps" | grep -q 'libc\.so'; then
        return 1
    fi
    # Neither marker: cannot tell, so assume the mainstream glibc SDK.
    return 1
}

case "$OS-$ARCH" in
    Linux-x86_64)
        if is_musl; then ASSET="zvec-sdk-linux-musl-amd64.tar.gz"; else ASSET="zvec-sdk-linux-amd64.tar.gz"; fi ;;
    Linux-aarch64|Linux-arm64)
        if is_musl; then ASSET="zvec-sdk-linux-musl-arm64.tar.gz"; else ASSET="zvec-sdk-linux-arm64.tar.gz"; fi ;;
    Darwin-arm64)
        ASSET="zvec-sdk-osx-arm64.tar.gz" ;;
    Darwin-x86_64)
        ASSET="zvec-sdk-osx-amd64.tar.gz" ;;
    *)
        echo "Unsupported platform: $OS $ARCH (upstream ships no prebuilt SDK for it)"
        exit 1 ;;
esac

# SHA-256 of the upstream release assets, keyed by "<version>/<asset>".
# Take new values from: gh release view <version> -R alibaba/zvec --json assets
expected_sha256() {
    case "$1" in
        v0.9.0/zvec-sdk-linux-amd64.tar.gz)      echo 0cd86dc933617d0e7936f9119bbcba70bbe2462a840263ae97a8a65b651c1689 ;;
        v0.9.0/zvec-sdk-linux-arm64.tar.gz)      echo 70c33edbf4226153506e937d578f1165a98b968ba6278a6aed4ab4523fd9c519 ;;
        v0.9.0/zvec-sdk-linux-musl-amd64.tar.gz) echo fe29ff3d4c7d6ee1a71408decfc07661bcfde8eaccc22f9126e4387c06529fdd ;;
        v0.9.0/zvec-sdk-linux-musl-arm64.tar.gz) echo 8343032520068fded1117cb531716041adf1e40378e274a0db299b814b47f184 ;;
        v0.9.0/zvec-sdk-osx-arm64.tar.gz)        echo c2ebce22a65a4abe11b8e4003d746bfa88e4ba5f3f94b8f5675dea3c5e4482f8 ;;
        v0.9.0/zvec-sdk-osx-amd64.tar.gz)        echo 7588311f544663babf14200bd95521e32474099d6d58ad88226c651d34a5d39f ;;
        *) echo "${ZVEC_SDK_SHA256:-}" ;;
    esac
}

STAMP="$ZVEC_VERSION/$ASSET"
if [ -f "$STAMP_FILE" ] && [ "$(cat "$STAMP_FILE")" = "$STAMP" ] && [ -d "$SDK_DIR/lib" ]; then
    echo "zvec SDK ${ZVEC_VERSION} already present in ${SDK_DIR} (${ASSET}), skipping download"
    exit 0
fi

SHA256="$(expected_sha256 "$STAMP")"
if [ -z "$SHA256" ]; then
    echo "No known SHA-256 for ${STAMP}. Add it to expected_sha256() or set ZVEC_SDK_SHA256."
    exit 1
fi

URL="https://github.com/alibaba/zvec/releases/download/${ZVEC_VERSION}/${ASSET}"
if [ -n "${TMPDIR:-}" ]; then
    scratch_tmp="$TMPDIR"
elif [ -n "${HOME:-}" ]; then
    scratch_tmp="$HOME/tmp"
else
    scratch_tmp="$PWD/tmp"
fi
mkdir -p "$scratch_tmp" || exit 1
TMP="$(mktemp -d "$scratch_tmp/zvec-sdk.XXXXXX")"
trap 'rm -rf "$TMP"' EXIT

echo "Downloading ${URL}..."
curl -fsSL --retry 3 --connect-timeout 20 -o "$TMP/$ASSET" "$URL"

if command -v sha256sum >/dev/null 2>&1; then
    ACTUAL="$(sha256sum "$TMP/$ASSET" | cut -d' ' -f1)"
else
    ACTUAL="$(shasum -a 256 "$TMP/$ASSET" | cut -d' ' -f1)"
fi
if [ "$ACTUAL" != "$SHA256" ]; then
    echo "Checksum mismatch for ${ASSET}: expected ${SHA256}, got ${ACTUAL}"
    exit 1
fi

rm -rf "$SDK_DIR"
mkdir -p "$SDK_DIR"
tar -xzf "$TMP/$ASSET" -C "$SDK_DIR"
test -f "$SDK_DIR/include/zvec/db/collection.h"
echo "$STAMP" > "$STAMP_FILE"
echo "zvec SDK ${ZVEC_VERSION} ready in ${SDK_DIR}"
