#!/usr/bin/env bash
# Run all static analysis, linters and formatter checks. --fix applies fixes first.
# Needs composer dependencies (composer install), clang-format, clang-tidy, shellcheck and hadolint.
set -uo pipefail
cd "$(dirname "$0")/.." || exit 1

FIX=0
[ "${1:-}" = "--fix" ] && FIX=1
failed=()

step() {
    local name="$1"; shift
    echo "==> $name"
    "$@" || failed+=("$name")
}

# C++ sources of the FFI adapter and of the PHP extension (no vendored code lives here).
cpp_sources() {
    git ls-files -z 'ffi/*.cc' 'ffi/*.h' 'php-ext/*.cc' 'php-ext/*.h'
}

# Every tracked shell script: by extension, plus extensionless files with a shell shebang.
shell_scripts() {
    local file
    while IFS= read -r -d '' file; do
        case "$file" in
            *.sh) printf '%s\0' "$file"; continue ;;
            *.*) continue ;;
        esac
        if [ -f "$file" ] && head -n 1 "$file" 2>/dev/null | grep -aqE '^#!.*[/ ](ba|da|k)?sh( |$)'; then
            printf '%s\0' "$file"
        fi
    done < <(git ls-files -z)
}

# Isolation for PHP-CS-Fixer, PHPStan and Rector. All three run inside a PHP process,
# so they see whatever that process has loaded — and this repository also builds a PHP
# extension (php-ext/, the legacy `zvec`), which a contributor can have installed and
# enabled in php.ini, conf.d, or a directory named by `PHP_INI_SCAN_DIR`. The lint
# result would then depend on the machine instead of on the working tree, which is what
# happened in #246. PHP-CS-Fixer tokenizes files and never resolves the project's
# classes, but it still runs in a PHP process, so it goes through the same isolated
# environment (#188, #280).
#
# `-n` is not usable here. PHPStan needs the Phar class and Rector needs `PhpToken` from
# the tokenizer extension, and on the CI image those come from conf.d inis, which `-n`
# drops: `lint` failed in #259 with `Class "Phar" not found` and `Class "PhpToken" not
# found`. So instead of dropping every ini, the machine's php.ini is replaced by one
# generated per run, and the scanned ini files (conf.d and `PHP_INI_SCAN_DIR`) are
# copied to a private scan directory with `zvec` extension lines removed. All other
# scanned ini lines stay, so the extensions the tools need (Phar, tokenizer, FFI, ...)
# keep loading. `PHPRC` and `PHP_INI_SCAN_DIR` are environment variables and are
# inherited, so this also reaches the processes PHPStan starts for itself — it restarts
# with `PHP_BINARY -d ...` and starts parallel workers, which drop `-n`.
#
# What the replaced php.ini took with it has to be put back explicitly:
#   - extension_dir: on a Homebrew/pecl setup it is set in php.ini, while the conf.d
#     entries name their extension without a path, so without it every extension
#     installed that way fails to load.
#   - memory_limit: without it the limit is the built-in 128M, far less than what the
#     analysis gets today.
#   - FFI, but only where the analysis would otherwise have none: phpstan.neon ignores
#     undefined FFI methods and properties, not a missing FFI class, so without FFI the
#     analysis reports errors on src/. Probed in the same isolated environment the tools
#     run in, and then written to the ini — which every one of those processes loads, so
#     it is not also passed as `-d`, or PHP would load it twice and warn.
# If `zvec` is still loaded after the isolation (for example a scan file enables it
# under a different filename), the script fails fast with a clear message instead of
# running the analysis with the machine's extension.
# Scratch files never fall back to /tmp: use TMPDIR when it is set, otherwise
# ~/tmp (created on demand), and the ignored repo-local tmp/ if HOME is unset too.
if [ -n "${TMPDIR:-}" ]; then
    lint_tmp="$TMPDIR"
elif [ -n "${HOME:-}" ]; then
    lint_tmp="$HOME/tmp"
else
    lint_tmp="$PWD/tmp"
fi
mkdir -p "$lint_tmp" || exit 1
ANALYSIS_INI=""
ANALYSIS_SCAN_DIR=""
trap 'rm -rf "${ANALYSIS_INI:-}" "${ANALYSIS_SCAN_DIR:-}"' EXIT
ANALYSIS_INI="$(mktemp "$lint_tmp/zvec-lint-ini.XXXXXX")" || exit 1
ANALYSIS_SCAN_DIR="$(mktemp -d "$lint_tmp/zvec-lint-scan.XXXXXX")" || exit 1
: >"$ANALYSIS_INI"
php_extension_dir="$(php -r 'echo (string) ini_get("extension_dir");' 2>/dev/null || true)"
# Quoted, so a path with a space is fine; a quote or a newline cannot be expressed in an
# ini value at all, and such a path is left out rather than written out broken.
case "$php_extension_dir" in
    *'"'* | *$'\n'*) php_extension_dir="" ;;
esac
if [ -n "$php_extension_dir" ]; then
    printf 'extension_dir="%s"\n' "$php_extension_dir" >"$ANALYSIS_INI"
fi
# Copy every currently scanned ini file into the private scan directory, dropping
# extension lines that name zvec. The copies keep the order reported by PHP and their
# other directives, so conf.d extensions such as Phar and tokenizer stay available.
# shellcheck disable=SC2016 # Single-quoted PHP code: dollar signs are PHP variables.
if ! php -r '
    $outDir = $argv[1];
    $scanned = php_ini_scanned_files();
    if ($scanned === false) {
        exit(0);
    }
    $index = 0;
    foreach (explode(",", $scanned) as $path) {
        $path = trim($path);
        if ($path === "") {
            continue;
        }
        $contents = @file_get_contents($path);
        if ($contents === false) {
            fwrite(STDERR, "bin/lint.sh: cannot read scanned ini file: $path\n");
            exit(1);
        }
        $kept = [];
        foreach (preg_split("/\r\n|\n|\r/", $contents) as $line) {
            if (preg_match("/^\s*(?:zend_)?extension\s*=\s*(.*)$/i", $line, $match)) {
                $value = trim($match[1]);
                if ($value !== "" && ($value[0] === "\"" || $value[0] === "\x27")) {
                    $quote = $value[0];
                    $end = strpos($value, $quote, 1);
                    $value = $end === false ? substr($value, 1) : substr($value, 1, $end - 1);
                } else {
                    $value = trim(preg_split("/[;#]/", $value, 2)[0]);
                }
                $base = strtolower(basename($value));
                if ($base === "zvec" || $base === "zvec.so" || $base === "zvec.dll") {
                    continue;
                }
            }
            $kept[] = $line;
        }
        $name = sprintf("%03d-%s", $index++, basename($path));
        if (file_put_contents($outDir . "/" . $name, implode("\n", $kept) . "\n") === false) {
            fwrite(STDERR, "bin/lint.sh: cannot write filtered ini file: $name\n");
            exit(1);
        }
    }
' "$ANALYSIS_SCAN_DIR"; then
    echo "bin/lint.sh: failed to prepare the isolated PHP scan directory" >&2
    exit 1
fi

analysis_env() {
    env PHPRC="$ANALYSIS_INI" PHP_INI_SCAN_DIR="$ANALYSIS_SCAN_DIR" "$@"
}

zvec_probe="$(analysis_env php -r 'echo "\n" . (extension_loaded("zvec") ? "1" : "0");' 2>/dev/null | tail -n 1)" || zvec_probe=""
if [ "$zvec_probe" = "1" ]; then
    echo "bin/lint.sh: the zvec extension is still loaded in the analysis environment;" >&2
    echo "remove or disable it in conf.d or PHP_INI_SCAN_DIR and retry" >&2
    exit 1
fi
if [ "$zvec_probe" != "0" ]; then
    echo "bin/lint.sh: cannot start PHP in the analysis environment" >&2
    exit 1
fi
PHP_ANALYSIS_FLAGS=(-d memory_limit=-1)
if ! analysis_env php -r 'exit(extension_loaded("FFI") ? 0 : 1);' 2>/dev/null; then
    printf 'extension=ffi\n' >>"$ANALYSIS_INI"
fi

php_analysis() {
    analysis_env php "${PHP_ANALYSIS_FLAGS[@]}" "$@"
}

if [ "$FIX" = 1 ]; then
    php_analysis vendor/bin/rector process --no-progress-bar || true
    php_analysis vendor/bin/php-cs-fixer fix || true # exits non-zero when it changed files
    cpp_sources | xargs -0 -r clang-format -i || true
fi

# PHP-CS-Fixer refuses to run on a PHP version newer than it knows. That is a gap in the
# tool, not a problem in the code, so it is a warning; CI runs a supported version (#315).
php_cs_fixer() {
    local output code=0
    output="$(php_analysis vendor/bin/php-cs-fixer fix --dry-run --diff 2>&1)" || code=$?
    printf '%s\n' "$output"
    if [ "$code" -ne 0 ] && grep -q 'currently supports PHP syntax only up to' <<<"$output"; then
        echo "WARNING: php-cs-fixer skipped, it does not support this PHP version" >&2
        return 0
    fi
    return "$code"
}

step "php-cs-fixer" php_cs_fixer
step "phpstan" php_analysis vendor/bin/phpstan analyse --no-progress
step "rector" php_analysis vendor/bin/rector process --dry-run --no-progress-bar
step "clang-format" bash -c "$(declare -f cpp_sources); cpp_sources | xargs -0 -r clang-format --dry-run --Werror"
# clang-tidy needs the SDK headers (./fetch_zvec_sdk.sh) and the PHP headers. A machine
# without them gets a warning, CI fails.
clang_tidy() {
    local missing="" includes jobs code=0
    command -v clang-tidy >/dev/null || missing="clang-tidy"
    command -v php-config >/dev/null || missing="$missing php-config"
    [ -d sdk/include/zvec ] || missing="$missing sdk/include"
    if [ -n "$missing" ]; then
        echo "WARNING: clang-tidy skipped, missing: $missing" >&2
        [ -z "${CI:-}" ]
        return
    fi
    jobs="$(getconf _NPROCESSORS_ONLN 2>/dev/null || echo 2)"
    read -r -a includes <<<"$(php-config --includes)"
    git ls-files -z 'ffi/*.cc' 'php-ext/*.cc' | xargs -0 -P "$jobs" -I{} clang-tidy --quiet {} -- \
        -x c++ -std=c++17 -DCOMPILE_DL_ZVEC -Isdk/include -Iphp-ext "${includes[@]}" || code=$?
    return "$code"
}

step "clang-tidy" clang_tidy
step "ffi-headers" php_analysis .github/scripts/check-ffi-headers.php
step "ffi-headers-self-test" php_analysis .github/scripts/check-ffi-headers.php --self-test
step "shellcheck" bash -c "$(declare -f shell_scripts); shell_scripts | xargs -0 -r shellcheck"
step "hadolint" bash -c "git ls-files -z '*Dockerfile*' | xargs -0 -r hadolint"

if [ "${#failed[@]}" -gt 0 ]; then
    echo "Failed: ${failed[*]}" >&2
    exit 1
fi
echo "All checks passed."
