#!/usr/bin/env bash
# Probes the legacy zvec extension loaded from the main php.ini (README.md):
# 1. the src/ZVec.php guard skips the FFI classes while zvec is loaded,
# 2. bin/lint.sh stays independent of the main php.ini (runs on PHP 8.4,
#    records SKIP on PHP 8.6 because PHP-CS-Fixer 3.95 supports only up to PHP 8.5),
# 3. one .phpt runs against the extension.
# Records PASS, FAIL or SKIP for every step and exits 1 when any step fails.
set -uo pipefail
cd "$(dirname "$0")/../.." || exit 1

failed=0
results=()

record() {
    local name="$1" status="$2"
    results+=("$name=$status")
    echo "PROBE $status: $name"
    if [ "$status" = "FAIL" ]; then
        failed=1
    fi
}

run_probe() {
    local name="$1"
    shift
    echo "==> probe step: $name"
    if "$@"; then
        record "$name" PASS
    else
        record "$name" FAIL
    fi
}

run_probe guard php -r '
    if (!extension_loaded("zvec")) {
        fwrite(STDERR, "zvec extension is not loaded from the main php.ini\n");
        exit(1);
    }
    require "src/ZVec.php";
    if (!class_exists("ZVec")) {
        fwrite(STDERR, "ZVec class is not defined\n");
        exit(1);
    }
    if (class_exists("ZVecIndexParams")) {
        fwrite(STDERR, "ZVecIndexParams is loaded; the extension guard did not skip FFI classes\n");
        exit(1);
    }
    echo "guard: zvec loaded from main php.ini, ZVecIndexParams absent as documented\n";
'
if [ "${PROBE_SKIP_LINT:-0}" = "1" ]; then
    # PHP 8.6 has no supported PHP-CS-Fixer build yet; lint CI stays on PHP 8.4.
    record lint SKIP
else
    run_probe lint bin/lint.sh
fi
run_probe phpt php run-tests.php -q --show-diff tests/test_collection_options.phpt

echo "Probe summary: ${results[*]}"
exit "$failed"
