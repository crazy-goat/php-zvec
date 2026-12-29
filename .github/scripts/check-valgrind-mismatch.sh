#!/bin/bash
# Fails if valgrind reports cross-boundary operator new/delete mismatches (#228).
# Linux only: valgrind is not available on macOS, and both libraries share the
# system libc++ there.
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"

if ! command -v valgrind >/dev/null 2>&1; then
    echo "valgrind is required for the #228 regression check" >&2
    exit 1
fi

ARGS=(-n)
if ! php "${ARGS[@]}" -r 'exit(extension_loaded("FFI") ? 0 : 1);'; then
    ARGS+=(-d extension=ffi)
fi

if [ -n "${TMPDIR:-}" ]; then
    scratch_tmp="$TMPDIR"
elif [ -n "${HOME:-}" ]; then
    scratch_tmp="$HOME/tmp"
else
    scratch_tmp="$PWD/tmp"
fi
mkdir -p "$scratch_tmp" || exit 1
OUT="$(mktemp "$scratch_tmp/zvec-valgrind.XXXXXX")"
trap 'rm -f "$OUT"' EXIT

if ! valgrind --leak-check=no php "${ARGS[@]}" "$SCRIPT_DIR/valgrind-new-delete.php" >"$OUT" 2>&1; then
    echo "workload failed under valgrind:" >&2
    cat "$OUT" >&2
    exit 1
fi

COUNT="$(grep -c 'Mismatched free' "$OUT" || true)"
if [ "$COUNT" -ne 0 ]; then
    echo "Found $COUNT cross-boundary Mismatched free()/delete reports (#228):" >&2
    grep -B2 -A12 'Mismatched free' "$OUT" >&2 || true
    exit 1
fi

echo "No mismatched free/delete reports (#228)"