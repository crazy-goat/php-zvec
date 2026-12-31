#!/usr/bin/env bash
# Probes the legacy zvec extension guard in both modes (README.md, #278):
# 1. with zvec loaded from the main php.ini: src/ZVec.php returns early, so
#    global ZVec is the extension class while FFI-only classes and aliases stay
#    absent; the Installer stays loadable and namespaced, and PHP still
#    early-binds CrazyGoat\ZVec\ZVec (no loaded FFI implementation),
# 2. without zvec (-n): src/ZVec.php loads the FFI classes and global aliases,
# 3. bin/lint.sh stays independent of the main php.ini (runs on PHP 8.4,
#    records SKIP on PHP 8.6 because PHP-CS-Fixer 3.95 supports only up to PHP 8.5),
#    The same check runs with zvec enabled from an extra PHP_INI_SCAN_DIR directory, and
#    lint must stop with a clear message when it cannot remove zvec (#333),
# 4. one .phpt runs against the extension; a skipped test counts as FAIL.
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

# shellcheck disable=SC2016 # Single-quoted PHP code: dollar signs are PHP variables.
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
    $reflection = new ReflectionClass("ZVec");
    if (!$reflection->isInternal() || $reflection->getExtensionName() !== "zvec") {
        fwrite(STDERR, "ZVec is not the legacy extension class\n");
        exit(1);
    }
    foreach (["ZVecIndexParams", "CrazyGoat\\ZVec\\ZVecException", "CrazyGoat\\ZVec\\ZVecIndexParams"] as $class) {
        if (class_exists($class, false)) {
            fwrite(STDERR, $class . " is loaded; the extension guard did not skip FFI classes\n");
            exit(1);
        }
    }
    if (!class_exists("CrazyGoat\\ZVec\\ZVec", false)) {
        fwrite(STDERR, "CrazyGoat\\ZVec\\ZVec class declaration is not early-bound\n");
        exit(1);
    }
    echo "guard: zvec loaded from main php.ini, FFI classes and aliases absent as documented\n";
'

# shellcheck disable=SC2329 # Passed to run_probe by name.
probe_without_extension() {
    local args=(-n)
    if ! php -n -r 'exit(extension_loaded("FFI") ? 0 : 1);'; then
        args+=(-d extension=ffi)
    fi
    # shellcheck disable=SC2016 # Single-quoted PHP code: dollar signs are PHP variables.
    php "${args[@]}" -r '
        if (extension_loaded("zvec")) {
            fwrite(STDERR, "zvec extension is loaded without php.ini\n");
            exit(1);
        }
        require "src/ZVec.php";
        require "src/Installer.php";
        $classes = [
            "ZVec",
            "ZVecIndexParams",
            "CrazyGoat\\ZVec\\ZVec",
            "CrazyGoat\\ZVec\\ZVecIndexParams",
            "CrazyGoat\\ZVec\\Installer",
        ];
        foreach ($classes as $class) {
            if (!class_exists($class, false)) {
                fwrite(STDERR, $class . " is missing without the legacy extension\n");
                exit(1);
            }
        }
        if (class_exists("Installer", false)) {
            fwrite(STDERR, "Installer must stay namespaced without a global alias\n");
            exit(1);
        }
        echo "without-extension: FFI classes and global aliases load, Installer stays namespaced\n";
    '
}

run_probe without-extension probe_without_extension
# Runs a command with zvec enabled only from an extra scan directory, as conf.d does it.
# $1 is the path of the extension file.
# shellcheck disable=SC2329 # Called from the probes below.
with_scan_dir_zvec() {
    local extension="$1" main_ini scan_env code=0
    shift
    scan_env="$(mktemp -d "${TMPDIR:-$PWD}/zvec-probe-scan.XXXXXX")" || return 1
    main_ini="$(php -r 'echo (string) php_ini_loaded_file();')"
    mkdir "$scan_env/conf.d"
    grep -vE '^[[:space:]]*extension[[:space:]]*=.*zvec' "$main_ini" >"$scan_env/php.ini"
    printf 'extension=%s\n' "$extension" >"$scan_env/conf.d/probe.ini"
    # The leading colon keeps the default scan directory.
    PHPRC="$scan_env/php.ini" PHP_INI_SCAN_DIR=":$scan_env/conf.d" "$@" || code=$?
    rm -rf "$scan_env"
    return "$code"
}

# shellcheck disable=SC2329 # Passed to run_probe by name.
probe_lint_scan_dir() {
    local module="$PWD/php-ext/modules/zvec.so"
    if ! with_scan_dir_zvec "$module" php -r 'exit(extension_loaded("zvec") ? 0 : 1);'; then
        echo "zvec is not loaded from the scan directory" >&2
        return 1
    fi
    with_scan_dir_zvec "$module" bin/lint.sh
}

# Lint removes extension lines by file name, so a renamed file stays loaded.
# shellcheck disable=SC2329 # Passed to run_probe by name.
probe_lint_fail_fast() {
    local renamed="$PWD/php-ext/modules/renamed-probe.so" output code=0
    ln -sf zvec.so "$renamed"
    output="$(with_scan_dir_zvec "$renamed" bin/lint.sh 2>&1)" || code=$?
    rm -f "$renamed"
    printf '%s\n' "$output"
    [ "$code" -ne 0 ] && grep -q 'zvec extension is still loaded in the analysis environment' <<<"$output"
}

if [ "${PROBE_SKIP_LINT:-0}" = "1" ]; then
    # PHP 8.6 has no supported PHP-CS-Fixer build yet; lint CI stays on PHP 8.4.
    record lint SKIP
    record lint-scan-dir SKIP
else
    run_probe lint bin/lint.sh
    run_probe lint-scan-dir probe_lint_scan_dir
fi
run_probe lint-fail-fast probe_lint_fail_fast
# run-tests.php also exits 0 when it skips the test, for example because the extension did not load,
# so only a PASS line for this test counts.
# shellcheck disable=SC2329 # Passed to run_probe by name.
probe_phpt() {
    local test="tests/test_collection_options.phpt" output code=0
    output="$(php run-tests.php -q --show-diff "$test" 2>&1)" || code=$?
    printf '%s\n' "$output"
    if [ "$code" -ne 0 ]; then
        return "$code"
    fi
    if ! grep -q "PASS.*\[$test\]" <<<"$output"; then
        echo "$test did not run: skipped or missing from the output above" >&2
        return 1
    fi
}

run_probe phpt probe_phpt

echo "Probe summary: ${results[*]}"
exit "$failed"
