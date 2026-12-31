# AGENTS.md — php-zvec

PHP FFI bindings for [Alibaba's zvec](https://github.com/alibaba/zvec) vector database.

The development process (issues, worktrees, review, CI, merge) is in
[docs/workflow.md](docs/workflow.md), the release process in
[docs/release-workflow.md](docs/release-workflow.md). The default branch is `main`.
Everything — code, comments, docs, commits, issues — is written in English
(Polish only as test data).

## Project Structure

```
php-zvec/
├── src/ZVec.php              # Barrel file (requires all classes) + ZVec class
├── src/ZVecException.php     # Custom exception class
├── src/ZVecCollectionOptions.php  # Collection open/create options
├── src/ZVecCollectionStats.php    # Collection statistics
├── src/ZVecFieldSchema.php        # Schema introspection for a single field
├── src/ZVecIndexParams.php        # Index creation parameters (HNSW, Flat, IVF, etc.)
├── src/ZVecVectorQuery.php        # Vector query builder
├── src/ZVecGroupByVectorQuery.php # Group-by vector query builder
├── src/ZVecSchema.php             # Schema definition (field types, metrics, vectors)
├── src/ZVecDoc.php                # Document handle (getters/setters, serialization)
├── src/ZVecDocIterator.php        # Full-scan document iterator (iterDocs)
├── src/ZVecReRanker.php      # Base re-ranker class
├── src/ZVecRerankedDoc.php   # Reranked document class
├── src/ZVecRrfReRanker.php   # RRF re-ranker
├── src/ZVecWeightedReRanker.php # Weighted re-ranker
├── src/embeddings/           # Embedding function interfaces and implementations
├── examples/                 # Usage examples
├── ffi/                      # C++ FFI bridge (zvec_ffi.h, zvec_ffi_php.h, zvec_ffi.cc, CMakeLists.txt)
├── src/Installer.php         # Composer CLI installer for FFI shared library
├── bin/zvec-install          # CLI tool entry point for FFI library download
├── composer.json             # Composer package definition
├── tests/                    # Test files (.phpt format)
├── test_dbs/                 # Test database directory (content ignored by git)
├── fetch_zvec_sdk.sh         # Downloads the official prebuilt zvec SDK into sdk/ (pinned SHA-256)
├── build_ffi.sh              # Builds only the FFI shared library (requires sdk/)
├── build_zvec.sh             # Orchestrator: fetch SDK + build FFI shared library
├── .github/scripts/          # CI helpers (container builds, test runners)
├── bin/                      # lint.sh, pick-issue.sh, worktree*.sh, zvec-install
├── sdk/                      # Official zvec SDK: include/, lib/libzvec.*, data/ (not committed)
└── zvec/                     # Optional local clone of upstream sources, for reference only (not committed)
```

## Build Commands

We do not build zvec from source. We use the official prebuilt SDK from
[alibaba/zvec releases](https://github.com/alibaba/zvec/releases) and only compile
our adapter (`ffi/zvec_ffi.cc`) against it.

### Step 1: Fetch the zvec SDK

```bash
./fetch_zvec_sdk.sh [version]
```

Default version is `v0.9.0`. The SDK lands in `sdk/`; the stamp
`sdk/.zvec_sdk_version` skips the download when it already matches. Each
version/asset needs a SHA-256 in `expected_sha256()` (or `ZVEC_SDK_SHA256`).
Upstream ships SDKs for Linux x86_64/aarch64 (glibc and musl) and macOS arm64/x86_64.

The glibc/musl choice must match the **PHP binary**, not the machine: a glibc
host with `musl-tools` installed has `/lib/ld-musl-*.so.1` present, but a
musl SDK loaded into glibc PHP fails at `ZVec::ffi()` with
`libc.musl-x86_64.so.1: cannot open shared object file`. `fetch_zvec_sdk.sh`
inspects `ldd $(command -v php)` for this reason; set `PHP_BINARY` to probe a
different interpreter. If you switch SDKs, delete `sdk/` and
`ffi/build/` — `copy_if_different` in `ffi/CMakeLists.txt` leaves a stale
`libzvec.so` next to the adapter otherwise.

### Step 2: Build the FFI shared library (requires sdk/)

```bash
./build_ffi.sh [extra cmake args]
```

This builds `ffi/build/libzvec_ffi.{so,dylib}` and copies `libzvec.{so,dylib}`
next to it (the jieba dictionary is embedded in zvec v0.9.0). The adapter finds libzvec via
rpath `$ORIGIN` / `@loader_path`. Linux builds link `libstdc++`/`libgcc`
statically by default (`ZVEC_FFI_STATIC_LIBSTDCXX=ON`), matching the SDK's local
`operator new`/`operator delete` (#228); macOS uses the shared system libc++.
If `ffi/build` was configured before this default changed, delete `ffi/build`
or pass `-DZVEC_FFI_STATIC_LIBSTDCXX=ON` (see `.github/scripts/build-ffi-linux.sh`).

### Build both in one command (orchestrator)

```bash
./build_zvec.sh [version]
```

This calls `fetch_zvec_sdk.sh` then `build_ffi.sh`.

### zvec singleton rule (#215)

Never call `zvec::GlobalConfig::Instance()` (or any other
`ailego::Singleton<T>::Instance()`) inline from our code. libzvec exports the
singleton object but keeps its init guard local, so an inline instantiation
in our module constructs a second copy and double-destroys it at exit (heap
corruption, SIGABRT). Resolve the instance inside libzvec instead (see
`global_config_ptr()` in `ffi/zvec_ffi.cc`). On v0.9.0 macOS `dlsym`
resolves the exported `Instance()`; Linux v0.9.0 hides `Instance()` and
exports only the singleton object, so the adapter locates the local init
guard in libzvec.so's ELF `.symtab` and runs the guard sequence with
placement new. The official C API (`zvec_initialize()`) is in a separate
self-contained `libzvec_c_api.so` with its own copy of `GlobalConfig`; it
cannot configure `libzvec.so`.

Linux builds embed libstdc++ by default (`-DZVEC_FFI_STATIC_LIBSTDCXX=ON`);
keep `-Wl,--exclude-libs,ALL` in `ffi/CMakeLists.txt`. Without it the embedded
runtime is exported, gets mixed with the system libstdc++ that PHP loads via
libxml2/libicu, and `schema()` segfaults. Keeping the embedded runtime also
matches the SDK's local `operator new`/`operator delete`, so the adapter does
not import the dynamic libstdc++ operators (#228).

### Build PHP extension (requires sdk/)

```bash
./php-ext/build_ext.sh
```

### Run the integration test suite

```bash
# Probe whether FFI is compiled in; add -d extension=ffi only when it is not.
PHP_FFI_ARGS=(-n)
if ! php -n -r 'exit(extension_loaded("FFI") ? 0 : 1);'; then
    PHP_FFI_ARGS+=(-d extension=ffi)
fi
php run-tests.php "${PHP_FFI_ARGS[@]}" tests/
```

> **Note:** The goal is *FFI enabled, legacy `zvec` extension disabled*.
> Getting only one of the two produces a silently useless run:
>
> - Without `-n`, a machine with the legacy `zvec` PHP extension (v0.4.10,
>   `php-ext/`) loaded from `php.ini` shadows the FFI classes: `src/ZVec.php`
>   and its 18 guarded sibling `src/` files return early
>   (`if (extension_loaded('zvec')) return;`). The no-op is intentional and
>   documented (#278): existing global-class code keeps working, while the
>   barrel returns before its `require_once` calls, the global alias block does
>   not run, and FFI-only classes like `ZVecIndexParams` never load. PHP still
>   early-binds the top-level `CrazyGoat\ZVec\ZVec` class declaration from
>   `src/ZVec.php`, but it has no loaded FFI implementation and must not be
>   used. This is legacy extension mode, not FFI mode. `src/Installer.php` is
>   the only `src/` file without the guard; it stays namespaced
>   (`CrazyGoat\ZVec\Installer`) with no global alias because it does not
>   collide with extension globals, and it remains loadable in legacy mode
>   (#188, #278).
> - With `-n` alone, FFI is **also** lost wherever it comes from a conf.d ini
>   rather than being compiled in. Every test then reports SKIP with
>   `reason: FFI extension not available` — on a machine where FFI is
>   perfectly available. A run with ~170 skips is a broken run, not a pass.
>
> Passing `-d extension=ffi` only when FFI is not compiled in (the same probe
> pattern used in `.github/scripts/run-tests.sh` and
> `.github/scripts/check-valgrind-mismatch.sh`) keeps both goals true on hosts
> where FFI is built in *and* on hosts where it is a shared extension. Adding
> `-d extension=ffi.so` unconditionally emits "Unable to load dynamic library
> 'ffi.so'" and fails on hosts where FFI is compiled in. Sanity check before
> trusting a full run:
> `Tests skipped` must be `0`.

### Run .phpt tests (standard PHP test format)

```bash
# Probe FFI once per shell (same pattern as .github/scripts/run-tests.sh)
PHP_FFI_ARGS=(-n)
if ! php -n -r 'exit(extension_loaded("FFI") ? 0 : 1);'; then
    PHP_FFI_ARGS+=(-d extension=ffi)
fi

# Run all phpt tests
php run-tests.php "${PHP_FFI_ARGS[@]}" tests/

# Run single phpt test
php run-tests.php "${PHP_FFI_ARGS[@]}" tests/test_error_handling.phpt

# Run with verbose output
php run-tests.php "${PHP_FFI_ARGS[@]}" -v tests/
```

The `run-tests.php` script is bundled with this project (from php-src).
It parses `.phpt` files and executes the PHP code within `--FILE--` sections.

### Run legacy PHP test scripts

Legacy scripts need the same flags as the suite, so they exercise the FFI
bindings rather than a pre-installed `zvec` extension (#188):

```bash
# Run a single test
php "${PHP_FFI_ARGS[@]}" tests/test_error_handling.php

# Run all tests (old format)
for f in tests/*.php; do php "${PHP_FFI_ARGS[@]}" "$f"; done
```

> **Note:** `run-tests.php` extracts each `.phpt` body to
> `tests/<name>.php.tmp-extract`, so running the suite never touches the
> hand-written `tests/<name>.php` files (#187).

> **Note:** A failed or expected-fail test keeps its debug artifacts next to
> the `.phpt` (`.diff`, `.exp`, `.log`, `.out`, `.sh`, `.stdin`,
> `.post`, `.mem`, `.php.tmp-extract`, `.skip.php`, `.clean.php`,
> `.preload.php`, `.phps`). All of them are git-ignored, so
> `git status` stays clean, but they accumulate on disk. Remove them when
> you no longer need them with `git clean -ndX tests/` (dry run) and then
> `git clean -fdX tests/`. Never use `git add -A` to clean up `tests/`: it
> commits any new untracked file, and hand-written `tests/*.php` files are
> deliberately not git-ignored. `tests/test_runner_artifacts_gitignore.phpt`
> pins the suffix list (#194).

### Run all tests (both formats)

```bash
# Build first if needed
./build_zvec.sh

# Run all tests (phpt suite); PHP_FFI_ARGS comes from the probe above
php run-tests.php "${PHP_FFI_ARGS[@]}" tests/

# Run legacy scripts
for f in tests/*.php; do php "${PHP_FFI_ARGS[@]}" "$f"; done
```

## Testing Requirements

After every feature implementation, **ALL tests must pass** before the task is considered complete:

### Pre-commit Test Checklist

Before opening a pull request:

1. **Build the FFI library** (if C++ changes):
   ```bash
   # If zvec version changed (add its SHA-256 to fetch_zvec_sdk.sh and src/Installer.php):
   ./fetch_zvec_sdk.sh v0.9.0

   # Rebuild FFI wrapper (always if ffi/*.cc or ffi/*.h changed):
   ./build_ffi.sh

   # Or use the orchestrator for both:
   ./build_zvec.sh
   ```

2. **Run all .phpt tests**:
   ```bash
   PHP_FFI_ARGS=(-n)
   if ! php -n -r 'exit(extension_loaded("FFI") ? 0 : 1);'; then
       PHP_FFI_ARGS+=(-d extension=ffi)
   fi
   php run-tests.php "${PHP_FFI_ARGS[@]}" tests/
   ```
   Must report `Tests skipped: 0`. A larger skip count means FFI was not loaded.

3. **Run all tests**:
   ```bash
   php run-tests.php "${PHP_FFI_ARGS[@]}" tests/
   for f in tests/*.php; do php "${PHP_FFI_ARGS[@]}" "$f"; done   # legacy scripts
   ```

4. **Check cross-boundary new/delete (Linux, valgrind):**
   ```bash
   .github/scripts/check-valgrind-mismatch.sh
   ```
   Must print no `Mismatched free` reports (#228). CI runs it on glibc builds;
   macOS has no valgrind.

5. **Verify test databases cleaned up:**
   ```bash
   ls test_dbs/
   # Should be empty (except .gitignore)
   ```

6. **Verify no runner artifacts show as untracked:**
   ```bash
   git status --porcelain
   ```
   Should show only your intended changes. Files a failed run leaves in
   `tests/` are git-ignored; delete them with `git clean -fdX tests/` when
   you no longer need the debug output (#194).

### Test Requirements for New Features

Every new feature MUST include:

1. **Unit test(s)** in `tests/test_<feature>.phpt` format
2. **Cleanup with `try-finally`** to prevent temp directory leaks
3. **Unique temp directory names** using `uniqid()` to avoid conflicts
4. **No segfaults or crashes** on error conditions

### Example Test Template

```php
--TEST--
Feature name: brief description
--SKIPIF--
<?php if (!extension_loaded('ffi')) die('skip FFI extension not available'); ?>
--FILE--
<?php
require_once __DIR__ . '/../src/ZVec.php';
ZVec::init(logType: ZVec::LOG_CONSOLE, logLevel: ZVec::LOG_WARN);

$path = __DIR__ . '/../test_dbs/feature_' . uniqid();
try {
    // Test code here
    echo "Feature works\n";
} finally {
    exec("rm -rf " . escapeshellarg($path));
}
?>
--EXPECT--
Feature works
```

## Lint, static analysis and CI

```bash
bin/lint.sh          # check only; runs every step; `composer lint` calls it
bin/lint.sh --fix    # rector + php-cs-fixer + clang-format first, then the checks
```

Steps: PHP-CS-Fixer (`--dry-run`, PSR-12, config `.php-cs-fixer.dist.php`), PHPStan
(`phpstan.neon`, level 2 on `src/`; raise it in small follow-ups, never lower it),
Rector (`--dry-run`, `rector.php`), clang-format (`--dry-run --Werror` on `ffi/` and
`php-ext/`, style in `.clang-format`), the FFI header signature guard
(`.github/scripts/check-ffi-headers.php` plus its `--self-test`), shellcheck on
every tracked shell script and hadolint on Dockerfiles (none today). A missing tool is a failure. Needs
`composer install`, `clang-format` 23 (CI pins `clang-format==23.1.2`), `shellcheck` and
`hadolint`. Rector skips are documented in `rector.php`; do not "fix" them (for example
`ZVecDocIterator::$collection` is never read on purpose).

PHP-CS-Fixer, PHPStan and Rector run with the machine's **main** `php.ini` replaced
by a generated one, and with a private `PHP_INI_SCAN_DIR` scan directory. This isolation
has the same reason as the test suite's `-n` (#188): this repository also builds a PHP
extension (`php-ext/`, the legacy `zvec`), and a copy of it can be installed locally.
A copy can be enabled in `php.ini`, in `conf.d`, or in a directory named by
`PHP_INI_SCAN_DIR`. All three tools work inside a PHP process, so whatever that process
loads is what they see. Without the isolation, the lint result depends on the machine
instead of on the working tree, which is how a Rector finding in #246 showed up in CI
but not locally. PHP-CS-Fixer tokenizes files and never resolves the project's classes,
but it still runs in a PHP process, so it uses the same isolated environment (#280).

`bin/lint.sh` copies each currently scanned ini file to the private scan directory. The
copies keep the order and all other directives, so conf.d extensions such as `Phar`,
tokenizer and FFI stay available. The copies remove only `extension` and
`zend_extension` lines that name `zvec` (bare name, `.so`, `.dll` or a path to it). As
a result, a `zvec` extension enabled in `php.ini`, `conf.d` or `PHP_INI_SCAN_DIR` does
not reach the three tools. If `zvec` is still loaded after the isolation (for example
from a scan file that enables a renamed file), `bin/lint.sh` fails fast with a clear
message.

`php -n` is **not** how this is done, for two reasons:

- PHPStan needs the `Phar` class and Rector needs `PhpToken` from the tokenizer
  extension. On the CI image those come from conf.d inis, which `-n` drops: the first
  push of #259 failed `lint` with `Class "Phar" not found` and
  `Class "PhpToken" not found`.
- `-n` does not reach the processes PHPStan starts for itself. It restarts with
  `PHP_BINARY -d …` and starts parallel workers, and those load the machine's
  `php.ini` again — verified with `ps` while it runs. `PHPRC` and
  `PHP_INI_SCAN_DIR` are environment variables, so they are inherited.

The generated ini copies `extension_dir`, because the scanned entries name their
extension without a path and on a Homebrew/pecl setup `extension_dir` is set in
`php.ini`. This also makes the FFI fallback work for a shared `ffi.so`.

What `bin/lint.sh` does, and how to repeat it by hand:

```bash
# Use the same scratch directory rule as bin/lint.sh (#283): no /tmp fallback.
if [ -n "${TMPDIR:-}" ]; then lint_tmp="$TMPDIR"
elif [ -n "${HOME:-}" ]; then lint_tmp="$HOME/tmp"
else lint_tmp="$PWD/tmp"; fi
mkdir -p "$lint_tmp"
# The ini PHP is told to load instead of the machine's main php.ini.
i=""; d=""
trap 'rm -rf "${i:-}" "${d:-}"' EXIT
i="$(mktemp "$lint_tmp/zvec-lint-ini.XXXXXX")" || exit 1
# The private scan directory that replaces conf.d and PHP_INI_SCAN_DIR.
d="$(mktemp -d "$lint_tmp/zvec-lint-scan.XXXXXX")" || exit 1
php_extension_dir="$(php -r 'echo (string) ini_get("extension_dir");' 2>/dev/null || true)"
case "$php_extension_dir" in
    *'"'* | *$'\n'*) php_extension_dir="" ;;
esac
if [ -n "$php_extension_dir" ]; then
    printf 'extension_dir="%s"\n' "$php_extension_dir" > "$i"
fi
php -r '
    $outDir = $argv[1];
    $scanned = php_ini_scanned_files();
    if ($scanned === false) { exit(0); }
    $index = 0;
    foreach (explode(",", $scanned) as $path) {
        $path = trim($path);
        if ($path === "") { continue; }
        $contents = @file_get_contents($path);
        if ($contents === false) {
            fwrite(STDERR, "bin/lint.sh: cannot read scanned ini file: $path\n"); exit(1);
        }
        $kept = [];
        foreach (preg_split("/\r\n|\n|\r/", $contents) as $line) {
            if (preg_match("/^\s*(?:zend_)?extension\s*=\s*(.*)$/i", $line, $m)) {
                $v = trim($m[1]);
                if ($v !== "" && ($v[0] === "\"" || $v[0] === "\x27")) {
                    $q = $v[0]; $p = strpos($v, $q, 1);
                    $v = $p === false ? substr($v, 1) : substr($v, 1, $p - 1);
                } else {
                    $v = trim(preg_split("/[;#]/", $v, 2)[0]);
                }
                $base = strtolower(basename($v));
                if ($base === "zvec" || $base === "zvec.so" || $base === "zvec.dll") { continue; }
            }
            $kept[] = $line;
        }
        $name = sprintf("%03d-%s", $index++, basename($path));
        if (file_put_contents($outDir . "/" . $name, implode("\n", $kept) . "\n") === false) {
            fwrite(STDERR, "bin/lint.sh: cannot write filtered ini file: $name\n"); exit(1);
        }
    }
' "$d" || { echo "bin/lint.sh: failed to prepare the isolated PHP scan directory" >&2; exit 1; }
zvec_probe="$(env PHPRC="$i" PHP_INI_SCAN_DIR="$d" php -r 'echo "\n" . (extension_loaded("zvec") ? "1" : "0");' 2>/dev/null | tail -n 1)" || zvec_probe=""
if [ "$zvec_probe" = "1" ]; then
    echo "bin/lint.sh: the zvec extension is still loaded in the analysis environment;" >&2
    echo "remove or disable it in conf.d or PHP_INI_SCAN_DIR and retry" >&2
    exit 1
fi
if [ "$zvec_probe" != "0" ]; then
    echo "bin/lint.sh: cannot start PHP in the analysis environment" >&2; exit 1
fi
if ! env PHPRC="$i" PHP_INI_SCAN_DIR="$d" php -r 'exit(extension_loaded("FFI") ? 0 : 1);' 2>/dev/null; then
    printf 'extension=ffi\n' >> "$i"
fi

env PHPRC="$i" PHP_INI_SCAN_DIR="$d" php -d memory_limit=-1 vendor/bin/php-cs-fixer fix --dry-run --diff
env PHPRC="$i" PHP_INI_SCAN_DIR="$d" php -d memory_limit=-1 vendor/bin/phpstan analyse --no-progress
env PHPRC="$i" PHP_INI_SCAN_DIR="$d" php -d memory_limit=-1 vendor/bin/rector process --dry-run
```

`-d memory_limit=-1` replaces the built-in 128M, because the replaced `php.ini` is where
the real limit usually is. The conditional line adds `extension=ffi` to the generated ini
only where the isolated environment has no FFI — `phpstan.neon` ignores undefined FFI
methods and properties, not a missing FFI class, so without FFI the analysis reports errors
on `src/`. The probe asks the current PHP whether it has FFI in exactly this environment
first, so nothing is loaded twice on any machine. The ini and the scan directory are what
PHPStan's restarted processes load too, which is why FFI is not also passed as `-d`: PHP
would load it twice and warn.

Setting up a fresh worktree: `bin/worktree.sh <issue>` runs `bin/worktree-setup.sh`
(`composer install`, then `./build_zvec.sh` for the FFI adapter the tests load). Nothing
binds a host port, so worktrees do not collide.

CI (`.github/workflows/build.yml`) runs on pull requests and pushes to `main` and the `zvec-*` version branches. `changes`
detects documentation-only changes and `docs` checks them fast. `lint`, the
`ffi - <platform>` matrix and `ext - PHP 8.4/8.6` run only for code changes (README,
CHANGELOG, MIGRATION and AGENTS count as code because `tests/test_docs_consistency.phpt`
reads them). `ci-ok` aggregates everything and is the single required check.

## Version branches

Each supported zvec minor version has a `zvec-X.Y.x` branch; `main` bundles the newest one.
Fix a bug or security issue first on the **lowest** supported branch that has it, then carry
the fix up to every newer affected branch and `main`. Nothing older than zvec 0.7 gets fixes.
The steps are in [docs/workflow.md](docs/workflow.md#fixes-for-several-zvec-versions).

## Release notes

Every user-visible or process change gets an entry under `## [Unreleased]` in
`CHANGELOG.md` (Keep a Changelog). Pushing a `vX.Y.Z` tag runs `release.yml`, which
builds the FFI adapters and the extension and creates the GitHub Release with the notes
taken from the matching `## [X.Y.Z]` CHANGELOG section (see `docs/release-workflow.md`).
Keep the compare links at the bottom of the changelog valid; the docs test checks them.

## Code Style Guidelines

### PHP Version

PHP 8.1+ required. Always use `declare(strict_types=1);` at the top of every file.

### Namespaces & Imports

- Composer PSR-4 autoloading is configured for `CrazyGoat\ZVec\` namespace in `src/`.
- Global `ZVec*` class names are aliases registered at the bottom of
  `src/ZVec.php` (there is no Composer classmap) — no `require_once` needed
  when using Composer.
- No `use` import statements for global classes — reference them by their unqualified names.

### File Organization

- Each library class has its own file under `src/` (e.g., `src/ZVecException.php`,
  `src/ZVecSchema.php`, `src/ZVecDoc.php`).
- `src/ZVec.php` is a barrel file that requires all individual class files, providing
  backward compatibility for `require_once __DIR__ . '/../src/ZVec.php';`.
- Test/example files use `require_once __DIR__ . '/../src/ZVec.php';`.

### Naming Conventions

| Element            | Convention        | Example                             |
|--------------------|-------------------|-------------------------------------|
| Classes            | PascalCase        | `ZVec`, `ZVecSchema`, `ZVecDoc`     |
| Methods            | camelCase         | `createHnswIndex`, `addColumnInt64` |
| Constants          | UPPER_SNAKE_CASE  | `METRIC_IP`, `LOG_CONSOLE`, `TYPE_FLOAT` |
| Parameters         | camelCase         | `$fieldName`, `$queryVector`        |
| Private properties | camelCase (no `_` prefix) | `$handle`, `$closed`       |

#### Schema Field Method Conventions

`ZVecSchema` uses four naming patterns for field-adding methods:

| Pattern | Examples | Description |
|---------|----------|-------------|
| `add<Type>()` | `addInt64()`, `addString()`, `addBool()`, `addBinary()` | Scalar and primitive types — no prefix |
| `addArray<Type>()` | `addArrayInt32()`, `addArrayString()`, `addArrayBool()` | Array types — `Array` infix |
| `addVector<Type>()` | `addVectorFp32()`, `addVectorBinary64()` | Dense vector types — `Vector` prefix |
| `addSparseVector<Type>()` | `addSparseVectorFp32()`, `addSparseVectorFp16()` | Sparse vector types — `SparseVector` prefix |

The deprecated `addField*()` methods (`addFieldBinary()`, `addFieldArrayString()`, etc.) remain as backward-compatible aliases that emit `E_USER_DEPRECATED` warnings.

### Type System

- Use full type declarations on all properties, parameters, and return types.
- Use union types where needed: `FFI\CData|string $handleOrPk`.
- Use nullable types: `?string $filter = null`.
- Use PHPDoc `@param` / `@return` only when PHP's type system is insufficient
  (e.g., array generics): `@param float[] $vector`, `@return ZVecDoc[]`.
- Do NOT add redundant PHPDoc that merely restates the type signature.

### Error Handling

- Custom exception: `ZVecException extends RuntimeException`.
- All FFI calls must be followed by a status check via `self::checkStatus()`.
- The status code from the C library is passed as the exception code:
  `throw new ZVecException(FFI::string($status->message), $status->code)`.
- Let exceptions propagate — do not catch and suppress errors within the library.
- In test scripts, use try/catch for expected exceptions; use `assert()` or
  boolean flags for other assertions.

### Design Patterns

- **Singleton FFI**: The `FFI` instance is lazy-loaded via `private static ?FFI $ffi`.
  Access through `self::ffi()`.
- **Static factories**: `ZVec` uses `create()` and `open()` static methods,
  constructor is private.
- **Fluent / builder**: `ZVecSchema` and `ZVecDoc` methods return `$this` (`self`).
- **Getter/setter with fluent setters**: Data classes (`ZVecRerankedDoc`,
  `ZVecRrfReRanker`, `ZVecWeightedReRanker`) use `private` properties with
  public getters and setters. Setters return `self` for fluent chaining.
- **RAII**: `__destruct()` calls `close()` / resource-free methods.
- **Ownership tracking**: Use `$ownsHandle` boolean to decide if destructor frees.

### FFI-Specific Rules

- Runtime declarations come from `ffi/zvec_ffi_php.h`: `ZVec::ffi()` strips `#` lines and comments from that file and passes the result to `FFI::cdef()`. Keep both `ffi/zvec_ffi.h` (canonical, used by the C++ build) and `ffi/zvec_ffi_php.h` in sync with `ffi/zvec_ffi.cc` and with each other. `bin/lint.sh` runs `.github/scripts/check-ffi-headers.php` to fail on declaration drift (see `docs/ffi-bridge.md`).
- Manually allocate and free C string arrays with `FFI::new()` / `FFI::free()`.
- The adapter never hands out owned C strings for the caller to free (there is no `zvec_free_string`): copy strings out with `FFI::string()` at once. Free only adapter-allocated results with their `zvec_*_free` functions (serialized buffers, batch/query results) and PHP-allocated `FFI::new()` buffers with `FFI::free()`.

### alterColumn() Limitations

The `alterColumn()` method supports changing column data type (scalar numeric only) and renaming:

```php
// Rename only
$collection->alterColumn('old_name', newName: 'new_name');

// Change type only (INT64 -> FLOAT)
$collection->alterColumn('value', newDataType: ZVec::TYPE_FLOAT, nullable: true);
```

**Important limitations:**
- `nullable` must be explicitly specified when `newDataType` is provided — otherwise throws `ZVecException`
- Cannot rename AND change type in one call — requires two separate calls
- Cannot change nullable: true → false (only false → true or keep same)
- Only scalar numeric types: INT32, INT64, UINT32, UINT64, FLOAT, DOUBLE
- Data type constants: `TYPE_INT32=4`, `TYPE_INT64=5`, `TYPE_UINT32=6`, `TYPE_UINT64=7`, `TYPE_FLOAT=8`, `TYPE_DOUBLE=9`

### Bug Reproduction Tests

**When to write a bug test:**
- Any issue discovered in `ffi/` (C++ wrapper) must have a bug test
- Any issue discovered in `src/` (PHP bindings) must have a bug test
- Unexpected behavior, segfaults, or API inconsistencies

**Bug test naming:**
- Use sequential numbering: `bug_0001.php`, `bug_0002.php`, etc.
- Zero-padded 4 digits
- Place in `tests/` directory

**Bug test format:**
```php
<?php
/**
 * Bug reproduction: [Brief description]
 * 
 * Expected: [What should happen]
 * Actual: [What actually happens]
 * 
 * Status: [Known limitation / Fixed / In progress]
 * Location: [Which file/component is affected]
 */

require_once __DIR__ . '/../src/ZVec.php';
// ... test code ...
// If bug causes crash, comment out and document
```

**Examples:**
- `bug_0003.php` - segfault after `destroy()`
- `bug_0004.php` - `max_doc_count_per_segment` minimum threshold

### Comments

- Do NOT add inline comments unless explaining something non-obvious.
- Do NOT add class-level or method-level doc comments unless they provide
  information beyond what the type signature conveys.
- PHPDoc blocks are only for array generics and complex return types.

### Formatting

- 4-space indentation (no tabs).
- Opening braces on the same line as the declaration.
- Use named arguments for clarity in calls with many parameters:
  `logType: ZVec::LOG_CONSOLE`.
- Use arrow functions for short lambdas: `fn($v) => round($v, 2)`.

### Test Conventions

**Current format (.phpt):**
- Test files use `.phpt` format in `tests/` directory
- Each test uses `--TEST--`, `--SKIPIF--`, `--FILE--`, `--EXPECT--` sections
- Run via `php run-tests.php "${PHP_FFI_ARGS[@]}" tests/` (where `PHP_FFI_ARGS` probes `extension_loaded("FFI")` under `-n` and adds `-d extension=ffi` only when needed): `-n` avoids a legacy pre-installed `zvec` extension shadowing the FFI classes — see "Run the integration test suite"
- Each test creates unique temp directory with `uniqid()` and cleans up with `try-finally`
- **Test naming:**
  - `tests/bug_NNNN.php` (zero-padded 4-digit number) - bug reproduction scripts  
  - `tests/test_*.phpt` - feature/functionality tests (e.g., `test_alter_column.phpt`)

**A `.phpt` and a hand-written `.php` may share a base name.** Both are valid
tests. `run-tests.php` extracts each `.phpt` body to
`tests/<name>.php.tmp-extract` (never `tests/<name>.php`) precisely so the
hand-written file cannot be clobbered or deleted — see issue #187. Do not
"clean up" `tests/*.php.tmp-extract` with `git add -A`; they are gitignored.
Beware of `git add -A` in general here: the directory holds both tracked tests
and runner output.

**Legacy format (being migrated):**
- Old tests use standalone PHP scripts with `PASS:/FAIL:` output
- Each test creates its own temp directory and cleans up with `exec("rm -rf ...")`
- Exit with code 1 on any failure
- Will be migrated to `.phpt` format (task #24)

### Platform Notes

- Pre-built FFI adapters: `linux-x86_64`, `linux-aarch64` (manylinux_2_28, glibc 2.28+),
  `linux-musl-x86_64` and `linux-musl-aarch64` (Alpine). None for macOS: CI uses no macOS
  runners, so macOS arm64 and x86_64 build from source.
- Release assets hold only `libzvec_ffi`; `zvec-install` downloads `libzvec`
  from the upstream SDK release (SHA-256 pinned in `src/Installer.php`; the jieba
  dictionary is embedded since zvec v0.9.0).
- The FFI shared library is resolved from two locations (in order):
  1. `__DIR__ . '/../lib/libzvec_ffi.so'` — Composer-installed (via `vendor/bin/zvec-install`)
  2. `__DIR__ . '/../ffi/build/libzvec_ffi.so'` — locally built (via `./build_zvec.sh`)
- `libzvec.{so,dylib}` must sit in the same directory as `libzvec_ffi`.

### Memory Management

**FFI Memory Leaks:**
- Copy strings out of adapter buffers with `$str = FFI::string($ptr)` right away; do not free them (the adapter owns thread-local/holder storage). Free only PHP-allocated buffers with `FFI::free($ptr)` and adapter-allocated results with their `zvec_*_free` functions.
- Never store `FFI\CData` objects in long-lived variables
- Schema/collection handles are freed in destructors (`$ownsHandle` flag)

**Collection Lifecycle:**
- `close()` - calls upstream `Collection::close()` (flush + release files/lock), keeps data on disk, idempotent, and throws `ZVecException` if upstream refuses
- `destroy()` - removes entire directory (cannot reopen, object invalid)
- `__destruct()` calls `close()` automatically, and never throws — on failure it falls back to dropping the handle so the C++ object is not leaked
- After `destroy()`, any method call causes **segfault** (handle invalidated)
- A **failed** `close()` or `destroy()` must leave the object open and usable. Do not free the handle before the status is known: the C++ object is only safe to drop once upstream says the operation succeeded, or once it says the collection is closed regardless
- While a `ZVecDocIterator` is open, `close()` / `destroy()` / DDL / `optimize()` throw `FAILED_PRECONDITION`. Close iterators first — they auto-close when exhausted

### Memory Leak Regression Tests

The project includes regression tests to detect FFI memory leaks:

**Test files:**
- `tests/test_memory_collection_lifecycle.phpt` — 50x create/open/close/destroy cycle
- `tests/test_memory_deserialize_buffer.phpt` — 100x serialize/deserialize cycle
- `tests/test_memory_query_output_fields.phpt` — 100x query with/without output fields
- `tests/test_memory_init_error_path.phpt` — 20x init error/recovery cycles
- `tests/test_memory_delete_cstrings.phpt` — 30x insert/delete/fetch cycles

**Methodology:**
- PHP heap monitoring: `memory_get_usage()` delta between start and end
- Native memory monitoring: VmRSS from `/proc/self/status` (Linux only)
- Threshold: 500KB maximum growth per test scenario
- Each test uses `try-finally` with `uniqid()` temp directory cleanup

**Adding new memory tests:**
1. Create `tests/test_memory_<scenario>.phpt`
2. Record `memory_get_usage()` before the loop
3. Run the scenario N times (typically 20-100 iterations)
4. Record `memory_get_usage()` after the loop
5. Assert delta is within 500KB threshold
6. Use `try-finally` for cleanup

**VmRSS monitoring (optional, Linux only):**
```php
function getVmRSS(): int {
    $status = @file_get_contents('/proc/self/status');
    if ($status === false) return 0;
    if (preg_match('/^VmRSS:\s+(\d+)\s+kB$/m', $status, $m)) {
        return (int)$m[1];
    }
    return 0;
}
```

### Debug & Logging

```php
ZVec::init(
    logType: ZVec::LOG_CONSOLE,    // or LOG_FILE, LOG_NONE
    logLevel: ZVec::LOG_DEBUG,     // DEBUG, INFO, WARN, ERROR
    logDir: '/tmp/zvec_logs',      // for LOG_FILE mode
    queryThreads: 4,
    optimizeThreads: 2,
);
```

### Common Pitfalls

**Index Completeness:**
- After inserting docs, `index_completeness:0` until `optimize()` called
- Query works without optimize but slower (brute force scan)
- Always call `optimize()` before performance testing

**Destroy vs Close:**
```php
$c->close();     // Safe, can reopen later
$c->destroy();   // Data deleted forever, $c is now invalid!
```

**Thread Safety:**
- One `ZVec::init()` per process (call before any operations)
- Multiple collections can be open simultaneously
- Each collection handle is NOT thread-safe (use one handle per thread)
- The global collections registry is thread-safe (std::mutex + std::unordered_map)

**Temp Directory Pattern:**
```php
$path = __DIR__ . '/../test_dbs/test_name_' . uniqid();  // Unique per test in test_dbs/
// ... test code ...
exec("rm -rf " . escapeshellarg($path));   // Always cleanup
```

**Note:** The `test_dbs/` directory is committed to repo but its contents are ignored via `.gitignore`. This prevents cluttering the project root when tests fail.

## API Consistency

When implementing new features, maintain consistency with the official zvec SDKs:

### Reference Implementations

1. **Node.js API** (https://zvec.org/api-reference/nodejs/)
   - Best reference for TypeScript/JavaScript API patterns
   - Shows exact enum values, parameter names, default values
   - Example: `ZVecQuantizeType = { UNDEFINED: 0, FP16: 1, INT8: 2, INT4: 3 }`

2. **Python SDK** (`zvec/python/zvec/`)
   - Check `model/param/` for parameter classes (HnswIndexParam, etc.)
   - Check `typing/` for enum definitions
   - Check `tests/` for usage examples and edge cases

3. **C++ API** (`zvec/src/include/zvec/db/`)
   - Verify what the C++ layer actually supports
   - Check constructors in `index_params.h`, `options.h`
   - Confirm enum values in `type.h`

### Keeping PHP API Compatible

- Use identical enum values (e.g., `QUANTIZE_INT8 = 2` matches Node.js/Python)
- Use similar method names (camelCase in PHP vs snake_case in Python)
- Maintain same default values when applicable
- Document any intentional deviations

## Task Planning & Documentation

Task planning lives in GitHub issues. Pick the next issue with
`bin/pick-issue.sh` and follow [docs/workflow.md](docs/workflow.md) for the
worktree, review, PR and merge process. When work is complete, record what was
implemented in the issue discussion or PR description, not in a task file.

### Before Implementation Checklist

Before starting a new feature:

1. **Check zvec documentation**: https://zvec.org/en/docs/
2. **Check Node.js API**: https://zvec.org/api-reference/nodejs/ for reference implementation
3. **Check Python SDK** in `zvec/python/zvec/` for actual implementation details
4. **Look at C++ headers** in `zvec/src/include/zvec/db/` to verify what's supported

### After Implementation Checklist

When a task is completed:

1. **Record what was implemented** in the issue discussion or PR description
2. **Verify all tests pass** (see Testing Requirements section above)

### Example: Researching QuantizeType

When implementing quantize type support:
- Node.js API shows: `ZVecQuantizeType = { UNDEFINED: 0, FP16: 1, INT8: 2, INT4: 3 }`
- Python SDK shows: `QuantizeType.UNDEFINED`, `.FP16`, `.INT8`, `.INT4`
- C++ headers show: `QuantizeType` enum in `index_params.h`
- This confirms: values 0-3, supported on all index types (HNSW, Flat, IVF)

## Release Workflow

### Semantic Versioning

The minor version is the bundled zvec minor version (php-zvec `0.8.x` bundles zvec 0.8).
Fixes and features for the same zvec version bump the patch number. Details:
[docs/release-workflow.md](docs/release-workflow.md#2-choose-the-version).

### Release Command (`/release`)

When the user asks for a release, follow
[docs/release-workflow.md](docs/release-workflow.md). It is the single source for
the release steps; in short:

1. **Check the release gate**: the milestone `vX.Y.Z` has no open issues and the
   default branch has a green `ci-ok`.
2. **Choose the version** from the milestone title and the kind of changes (see
   "Choose the version" there).
3. **Prepare `CHANGELOG.md` in a pull request** from a `chore/release-vX.Y.Z` branch:
   rename `## [Unreleased]` to `## [X.Y.Z] - YYYY-MM-DD`, add a fresh `## [Unreleased]`,
   and keep the compare links in step. Push the branch and open the PR as in
   [docs/workflow.md](docs/workflow.md) (`git push -u origin HEAD`), titled
   `chore: release vX.Y.Z`; wait for `ci-ok` and squash merge.
4. **Tag the merge commit** on the default branch with an annotated tag and push it:
   `git tag -a vX.Y.Z -m "Release vX.Y.Z"`, then `git push origin vX.Y.Z`. Pushing the
   tag starts the `Release PHP Extension` workflow, which creates the GitHub Release and
   uploads the binaries.
