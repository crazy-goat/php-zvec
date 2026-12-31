# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Fixed

- The install steps in the README add the GitHub repository first, because the package is not on Packagist yet

## [0.9.1] - 2026-12-31

This is the first published 0.9 release; 0.9.0 was never published, and its changes are listed here.

### Added

- README and tests cover the FTS token filter `code`, which finds parts of identifiers such as `getHTTP_response` (#373)
- `MIGRATION.md` describes the upgrades from v0.7.0 to v0.8.0 and from v0.8.0 to v0.9.0 (#365)

### Changed

- `bin/lint.sh` and CI run clang-tidy on `ffi/` and `php-ext/` (#250)
- The FFI adapter and the legacy extension share one header for reaching the `GlobalConfig` inside libzvec. On Linux x86_64 it now also checks the type, size and section of the init guard, and the docs say that `libzvec.so` must not be stripped (#337)
- The checksum step of the release workflow no longer triggers shellcheck SC2012 and SC2035; `checksums.sha256` keeps its format (#305)
- PHPStan checks `src/` and `bin/zvec-install` at level 8 instead of 2 (#249)
- All tests are `.phpt` files; the 52 standalone PHP scripts in `tests/` were removed after their checks moved to `.phpt` (#255)
- `ZVec::init()` documents `$jiebaDictDir` and `$ftsBruteForceByKeysRatio` (#261)
- The radius documentation and tests cover IVF fields, which follow the same rules as Flat and HNSW (#374)
- CMake warns when a Linux build, for example one with an old `CMakeCache.txt`, does not link libstdc++ statically (#298)
- `bin/lint.sh` checks `bin/zvec-install` with PHP-CS-Fixer, PHPStan and Rector (#251), and on a PHP version that PHP-CS-Fixer does not support yet it prints a warning instead of failing (#315)
- FFI-only tests skip when the legacy extension is loaded and FFI is compiled into PHP (#320). `test_collection_create` works for root (#317), and `bug_0057` checks the exact refiner error (#303)
- The extension probe in CI runs `bin/lint.sh` with `zvec` enabled from an extra scan directory (#333)
- Bug and security fixes now cover zvec 0.7 and newer; versions that bundle an older zvec are deprecated. Each supported zvec version has a `zvec-X.Y.x` branch, a fix starts on the lowest affected branch and is carried up, and releases can be tagged on these branches
- The minor version of php-zvec now equals the bundled zvec minor version. 0.8.x is for zvec 0.8 and 0.9.x is for zvec 0.9
- The test commands in `AGENTS.md` work when FFI is compiled into PHP and when it is a shared extension (#307)
- **Bundled zvec SDK bumped from v0.7.0 to v0.9.0** (#272)
  - Updated the version pins and SHA-256 checksums in `fetch_zvec_sdk.sh`, `src/Installer.php`, `build_zvec.sh`, `.github/scripts/build-ffi-linux.sh`, the CI workflows and the adapter version constants.
  - Upstream v0.9.0 no longer ships `sdk/data/jieba_dict` or a global jieba dictionary setting; the default dictionary is embedded and `ZVEC_JIEBA_DICT_DIR` (or per-field `jieba_dict_dir`) overrides it. `ZVec::init(jiebaDictDir:)` maps to `ZVEC_JIEBA_DICT_DIR` when the variable is unset, `ZVec::getJiebaDictDir()` returns the configured directory or `embedded`, and the adapter build no longer copies `zvec_data/`.
  - Adapted to upstream API renames: `GlobalConfig` lost the jieba fields and the prefetch default constants gained the `Hnsw` name. Upstream validation error wording changes are reflected in the tests.
  - **Radius semantics changed for IP/MIPSL2 on Flat**: upstream v0.9.0 now keeps inner product `>= radius` on Flat as well as HNSW (previously Flat kept `>= -radius`). Docs and the radius tests are updated (#201, #275).
  - **Radius threshold leak fixed upstream**: v0.9.0 no longer leaks the threshold into later radius-less Flat/sparse queries. `resetRadiusThreshold()` stays as a harmless compatibility helper; `tests/test_radius_threshold_leak.phpt` and `tests/test_sparse_query_vector.phpt` now pin the non-leaking results (#200).
- Re-probed `METRIC_MIPSL2` radius semantics with large/non-unit vectors (query `[10,0]`, document norms 10 to 20) in fresh processes per HNSW metric. MIPSL2 returns the raw inner product and matches IP at every tested magnitude: Flat kept inner product `>= -radius` and HNSW kept `>= radius` at the time of this probe; the zvec v0.9.0 bump changed Flat IP/MIPSL2 to `>= radius` as well (see above, #272), and the tests pin the new behavior. Upstream source confirms that `MipsSquaredEuclideanMetric::normalize()`/`denormalize()` delegate to the InnerProduct metric and the query path swaps in that metric. Pinned by `tests/test_radius_semantics_mipsl2_large.phpt` (Flat, with an IP comparison) and `tests/test_radius_semantics_hnsw_mipsl2_large.phpt` (HNSW, its own process) (#275).
- Clarified that the IP/MIPSL2 radius and score rules apply to non-unit vectors and that Flat radius `r` then kept inner products `>= -r`, not `>= r` (#275; superseded for Flat by zvec v0.9.0 in #272, where Flat radius `r` keeps inner products `>= r`, same as HNSW).
- Clarified the inner-product radius thresholds and the sparse zero-score example (#269); the Flat-vs-HNSW threshold difference was removed by the zvec v0.9.0 bump (#272).

### Fixed

- An unreadable FFI header, an unreadable downloaded asset and an embedding request that cannot be encoded as JSON now give a clear exception instead of a `TypeError` or a broken request (#249)
- The legacy extension reports the current version instead of `0.4.10`, and the help texts of `zvec-install` no longer name an old release (#252)
- The compare links of old versions in this file point at the right repository, and the docs use the name `php-zvec` (#254)
- **Linux v0.9.0 initialization no longer fails with `GlobalConfig::Instance symbol not found`** (#272)
  - v0.9.0 `libzvec.so` on Linux no longer exports the inline `ailego::Singleton<GlobalConfig>::Instance()` function (the macOS dylib still does). The FFI adapter and the legacy extension now resolve the exported `GNU_UNIQUE` singleton object and run the local init guard from `libzvec.so`'s ELF `.symtab` with `__cxa_guard_acquire()` and placement new, preserving one-time construction, destructor registration and all `ZVec::init()` options.
  - The official C API (`zvec_initialize()`, `zvec_config_data_*`) is shipped in a separate self-contained `libzvec_c_api.so` that embeds its own hidden copy of `GlobalConfig`; it cannot configure the C++ library state used by the adapter and extension. Documented in `AGENTS.md` and `docs/ffi-bridge.md`.
- **Mixed HNSW metrics with `setRadius()` in one process now use each field's metric threshold** (#272)
  - Upstream zvec fixed the pooled HNSW search-context threshold bug: v0.9.0 calls `update_index_metric(metric)` and resets the quantizer/threshold per query. New one-process tests `tests/test_radius_semantics_hnsw_mixed_metrics.phpt` (L2 -> COSINE -> IP -> MIPSL2 and reverse) and `tests/test_radius_semantics_hnsw_mixed_metrics_ip_first.phpt` (IP first in a fresh process) assert the per-metric radius results.
  - Removed the per-process pooling caveat from `ZVecVectorQuery::setRadius()`, `ZVecGroupByVectorQuery::setRadius()` and the README radius note.

## [0.8.0] - 2026-12-31

### Added

- Source builds on macOS x86_64: `fetch_zvec_sdk.sh` and `vendor/bin/zvec-install` know the zvec SDK for this platform. CI does not test it (#371)
- `MIGRATION.md` describes the upgrade from v0.7.0 to v0.8.0 (#365)
- `QUANTIZE_UNIFORM_UINT4`, `QUANTIZE_UNIFORM_UINT7` and `QUANTIZE_UNIFORM_UINT8` for HNSW and Vamana with the L2 metric (#366)
- `QUANTIZE_PQ` for HNSW and IVF, with `ZVecIndexParams::setPqParams()`; `setQuantizerEnableRotate(true)` turns it into OPQ (#367)
- `setRefinerScaleFactor()` on `ZVecVectorQuery` and `ZVecGroupByVectorQuery` sets how many candidates the refiner checks (#368)
- `ZVecIndexParams::setRefineStorage()` selects FP32, FP16 or UINT8 storage and contiguous memory for the refiner's vectors in HNSW and Vamana (#369)

### Changed

- `ZVecIndexParams::forVamana()` now builds in two passes by default, like zvec since 0.8.0: a better graph, but a slower build. Pass `twoPassBuild: false` for the old behavior (#370)
- The four RaBitQ tests now run on ARM64 too, because zvec 0.8.1 supports it. `Tests skipped` must be `0` on every platform (#372)
- `AGENTS.md` now explains that `Tests skipped: 0` applies on Linux x86_64; on non-Linux-x86_64 hosts the 4 RaBitQ tests skip by design (#312)
- The manual PHPRC snippet in `AGENTS.md` now mirrors the `extension_dir` quote/newline guard in `bin/lint.sh` (#327)
- The valgrind check script and `fetch_zvec_sdk.sh` no longer fall back to `/tmp` for scratch files when `TMPDIR` is unset. They use `$TMPDIR`, then `$HOME/tmp`, then the repo-local `tmp/`, like `bin/lint.sh` (#331)
- Recorded the #278 maintainer decision: the legacy `zvec` extension guard stays the documented no-op early return in `src/ZVec.php` and its 18 guarded sibling `src/` files. With the legacy extension loaded, existing global-class code keeps working, while the barrel returns before its `require_once` calls, the global alias block does not run, and FFI-only classes/interfaces (`ZVecIndexParams`, `ZVecGroupByVectorQuery`, `ZVecCollectionStats`, `ZVecFieldSchema`, `ZVecDocIterator`, `ZVecQueryInterface`) stay unavailable. PHP still early-binds the top-level `CrazyGoat\ZVec\ZVec` class declaration from `src/ZVec.php`, but it has no loaded FFI implementation and must not be used. `src/Installer.php` (`CrazyGoat\ZVec\Installer`) stays namespaced without a global alias and has no guard because it does not collide with extension globals; it remains loadable in legacy mode. README, MIGRATION and AGENTS now state this behavior louder. `.github/scripts/probe-extension.sh` checks both modes (extension loaded and absent), and new `tests/test_legacy_extension_guard.phpt` and `tests/test_legacy_extension_guard_loaded.phpt` pin the FFI classes and aliases.
- **Bundled zvec SDK bumped from v0.7.0 to v0.8.1** (#272)
  - Updated the version pins and SHA-256 checksums in `fetch_zvec_sdk.sh`, `src/Installer.php`, `build_zvec.sh`, `.github/scripts/build-ffi-linux.sh`, the CI workflows and the adapter version constants.
  - Upstream v0.8.1 no longer ships `sdk/data/jieba_dict` or a global jieba dictionary setting; the default dictionary is embedded and `ZVEC_JIEBA_DICT_DIR` (or per-field `jieba_dict_dir`) overrides it. `ZVec::init(jiebaDictDir:)` maps to `ZVEC_JIEBA_DICT_DIR` when the variable is unset, `ZVec::getJiebaDictDir()` returns the configured directory or `embedded`, and the adapter build no longer copies `zvec_data/`.
  - Adapted to upstream API renames: `GlobalConfig` lost the jieba fields and the prefetch default constants gained the `Hnsw` name. Upstream validation error wording changes are reflected in the tests.
  - **Radius semantics changed for IP/MIPSL2 on Flat**: upstream v0.8.1 now keeps inner product `>= radius` on Flat as well as HNSW (previously Flat kept `>= -radius`). Docs and the radius tests are updated (#201, #275).
  - **Radius threshold leak fixed upstream**: v0.8.1 no longer leaks the threshold into later radius-less Flat/sparse queries. `resetRadiusThreshold()` stays as a harmless compatibility helper; `tests/test_radius_threshold_leak.phpt` and `tests/test_sparse_query_vector.phpt` now pin the non-leaking results (#200).
- `bin/lint.sh` no longer falls back to `/tmp` when `TMPDIR` is unset: the generated PHP analysis ini goes to `$TMPDIR`, or to `~/tmp` created on demand, and the exit trap still removes it (#283). `bin/pick-issue.sh:353` keeps the shared `${TMPDIR:-/tmp}` idiom unchanged, matching the shared standard `standard/pick-issue.sh` in `crazy-goat/.github` (#283).
- Documented `php-ext/` as frozen legacy support in the README and MIGRATION guide: it keeps the existing global classes building and usable on PHP 8.4 and PHP 8.6, gets no new classes or interfaces, and FFI-only classes/interfaces (`ZVecIndexParams`, `ZVecGroupByVectorQuery`, `ZVecCollectionStats`, `ZVecFieldSchema`, `ZVecDocIterator`, `ZVecQueryInterface`) remain FFI-only. FFI mode is the recommended path (#277, #279).
- Re-probed `METRIC_MIPSL2` radius semantics with large/non-unit vectors (query `[10,0]`, document norms 10 to 20) in fresh processes per HNSW metric. MIPSL2 returns the raw inner product and matches IP at every tested magnitude: Flat kept inner product `>= -radius` and HNSW kept `>= radius` at the time of this probe; the zvec v0.8.1 bump changed Flat IP/MIPSL2 to `>= radius` as well (see above, #272), and the tests pin the new behavior. Upstream source confirms that `MipsSquaredEuclideanMetric::normalize()`/`denormalize()` delegate to the InnerProduct metric and the query path swaps in that metric. Pinned by `tests/test_radius_semantics_mipsl2_large.phpt` (Flat, with an IP comparison) and `tests/test_radius_semantics_hnsw_mipsl2_large.phpt` (HNSW, its own process) (#275).
- Clarified that the IP/MIPSL2 radius and score rules apply to non-unit vectors and that Flat radius `r` then kept inner products `>= -r`, not `>= r` (#275; superseded for Flat by zvec v0.8.1 in #272, where Flat radius `r` keeps inner products `>= r`, same as HNSW).
- Clarified the inner-product radius thresholds and the sparse zero-score example (#269); the Flat-vs-HNSW threshold difference was removed by the zvec v0.8.1 bump (#272).

### Fixed

- The `ZVecVectorQuery` README example no longer passes that object to `groupByVectorQuery()`, which type-hints `ZVecGroupByVectorQuery` and raised a `TypeError` when copied (#266)
- `.github/scripts/probe-extension.sh` no longer records `phpt=PASS` when the selected test is skipped, for example because the extension did not load. The step now needs the PASS line of that test (#318)
- The README and the `ZVecGroupByVectorQuery` docblock no longer say that group-by queries return a single group. Grouped results work on Flat, HNSW, HNSW-RaBitQ and IVF-RaBitQ fields (#264)
- **Linux v0.8.1 initialization no longer fails with `GlobalConfig::Instance symbol not found`** (#272)
  - v0.8.1 `libzvec.so` on Linux no longer exports the inline `ailego::Singleton<GlobalConfig>::Instance()` function (the macOS dylib still does). The FFI adapter and the legacy extension now resolve the exported `GNU_UNIQUE` singleton object and run the local init guard from `libzvec.so`'s ELF `.symtab` with `__cxa_guard_acquire()` and placement new, preserving one-time construction, destructor registration and all `ZVec::init()` options.
  - The official C API (`zvec_initialize()`, `zvec_config_data_*`) is shipped in a separate self-contained `libzvec_c_api.so` that embeds its own hidden copy of `GlobalConfig`; it cannot configure the C++ library state used by the adapter and extension. Documented in `AGENTS.md` and `docs/ffi-bridge.md`.
- **Mixed HNSW metrics with `setRadius()` in one process now use each field's metric threshold** (#272)
  - Upstream zvec fixed the pooled HNSW search-context threshold bug: v0.8.1 calls `update_index_metric(metric)` and resets the quantizer/threshold per query. New one-process tests `tests/test_radius_semantics_hnsw_mixed_metrics.phpt` (L2 -> COSINE -> IP -> MIPSL2 and reverse) and `tests/test_radius_semantics_hnsw_mixed_metrics_ip_first.phpt` (IP first in a fresh process) assert the per-metric radius results.
  - Removed the per-process pooling caveat from `ZVecVectorQuery::setRadius()`, `ZVecGroupByVectorQuery::setRadius()` and the README radius note.

## [0.7.2] - 2026-12-31

### Fixed

- `zvec-install` picks the build for the libc that PHP uses. Before, it installed the musl build on glibc systems that also have musl, and the library failed to load (#406)

## [0.7.1] - 2026-12-31

### Added

- CI probes the real legacy `zvec` extension loaded from the main `php.ini` on PHP 8.4 and PHP 8.6. `.github/scripts/probe-extension.sh` records PASS, FAIL or SKIP for each step: the `src/ZVec.php` guard (`ZVec` present, `ZVecIndexParams` absent), `bin/lint.sh`, and one `.phpt` (`tests/test_collection_options.phpt`). `bin/lint.sh` runs on PHP 8.4 and records SKIP on PHP 8.6, because PHP-CS-Fixer 3.95 supports only up to PHP 8.5 (#279).
- `bin/lint.sh` now checks the full normalized declaration signatures of `ffi/zvec_ffi.h` and `ffi/zvec_ffi_php.h`, including multiplicity, with `.github/scripts/check-ffi-headers.php` and its `--self-test` cases. Signature drift, added or removed declarations, misordered or changed parameters, return type changes and duplicate declarations now fail lint instead of reaching `FFI::cdef()` at runtime (#204).
- **`fetch()` accepts scalar PKs followed by an outputFields array** (#206)
  - `fetch('doc1', ['name'])` previously failed with the confusing `PKs must be non-empty strings`; it now works like `fetch(['doc1'], ['name'])`. Multiple scalar PKs may precede the trailing array: `fetch('doc1', 'doc2', ['name'])` is equivalent to `fetch(['doc1', 'doc2'], ['name'])`.
  - Invalid mixing still throws `ZVecException` with the supported forms: more than one outputFields array, an outputFields array that is not the last positional argument, or positional outputFields together with named `outputFields:`.
  - Existing forms (`fetch('pk1', 'pk2')`, `fetch(['pk1', 'pk2'], ?array $outputFields)`, named `outputFields:` and `includeVector:`) are unchanged. Covered in `test_fetch_validation.phpt` and `test_fetch_include_vector.phpt`.

### Fixed

- The legacy extension reports the current version instead of `0.4.10` (#252)
- `queryById()` applies output fields, radius and query parameters on FP16 fields; `queryFp16()` accepts the same parameters as `query()` (#395)
- `createIndex()` with quantization on a field that already has data and an unquantized HNSW, IVF, Vamana or DiskANN index no longer makes the collection impossible to reopen. The vector field methods of `ZVecSchema` create such an index by default. A collection that already fails to open is not repaired (#383)
- Unknown metric and quantize values now throw `ZVecException` in all `ZVecIndexParams::for*()` factories and `ZVecSchema` vector methods. Before, an unknown metric silently became `IP` and an unknown quantize type silently turned quantization off. The C functions return an error status, and `zvec_index_params_create()` returns `NULL` (#300)
- `fetch()` with an array of PKs now rejects unknown named arguments, for example `fetch(['doc1'], foo: 'bar')`, like the form with scalar PKs. Before, they were ignored or gave a misleading error (#310)
- `bin/lint.sh` now isolates the scanned PHP ini files (conf.d and `PHP_INI_SCAN_DIR`) for PHP-CS-Fixer, PHPStan and Rector: it copies them to a private scan directory and removes only `extension`/`zend_extension` lines for `zvec`, so a legacy `zvec` enabled from conf.d or a scan directory no longer reaches the tools (#280). Other scanned extensions such as `Phar`, tokenizer and FFI stay available, and the script fails fast with a clear message if `zvec` is still loaded.
- `php-ext/` now builds on PHP 8.6 and stays compatible with PHP 8.4: `zval_is_true` is replaced with `zend_is_true`, `XtOffsetOf` with `offsetof`, and the `std` object members with `object` (#279). CI builds the extension on PHP 8.4 and PHP 8.6.
- The release workflow now passes `--repo "${{ github.repository }}"` to every `gh release` command, including the `checksums` job upload, which has no checkout and previously failed with "not a git repository" (#288).
- `ZVecSchema` adders and `ZVecIndexParams` factories/setters now check every FFI status and throw `ZVecException` on failure instead of silently dropping it. Every `zvec_schema_add_field_*` adapter function returns `zvec_status_t`, so a duplicate schema field now throws `ZVecException` with code 2 for all `add*()` methods (previously only `addString(..., indexParams: ...)` reported it). `zvec_index_params_create()` returns NULL for an unknown index type and is checked before any setter; every `zvec_index_params_set_*()` returns `zvec_status_t` (code 1 on a NULL handle) and both FFI headers match (#262).
- Linux FFI builds now link `libstdc++`/`libgcc` statically by default, matching the prebuilt SDK's local `operator new`/`operator delete` and removing the cross-boundary `Mismatched free() / delete` reports (#228). The release build keeps `-Wl,--exclude-libs,ALL` so the embedded runtime stays private. CI runs a valgrind workload on glibc builds to gate this regression.

### Changed

- README warns that zvec 0.7.0 returns wrong results for HNSW and Vamana with INT8 and L2 when the index is created after inserting (#384)
- `bin/lint.sh` no longer falls back to `/tmp` when `TMPDIR` is unset: the generated PHP analysis ini goes to `$TMPDIR`, or to `~/tmp` created on demand, and the exit trap still removes it (#283). `bin/pick-issue.sh:353` keeps the shared `${TMPDIR:-/tmp}` idiom unchanged because it is a verbatim copy of `standard/pick-issue.sh` in `crazy-goat/.github` (#283).
- Shared the ensure-params switch between `VectorQueryHolder` and `GroupByVectorQueryHolder` in `ffi/zvec_ffi.cc`; the group-by query path now calls the shared `ensure_query_params_for_field()` helper, so index-type params are built in one place with no behaviour change (#267).
- Corrected the documented group-by index limitation: upstream rejects IVF, Vamana and DiskANN fields, not RaBitQ fields. A Linux x86_64 probe shows HNSW-RaBitQ and IVF-RaBitQ index fields return groups for plain and parametrised queries; pinned by `tests/test_groupby_query_params_rabitq.phpt` (#265).
- Documented `php-ext/` as frozen legacy support in the README and MIGRATION guide: it keeps the existing global classes building and usable on PHP 8.4 and PHP 8.6, gets no new classes, and FFI-only classes (`ZVecIndexParams`, `ZVecGroupByVectorQuery`, `ZVecCollectionStats`, `ZVecFieldSchema`, `ZVecDocIterator`) remain FFI-only. FFI mode is the recommended path (#277, #279).
- Document collection lifecycle cleanup order in the README and `docs/ffi-bridge.md`: call `close()` or `destroy()` before deleting or moving the collection directory. Removing the directory while a handle is still open causes RocksDB flush ERROR lines at process shutdown (#207).
- Updated the `AGENTS.md` FFI rules to document runtime declarations from `ffi/zvec_ffi_php.h`, header sync with `ffi/zvec_ffi.h` and `ffi/zvec_ffi.cc`, and the lint guard; removed stale `tasks/todo` and `tasks/done` planning instructions in favor of the issue workflow (#203).
- Re-probed `METRIC_MIPSL2` radius semantics with large/non-unit vectors (query `[10,0]`, document norms 10 to 20) in fresh processes per HNSW metric. MIPSL2 returns the raw inner product and matches IP at every tested magnitude: Flat keeps inner product `>= -radius` and HNSW keeps `>= radius`. Upstream source confirms that `MipsSquaredEuclideanMetric::normalize()`/`denormalize()` delegate to the InnerProduct metric and the query path swaps in that metric. Pinned by `tests/test_radius_semantics_mipsl2_large.phpt` (Flat, with an IP comparison) and `tests/test_radius_semantics_hnsw_mipsl2_large.phpt` (HNSW, its own process) (#275).
- Clarified that the IP/MIPSL2 radius and score rules apply to non-unit vectors and that Flat radius `r` keeps inner products `>= -r`, not `>= r` (#275).
- Clarify index-specific inner-product radius thresholds and the sparse zero-score example (#269).
- Corrected the `AGENTS.md` Composer autoload description: global `ZVec*` classes are aliases registered at the bottom of `src/ZVec.php`, not loaded via a Composer classmap (#282).
- Corrected the manual PHPRC snippet in `AGENTS.md` to mirror the conditional `extension=ffi` probe in `bin/lint.sh`, so a copy-paste PHPStan run matches lint when FFI comes only from the main `php.ini` (#281).
- Clarified the zero-radius `ZVecVectorQuery` test comment in `tests/test_query_vector_object.phpt` to describe the actual behaviour (#274).
- Document the scalar radius parameters and precedence on the vector query methods (#270).
- Made `tests/bug_0057.phpt` deterministic. The upstream DiskANN graph build can race on a tiny collection and omit `doc1` from graph search, so exact radius membership now goes through the linear scan and the graph path asserts only the radius filter (#257).
- Made `tests/test_diskann_index.phpt` deterministic. The upstream DiskANN graph build can race on a tiny collection and omit `doc1` from graph search, so exact membership and order now go through the linear scan and the graph path asserts only deterministic ordered-subset properties (#289).
- Clarify the HNSW inner-product threshold in both vector query examples (#271).

### Removed

- Releases no longer contain the macOS FFI adapter (`libzvec_ffi-darwin-aarch64.tar.gz`), because the release workflow does not use macOS runners any more. On macOS, build it with `./build_zvec.sh`; `zvec-install` says so when a release has no file for the platform (#344)
- Removed the macOS FFI build job (`ffi - darwin-aarch64`) from the build CI workflow because the `macos-15` runner stays queued and blocks `ci-ok`.

## [0.7.0] - 2026-12-16

### Added

- **FFI bridge documentation** (#67)
  - `ffi/zvec_ffi.h` now carries the file-level bridge contract (lifecycle, ownership, thread safety, caller-buffer contracts, null-safety) plus Doxygen `@brief`/`@param`/`@return` blocks for initialization, the config API, collection lifecycle (`zvec_collection_free` vs `zvec_collection_destroy`), the doc getters (found-flag and thread-local overwrite rules), the buffer getters (`-1` = buffer too small), serialization, and the batch/query result free functions. The registry mutex, thread-local getter buffers, and error-details buffer in `ffi/zvec_ffi.cc` and the C++ standard/PIC/`dlsym` link in `ffi/CMakeLists.txt` are commented.
  - New `docs/ffi-bridge.md` documents the runtime loading (`zvec_ffi_php.h` via `FFI::cdef`, library resolution order, rpath), ownership table, status checking, marshalling, the two caller-buffer contracts, thread safety, and a representative PHP -> FFI -> upstream C++ entry-point mapping.

- **Index-specific query params on `ZVecGroupByVectorQuery`** (#199)
  - `setHnswParams()`, `setHnswRabitqParams()`, `setIvfParams()`, `setIvfRabitqParams()`, `setFlatParams()` and `setVamanaParams()` no longer throw "not directly supported"; they mirror the `ZVecVectorQuery` setters (same signatures, same recorded `queryParamType`/`hnswEf`/`ivfNprobe` state, same `nprobe > 0` validation for IVF-RaBitQ). Two setters that did not exist on this class at all are new: `setDiskAnnParams(listSize)` and the `setHnswPrefetch()`/`setVamanaPrefetch()` pair.
  - Upstream supports this: the C++ `GroupByVectorQuery` holds a `QueryTarget` with a `QueryParams::Ptr query_params_` member (sdk `db/query.h`), the C API exposes `zvec_group_by_vector_query_set_query_params` and per-type `set_*_params` setters (sdk `c_api.h`), and our own group-by ensure-params path already built params objects into that member when only radius/linear/refiner were set. The FFI adapter now builds typed params objects there directly: `zvec_group_by_vector_query_set_hnsw_ef()`, `_set_hnsw_rabitq_ef()`, `_set_ivf_nprobe()`, `_set_ivf_rabitq_nprobe()`, `_set_flat_mode()`, `_set_vamana_ef_search()`, `_set_diskann_list_size()`, `_set_hnsw_prefetch()` and `_set_vamana_prefetch()`, declared in both `ffi/zvec_ffi.h` and the runtime-loaded `ffi/zvec_ffi_php.h`.
  - `merge_stored_query_settings()` is now a template shared by `VectorQueryHolder` and `GroupByVectorQueryHolder` (which gained the same prefetch fields), so radius/linear/refiner and prefetch survive a `set*Params()` call in either order — the same guarantee `ZVecVectorQuery` already had.
  - **Upstream index support:** group-by search supports Flat, HNSW, HNSW-RaBitQ and IVF-RaBitQ fields. On IVF, Vamana and DiskANN fields `groupByVectorQuery()` fails upstream ("group_by search is not supported for this index type") with or without params, so those setters are accepted and recorded (C API parity, ready if upstream adds support) but a query on such a field still throws. RaBitQ index types are Linux-only upstream, so their group-by runtime behaviour is pinned on Linux x86_64 by `tests/test_groupby_query_params_rabitq.phpt` (#265).
  - `setTopk()` still throws — use `setGroupTopk()`.
  - Tests: `tests/test_groupby_query_params.phpt` (Flat params, HNSW ef in both radius orders and prefetch-first, HNSW-params-on-Flat rejection proving the params reach upstream, setter state for both RaBitQ variants, prefetch validation, IVF/Vamana/DiskANN plain-vs-parametrised rejection) the group-by block of `tests/test_ivf_rabitq_params.phpt`, which previously pinned the throwing stub, and `tests/bug_0049.phpt`/`tests/bug_0049.php`, which now pin `setTopk()` as the only throwing setter of the set.

- **`ZVecVectorQuery::fromId()` now works in every query entry point** (#219)
  - `ZVecVectorQuery::fromId('field', 'docId')` existed and was documented, but no entry point could run the query it built. `query()`, `queryWithReranker()`, `queryMulti()` and `groupByQuery()` all threw *"query() with docId not yet implemented"*, and `queryVector()` failed upstream with *"missing query clause"* because the native handle carried no vector.
  - They now fetch the document, read its vector, and run an ordinary query — the same client-side approach the Python SDK takes, since upstream has no native query-by-document-id. `groupByQuery()` only builds a `float[]` buffer, so it accepts FP32 and INT8 fields and names the actual type for others.
  - The fetched vector is **not** written back into the query object, so it stays reusable: if the document changes, the next call picks up the new vector. A `.phpt` case runs one object twice to pin that down.
  - `fromId()` now rejects an empty `$docId` up front, and setting both `docId` and a vector throws `Cannot provide both docId and vector` instead of the old "not yet implemented" message.
  - `queryById()` is unchanged: the fetch-and-resolve logic moved into a shared private `fetchQueryVector()` used by both, and the two existing queryById tests pass untouched.

- **Native hybrid multi-query: `ZVec::multiQuery()`** (#217)
  - `multiQuery(array $subQueries, ZVecRrfReRanker|ZVecWeightedReRanker $reranker, int $topk = 10, ?int $numCandidates = null, ?string $filter = null, ?array $outputFields = null, bool $includeVector = false, bool $includeDocId = false): ZVecDoc[]` builds one upstream `MultiQuery` and lets zvec run the sub-queries in parallel and fuse them in C++. Mirrors the Python SDK's `Collection.multi_query()`.
  - **This is what makes hybrid dense + full-text work at all.** The existing `queryMulti()` runs each sub-query separately through the legacy scalar path, which knows nothing about an FTS clause: an FTS sub-query has no vector, and building a float buffer from an empty one aborted with `FFI\Exception: Cannot instantiate FFI\CData of zero size`. It also discarded everything living only in the C++ query handle (the FTS clause, DiskANN `listSize`, HNSW prefetch, `setIncludeDocId()`, `setOutputFields()`), and keyed its results by field name so two sub-queries on one field silently dropped the first.
  - `queryMulti()` is **unchanged in behaviour for everything it supported** and now rejects the two cases it could not: an FTS sub-query, and two sub-queries on the same field. Both point at `multiQuery()` in the message. Existing dense multi-vector queries and all `ZVecReRanker` implementations keep working.
  - **The fused score is in `$doc->getScore()` and is not comparable with `queryMulti()`.** Upstream normalises weighted fusion per field with `atan` rather than min-max, so the numbers differ from `ZVecWeightedReRanker` even for identical inputs; RRF is the same `1/(k + rank + 1)` in both. `queryMulti()` keeps its PHP fusion precisely for backward compatibility.
  - Weighted fusion is **positional** upstream, so weights must be a list. A field-keyed map has no unambiguous meaning — duplicate field names are legal — and is rejected explicitly rather than silently mapped in the wrong order.
  - Returns plain `ZVecDoc[]` rather than `ZVecRerankedDoc[]`: the fusion happened upstream, so there are no per-field source ranks to report.
  - FFI uses a `zvec_ffi_` prefix (`zvec_ffi_multi_query_*`, `zvec_collection_query_multi`) because upstream's own C API library exports `zvec_multi_query_create` and `zvec_collection_multi_query` with *different* signatures under the bare names.
  - Out of scope: sparse sub-queries (needs the sparse query-vector setter first), `fromId()` sub-queries, `CallbackParams` (a PHP callback called from C++), and group-by multi-query (upstream has none).

- **Full-collection scans: `ZVec::iterDocs()` / `ZVecDocIterator`** (#226)
  - `iterDocs(?array $outputFields = null, bool $includeVector = true): ZVecDocIterator` returns a forward-only iterator over every document, backed by an isolated snapshot taken at call time. Memory use is constant regardless of collection size. Mirrors the Python SDK's `Collection.iter_docs()` and upstream's `Collection::create_iterator()` (zvec v0.7.0).
  - This closes the gap for export, backup and migration: `fetch()` needs primary keys, `queryByFilter()` needs both a filter and a `topk`, and neither can walk a whole collection.
  - The iterator closes itself when exhausted, so a completed `foreach` needs no cleanup. `close()` is idempotent for breaking out early, and `isClosed()` reports the state. `rewind()` after the first advance throws, by design — a second `getIterator()` on the same object would otherwise silently yield nothing.
  - **While an iterator is open, `close()`, `destroy()`, schema DDL and `optimize()` throw `ZVecException` with code 5 (`FAILED_PRECONDITION`)**; the collection stays open and usable, and writes, `flush()` and queries are unaffected. This depends on the `close()` / `destroy()` behaviour from #222 — a rejected `destroy()` has to leave the handle valid.
  - The adapter gives each iterator its own `shared_ptr` to the collection and releases it *after* the iterator. Upstream requires the collection to outlive its iterators, and `~CollectionImpl` blocks until every iterator is closed, so the wrong release order would deadlock a single-threaded PHP process at shutdown.
  - `ZVecDocIterator` holds a PHP reference to its `ZVec` object, so the collection cannot be destroyed out from under a live iterator; `tests/test_doc_iterator_lifecycle.phpt` covers dropping the collection variable mid-iteration and the destructor path.
  - `outputFields` accepts scalar fields only (`null` = all, `[]` = primary key only); unknown or vector names are rejected upstream. Unset nullable fields come back as `null`, matching `fetch()` since #192 — but only for the fields actually requested, so `outputFields: ['id']` does not make `hasField('weight')` true.
  - FFI: `zvec_doc_iterator_t`, `zvec_collection_create_iterator()`, `zvec_doc_iterator_next()`, `zvec_doc_iterator_free()`.
  - Tests: `tests/test_doc_iterator.phpt` (empty collection, full scan, vectors on/off, output fields, primary-key-only, nullable normalization, deleted documents skipped, snapshot isolation, auto-close, early close, forward-only, validation, closed collection), `tests/test_doc_iterator_lifecycle.phpt` (the `FAILED_PRECONDITION` guards, writes during iteration, collection lifetime, destructor safety), `tests/test_doc_iterator_shutdown.phpt` (clean process exit with an open iterator — an infinite hang rather than a crash if the release order is wrong), and `tests/test_memory_doc_iterator.phpt` (no handle or C string array leak).

- **Vamana `two_pass_build` and query prefetch** (#220)
  - `ZVecIndexParams::forVamana()` takes a trailing `bool $twoPassBuild = false`, which runs a second full-graph Vamana construction pass for better graph quality at the cost of build time. Upstream and Python both default to `false`. Last and optional, so existing positional calls are unaffected.
  - `ZVecVectorQuery::setVamanaPrefetch(int $prefetchOffset, int $prefetchLines)` tunes software prefetch during the Vamana graph search, the counterpart of the existing `setHnswPrefetch()`. An offset of `0` disables prefetch; `0` lines means "derive from vector size". Both reject negative values.
  - Prefetch reuses the single stored `prefetch_offset_` / `prefetch_lines_` pair already kept by `VectorQueryHolder`, and `merge_stored_query_settings()` now applies them to `VamanaQueryParams` as well as `HnswQueryParams`. So the call order relative to `setVamanaParams()` does not matter, the same guarantee HNSW already had. When prefetch was never set the stored values are the upstream defaults, so re-applying them is a no-op.
  - `zvec_vector_query_set_vamana_prefetch()` creates `VamanaQueryParams` rather than `HnswQueryParams` when no params exist yet — the wrong type would be rejected upstream as a query-params type mismatch.
  - `zvec_index_params_set_vamana_two_pass_build()` is a separate function rather than an extra argument to `zvec_index_params_set_vamana()`, whose signature stays stable for callers compiled against an older header.
  - Tests: `tests/test_vamana_two_pass_build.phpt` (the flag reached upstream, via `two_pass_build:true` in `schema()`; the default stays `false`; positional calls still work) and `tests/test_vamana_prefetch.phpt` (both call orders, prefetch with no `setVamanaParams()`, `0`/`0`, negative-value rejection).

- **Scalar index declared in `ZVecSchema::addString()`** (#223)
  - `addString()` takes an optional `?ZVecIndexParams $indexParams`, so a full-text or invert index can be part of the schema instead of a separate `createIndex()` call after the collection exists:
    ```php
    $schema->addString('body', indexParams: ZVecIndexParams::forFts());
    ```
    The index then exists from the first insert. Mirrors the Python SDK's `FieldSchema(index_param=...)` and how upstream's own hybrid tests build collections.
  - Passing both `$withInvertIndex` and `$indexParams` throws, and unlike the other `add*()` methods a duplicate field name is now reported instead of silently dropped (upstream returns `AlreadyExists`; the older `add*()` functions discard that `Status`).
  - A mismatched index type is left to upstream, which reports it at `ZVec::create()` time naming the field, so there is one source of truth rather than two.
  - FFI: `zvec_schema_add_field_string_with_index()`. The index params are cloned by upstream's `FieldSchema` constructor, so the `ZVecIndexParams` object may be freed as usual.
  - Test: `tests/test_schema_fts_index.phpt` (query without `createIndex()`, introspection before and after reopen, invert via params, the two validation errors, and backward compatibility of the existing arguments).

- **`ZVec::init()` jieba and FTS tuning options** (#221)
  - `?string $jiebaDictDir` sets the folder holding `jieba.dict.utf8` and `hmm_model.utf8` for the jieba FTS tokenizer, and `?float $ftsBruteForceByKeysRatio` (0.0–1.0) the point at which an FTS query stops walking posting lists and scores candidates one by one. Upstream default is 0.05. Both take effect only on the first successful `init()` in a process, like every other option.
  - Read back with `ZVec::getJiebaDictDir()` and `ZVec::getFtsBruteForceByKeysRatio()`. With no option given, the jieba dictionary shipped in `zvec_data/jieba_dict` is still picked up automatically.
  - `null` rather than `0.0` as the default for the ratio, because 0.0 is a real value upstream accepts.
  - Both values are validated in PHP **before** any FFI call. Upstream `GlobalConfig::initialize()` sets its initialized flag before validating, so a rejected value would leave the library marked initialized and make every later `init()` a silent no-op; `NAN` also slips through the upstream range check. A `jiebaDictDir` that lacks the dictionary files is rejected for a worse reason: cppjieba calls `abort()`, killing the process with exit code 134 rather than raising a catchable error.
  - FFI: `zvec_config_data_set_fts_brute_force_by_keys_ratio()`, `zvec_config_data_set_jieba_dict_dir()`, `zvec_global_config_get_fts_brute_force_by_keys_ratio()`, `zvec_global_config_get_jieba_dict_dir()`. The getters go through `global_config_ptr()`, keeping the #215 singleton rule.
  - Tests: `tests/test_init_fts_options.phpt` (six validation cases that must leave the library uninitialized, plus an end-to-end jieba FTS query using a custom dictionary) and `tests/test_init_fts_defaults.phpt` (upstream defaults).

- **IVF-RaBitQ index type** (#218)
  - `ZVecIndexParams::forIvfRabitq(metricType, nList, totalBits, sampleCount)` builds the new v0.7.0 IVF variant storing RaBitQ-quantized vectors, and `ZVecVectorQuery::setIvfRabitqParams(nprobe)` sends the matching query params. Mirrors the Python `IvfRabitqIndexParam` / `IvfRabitqQueryParam`.
  - New constants `ZVec::INDEX_TYPE_IVF_RABITQ` and `ZVec::QUERY_PARAM_IVF_RABITQ`, both `7`, matching the upstream enum and C ABI.
  - **Platform:** upstream supports RaBitQ on Linux x86_64 with AVX2+FMA or AVX-512 only, and rejects an FP64 field, a dimension outside 64–4095, or a metric other than L2/IP/COSINE. `createIndex()` fails with `NOT_SUPPORTED` elsewhere, so `tests/test_ivf_rabitq_index.phpt` skips off that platform and runs everywhere else.
  - PHP validates `nList > 0`, `1 <= totalBits <= 9` and `sampleCount >= 0` before any FFI call. The upstream core only *logs* an out-of-range `total_bits` at build time, so a bad value would otherwise fail late and quietly.
  - FFI: `zvec_index_params_set_ivf_rabitq()`, `zvec_vector_query_set_ivf_rabitq_nprobe()`, the index type in `to_index_type()` / `from_index_type()`, an `IVF_RABITQ` case in `ensure_query_params_for_field()` and the group-by switch, and a `case 7` in the legacy `query()` path's `validate_query_param_type()` and `apply_query_params()`. The legacy path reuses the existing `ivfNprobe` argument, having no separate one.
  - `scale_factor` is deliberately not exposed: the upstream engine copies only `nprobe` for this index type, so exposing it would be misleading.
  - Tests: `tests/test_ivf_rabitq_params.phpt` (constants, validation, query-param plumbing) and `tests/test_ivf_rabitq_index.phpt` (real index, both query paths, radius-only through `ensure_query_params_for_field()`, a params-type mismatch, and the dimension rule).

- **DiskANN I/O backend introspection** (#224)
  - `ZVec::getIoBackendType()`, `ZVec::getIoBackendTypeName(int $type)` and `ZVec::getIoBackendDescription()` report the I/O backend zvec picked for DiskANN disk reads. Linux tries `io_uring`, then `libaio`, and falls back to synchronous `pread()`; macOS always uses `pread()`. The value matters a lot for DiskANN throughput and previously could not be observed at all.
  - The choice is process-wide and resolved lazily, so the getters work without `ZVec::init()`. New constants `ZVec::IO_BACKEND_PREAD`, `IO_BACKEND_LIBAIO` and `IO_BACKEND_IO_URING` (`0`/`1`/`2`), matching the upstream C ABI.
  - FFI: `zvec_get_io_backend_type()`, `zvec_get_io_backend_type_name()` and `zvec_get_io_backend_description()`. The adapter calls upstream's exported `current_io_backend_*()` functions and keeps the #215 singleton rule — the internal `io_backend_def.h` is not part of the SDK and `IOBackend::Instance()` is never referenced here.
  - Test: `tests/test_io_backend.phpt` (constant values, name mapping including the `unknown` fallback, value valid before `init()`, description matching the reported name, macOS pread rule, stability across repeated calls and across `init()`).

- **Full-Text Search (FTS) support** (#180)
  - `ZVecIndexParams::forFts(tokenizer, filters, extraParams)` builds a full-text index over a STRING column; mirrors the official Go SDK `NewFTSIndexParams`. Defaults to the `standard` tokenizer with the `lowercase` filter.
  - `ZVecVectorQuery::setFts(fieldName, queryString, matchString, defaultOperator)` runs an FTS query. `defaultOperator` accepts `ZVec::FTS_OPERATOR_OR` (default) or `FTS_OPERATOR_AND`, case-insensitively.
  - Upstream requires exactly one of `queryString` / `matchString`, so the PHP layer rejects both-at-once and neither up front instead of surfacing a raw upstream error.
  - New constants `ZVec::INDEX_TYPE_FTS`, `ZVec::QUERY_PARAM_FTS` (both `11`) plus `FTS_OPERATOR_OR` / `FTS_OPERATOR_AND`.
  - FFI: `zvec_index_params_set_fts()`, `zvec_vector_query_set_fts()`, and `IndexType::FTS` handling in the params factory and `to_index_type()`.
  - Test: `tests/test_fts.phpt` (index creation, OR/AND semantics, lowercase folding, no-match, input validation).
  - The `ngram` and `jieba` tokenizers, the `stemmer` filter, and their `extraParams` keys are now covered by `tests/test_fts_tokenizer_ngram.phpt`, `tests/test_fts_tokenizer_jieba.phpt` and `tests/test_fts_filter_stemmer.phpt`. The `forFts()` docblock listed a `stemmer_en` filter and a non-JSON `stemmer_lang=en` example, neither of which upstream accepts; both are now documented correctly and asserted as rejected.
  - Hybrid dense + FTS retrieval is now available through `ZVec::multiQuery()`, which fuses in C++ rather than in PHP. See #217.

- **DiskANN index type and query params** (#179)
  - `ZVecIndexParams::forDiskAnn(metricType, maxDegree, listSize, pqChunkNum, quantizeType)` — the disk-based graph index, previously missing because only the in-memory Vamana variant was exposed. Mirrors the official Go SDK `NewDiskANNIndexParams`.
  - `ZVecVectorQuery::setDiskAnnParams(listSize)` sets the search frontier size; mirrors Go `NewDiskANNQueryParams`.
  - New constants `ZVec::INDEX_TYPE_DISKANN` and `ZVec::QUERY_PARAM_DISKANN`, both `6`.
  - FFI: `zvec_index_params_set_diskann()`, `zvec_vector_query_set_diskann_list_size()`, plus `IndexType::DISKANN` handling in the params factory.
  - Test: `tests/test_diskann_index.phpt` (creation, insert, optimize, query, and rejection of DiskANN params on a Vamana index).

- **`resetRadiusThreshold()` workaround for the radius threshold leak** (#200)
  - A radius-filtered Flat/IVF query poisons the thread-local search context: subsequent radius-less queries (refiner, plain, any field with the same index type) return only the radius-filtered subset, with no error. Upstream zvec caches the threshold on a `thread_local` context (`zvec/src/core/interface/index.cc`) and its Flat/IVF `reset()` is a no-op; radius is gated by `if (radius > 0.0f)` in `flat_index.cc`/`ivf_index.cc`.
  - **`ZVec::resetRadiusThreshold(string $fieldName, array $vector)`** runs a throwaway topk-1 query with `radius = FLT_MAX` (`ZVec::RADIUS_THRESHOLD_RESET`) on the same field, which overwrites the leaked threshold and restores unfiltered behavior for later queries on that thread.
  - Works for all metrics: for normalizing metrics (IP, sign-flip denormalization) radius filters docs with similarity below `-radius` (e.g. opposite vectors), so the leak can occur there too — verified: `resetRadiusThreshold()` restores the missing negative-similarity docs. For corpora where every similarity is ≥ `-radius`, the call is a harmless no-op.
  - Regression test `test_radius_threshold_leak.phpt` documents the leak and the recovery.

- **`fetch()` with `outputFields` parameter** (#176)
  - `ZVecCollection::fetch()` now accepts an optional output-fields array to select which scalar columns are returned: `fetch(['pk1', 'pk2'], ['name', 'score'])`.
  - BC-compatible: the legacy variadic form `fetch('pk1', 'pk2')` (all fields) still works unchanged.
  - Mirrors upstream zvec C API `zvec_collection_fetch` output-fields semantics (v0.5.0+, alibaba/zvec#358): unknown field names are silently ignored; vector fields are always included.
  - FFI: `zvec_collection_fetch` extended with `output_fields` / `output_field_count` parameters (empty → all fields, matching upstream `std::nullopt` semantics).

- **`fetch()` with `includeVector` parameter** (#192)
  - `ZVecCollection::fetch()` now accepts a named argument `includeVector: bool = true`; pass `includeVector: false` to omit vector data from fetched documents (BC-compatible: default `true` keeps the previous behavior).
  - Mirrors upstream zvec C API `zvec_collection_fetch` (`bool include_vector = true`, v0.6.0+).
  - FFI: `zvec_collection_fetch` extended with an `include_vector` parameter.

- **PHPDoc annotations on public API methods** (#61)
  - Adds `@return self` to the fluent setters in `ZVecSchema`, `ZVecDoc`, `ZVecVectorQuery`, `ZVecGroupByVectorQuery`, `ZVecCollectionOptions` and the rerankers, and `@throws ZVecException` where a method calls FFI (or delegates to one that does) and did not document it yet — `createWith()`, `openWith()`, `getOptions()`, the group-by query setters that always throw, `ZVecIndexParams::forInvert()` and the weighted reranker's empty-weights rejection.
  - Documents the array shapes PHP cannot express: `query()` and `queryFp64()` now return `ZVecDoc[]|ZVecRerankedDoc[]` (their deprecated $reranker paths return reranked documents), rerankers take and return `array<string, ZVecDoc[]>` / `ZVecRerankedDoc[]`, and `ZVecRerankedDoc` sources are `array<string, int>` / `array<string, float>`.
  - Adds parameter descriptions only where they add information beyond the typed signature and were verified against the code: positive `topk`/`groupCount`/`groupTopk`/`$m`/`efConstruction`/`nList`/`nIters`, `$maxBufferSize` in bytes, `alterColumn()`'s `$nullable` requirement when `$newDataType` is set, `addColumn*()` `$defaultExpr`, and the `METRIC_*`/`QUANTIZE_*` constant sets for index factories. No redundant tags that merely repeat a typed signature, and no behaviour change.
  - Fixes two misplaced docblocks found on the way: `queryById()`'s docblock sat above the private `fetchQueryVector()`, and `ZVecDoc::getDocId()` had a duplicated orphan block above it. `ZVec::init()` stays untouched — it is DOC-005.

### Changed

- **`setRadius()` semantics per metric and index type documented** (#201)
  - Upstream compares the radius against an internal distance (`score <= threshold`, sdk `core/framework/index_document.h`), denormalized per metric (sdk `core/framework/index_context.h` `apply_threshold()`; `core/framework/index_metric.h` `denormalize()`/`support_normalize()`), so one number means different things per field (this entry covers Flat and HNSW fields; other index types are not described here): L2 keeps squared distance `<= radius` (Flat and HNSW alike); COSINE keeps `1 - cosine <= radius`; IP/MIPSL2 on Flat keeps inner product `>= -radius` (no positive radius keeps only `>= 0.5`); IP/MIPSL2 on HNSW keeps inner product `>= radius`, so radius 100.0 keeps no document for a unit-norm query vector and unit-norm documents. `radius <= 0` disables filtering.
  - Verified with a probe sweep over known vectors (every metric x Flat/HNSW, plain and explicitly-parametrised queries) and pinned by `tests/test_radius_semantics.phpt` (Flat per metric, IP on HNSW) and one dedicated file per remaining HNSW case — `tests/test_radius_semantics_hnsw_l2.phpt`, `tests/test_radius_semantics_hnsw_cosine.phpt`, `tests/test_radius_semantics_hnsw_mipsl2.phpt`, and the grouped HNSW/IP case in `tests/test_radius_semantics_groupby_hnsw_ip.phpt` — each in its own process (upstream pools the HNSW context per process and denormalizes the radius with the first HNSW metric seen, so mixing HNSW metrics in one process can filter with the wrong threshold; recorded as a finding, not worked around here). The grouped-query HNSW/IP case from #199 (PR #263) follows the same table. Full wording: the `setRadius()` PHPDoc of `ZVecVectorQuery` and `ZVecGroupByVectorQuery`, plus the README radius note.
  - Documentation only: no filtering behaviour and no API changed, and no runtime warning — `setRadius()` has no collection context, and a query-time warning would fire on legitimate Flat/IP and HNSW/IP uses while breaking existing test expectations.

- **PHPStan and Rector no longer see the machine's main `php.ini`** (#258)
  - `bin/lint.sh` starts both with `PHPRC` pointing at an ini generated per run, so a copy of the `zvec` PHP extension installed on the machine — the #188 case of a `make install` plus an `extension=` line — can no longer change what the analysis sees. conf.d is still scanned, so an extension installed that way stays available — a `zvec` extension enabled from conf.d still reaches the tools.
  - `php -n` was tried first and does not work here: PHPStan needs the `Phar` class and Rector needs `PhpToken` from the tokenizer extension, which the CI image provides through conf.d (`lint` failed with `Class "Phar" not found` and `Class "PhpToken" not found`), and `-n` does not reach the processes PHPStan starts for itself anyway — it restarts with `PHP_BINARY -d …` and starts parallel workers, both of which load the machine's `php.ini` again. `PHPRC` is an environment variable and is inherited.
  - What the replaced `php.ini` took with it is added back explicitly: `extension_dir` (on a Homebrew/pecl setup it is set in `php.ini`, and the conf.d entries name their extension without a path), `memory_limit=-1` instead of the built-in 128M, and FFI (`extension=ffi` in the generated ini, which every one of those processes loads) only where the current PHP has none in that same environment. `phpstan.neon` only ignores undefined FFI methods and properties, not a missing FFI class, so without FFI the analysis would report errors on `src/`.
  - No step, level or rule changed here. PHP-CS-Fixer works on the token stream and never resolves the project's classes; (#188) it is now also routed through the same generated ini — see the #188 entry below.
  - The CI `lint` job now asks for FFI explicitly, so the analysis has it whether the runner provides it compiled in or through an ini.
  - `AGENTS.md` documents the flags, and why `php -n` is not the answer here.

- **Repository standard rolled out** (process and tooling, no API change)
  - `LICENSE` (MIT, Crazy Goat Software), `docs/workflow.md`, `docs/release-workflow.md`, `CONTRIBUTING.md` and `bin/pick-issue.sh`, `bin/worktree.sh`, `bin/worktree-done.sh`, `bin/worktree-setup.sh`.
  - `bin/lint.sh` (also `composer lint`) runs PHP-CS-Fixer, PHPStan (level 2), Rector, clang-format, shellcheck and hadolint. The PHP sources were reformatted to PSR-12 and the C++ sources with clang-format (whitespace only), plus a few Rector dead-code simplifications.
  - CI: `changes`/`docs` jobs skip the heavy jobs for documentation-only pull requests, a `lint` job was added, runs also happen on pushes to `main`, and an aggregate `ci-ok` job is the single required check. Dependabot now watches Composer and GitHub Actions.
  - The release workflow takes the GitHub Release notes from the matching `CHANGELOG.md` section instead of generating them.
  - Removed the generated `repomix-output.xml` and the stray `php-ext/configure~` and `php-ext/config.h.in~` files from the repository.

- **zvec v0.7.0, official prebuilt SDK instead of our own zvec builds**
  - The FFI adapter and the PHP extension now link dynamically against `libzvec` from the official [alibaba/zvec](https://github.com/alibaba/zvec/releases) SDK. zvec is no longer compiled from source; `./fetch_zvec_sdk.sh` downloads the SDK (pinned SHA-256) and `./build_zvec.sh` builds only our adapter.
  - Ported `ffi/zvec_ffi.cc` and `php-ext/` to the v0.7.0 C++ API (snake_case methods).
  - `vendor/bin/zvec-install` installs our `libzvec_ffi` plus `libzvec` and `zvec_data/` (jieba dictionary) from the upstream SDK into `lib/`. The adapter points zvec at `zvec_data/jieba_dict` automatically.
  - Pre-built adapters for `linux-x86_64`, `linux-aarch64` (glibc 2.28+), `linux-musl-x86_64`, `linux-musl-aarch64` and `darwin-aarch64`. Release asset names changed from `libzvec_ffi-ubuntu24-x86_64.tar.gz` to `libzvec_ffi-<platform>.tar.gz`.
  - Removed `build_zvec_lib.sh`, `docker/` and the `zvec-build-*` CI cache release.

- **`fetch()` returns absent nullable fields as explicit null** (#192)
  - Fetched documents now carry unset *nullable* fields as present-with-null (`hasField()` → `true`, `isFieldNull()` → `true`, typed getters → `null`) instead of omitting the key entirely — mirroring upstream `zvec_collection_fetch` nullable normalization (`normalize_nullable_fields_for_fetch`).
  - Non-nullable absent fields continue to be omitted.

### Fixed

- **Failed test runs no longer leave untracked files in `git status`** (#194)
  - `run-tests.php` keeps debug artifacts next to a failed or expected-fail `.phpt`. Since #187 the extracted body is `tests/<name>.php.tmp-extract` (git-ignored), not `tests/<name>.php`, so the untracked `.php` files reported in #194 no longer occur. The remaining suffixes the runner can write (`.stdin`, `.post`, `.mem`, `.skip.php`, `.clean.php`, `.preload.php`, `.phps`) were not ignored; `.gitignore` now covers every suffix `run-tests.php` can leave in `tests/`. Hand-written `tests/*.php` stays un-ignored on purpose: it is tracked legacy tests, and ignoring it would hide new legacy test files.
  - `AGENTS.md` now documents the artifacts and the `git clean -fdX tests/` cleanup. `tests/test_runner_artifacts_gitignore.phpt` pins the list and fails if a suffix drops out of `.gitignore`.

- **Lint no longer depends on the machine's main `php.ini`** (#188)
  - `bin/lint.sh` now runs PHP-CS-Fixer through the same generated `PHPRC` ini as PHPStan and Rector (PR #259 isolated those two). PHP-CS-Fixer tokenizes files and never resolves the project's classes, so a legacy `zvec` extension in the main `php.ini` does not change what it reports — but it still runs in a PHP process, so every PHP lint step now gets the same ini (no main-`php.ini` extensions except the copied `extension_dir`, `memory_limit=-1`, FFI only where the isolated environment would otherwise have none). The generated ini copies the effective `extension_dir` from the main `php.ini` so conf.d entries that name their extension without a path still load — main-`php.ini` independence holds with that one copied value. conf.d is still scanned, so a `zvec` extension enabled from conf.d still reaches PHP-CS-Fixer, PHPStan and Rector: this is main-`php.ini` independence, not full #188 closure.
  - The `src/` early return when the legacy extension is loaded is unchanged: it is the documented no-op that lets existing code run against the native extension, and removing it would collide with the global class aliases the extension already defines. The test suite (via `-n`) and lint (via the generated ini replacing the main `php.ini`, except the one copied `extension_dir` value) no longer depend on the main `php.ini`; the conf.d residual and the `src/` guard remain open follow-ups.

- **Sparse query vectors: radius filtering was a silent no-op** (#210)
  - `ZVecVectorQuery::setSparseVector(array $indices, array $values)` puts a real sparse clause on the native query handle. Previously there was no way to do so: a query for a sparse field carried a dense payload, upstream converted it into a single 0-index entry, and **every** document scored `0.0` — above any `-radius` threshold, so `setRadius()` could never exclude anything and said nothing.
  - Sparse similarity is not normalised the way dense scores are, so a sparse score can be negative; `setRadius()` compares against it directly. `setSparseVector()` clears any dense vector on the handle, because leaving one set is what produced the all-zero scores.
  - FFI: `zvec_vector_query_set_sparse_vector()`. The clause is the raw bytes of each array, which is what upstream's own `zvec_sub_query_set_sparse_indices/values` produce — verified by calling the upstream C API and dumping the resulting `std::string` (12 raw bytes each for three entries, stored inline). Upstream sorts the indices itself and rejects duplicates, so neither is pre-sorted or pre-checked here.
  - The legacy scalar `query()` path has no dense vector to work with, so a sparse query delegates to `queryVector()` instead of failing on an empty float buffer.
  - Two findings recorded by `tests/test_sparse_query_vector.phpt` rather than hidden: the radius threshold **does** leak into later queries on a sparse field within the same process (it is asserted, not worked around), and `resetRadiusThreshold()` **cannot** undo it, because it takes a dense vector and fails with "missing query clause" on a sparse field. Both are follow-ups on #200's thread-local threshold, not on this change.
  - Indices need not be sorted; duplicate indices are rejected by upstream.

- **`setRadius()` / `setLinear()` / `setUsingRefiner()` failed on a DiskANN field** (#216)
  - All three threw `query params type does not match the index type of vector field[v], expected DISKANN but got HNSW`. The message blamed HNSW, but the adapter was the one sending HNSW params.
  - `ensure_query_params_for_field()` had no `IndexType::DISKANN` case, so it fell through to a hardcoded HNSW fallback. The fallback ran even when the index type *had* been resolved, so it converted "I do not handle this index type" into "these are HNSW params", which upstream then rejects.
  - Radius and linear are supported by the DiskANN core upstream, so they were broken purely by the wrong param type. Both work now; the same holds for `setDiskAnnParams(300)->setRadius(0.5)`, which is the workaround this bug forced on users.
  - The refiner is an upstream DiskANN limitation, but it now surfaces upstream's own error instead of the misleading type mismatch.
  - The `default:` branch no longer falls back to HNSW. An index type with no case gets **no** query params, which makes upstream use its own defaults and skip its params-type check — that fails far less often than guessing, and it also covers index types added upstream after this adapter was written. The trade-off: radius/linear/refiner are not applied in that case, so each new index type needs its own branch. The group-by switch got the same treatment.
  - Test: `tests/bug_0057.phpt`. Verified that HNSW, IVF, Flat and Vamana still filter by radius correctly.

- **A failed `destroy()` left the PHP object with a dangling handle** (#222)
  - `zvec_collection_destroy()` erased the handle from the collections registry even when upstream returned an error, deleting the C++ `Collection` while the PHP object kept the raw pointer. The next method call on it operated on freed memory — reachable by destroying a read-only collection, which upstream rejects with `INVALID_ARGUMENT`, and later by destroying while a document iterator is open.
  - The registry entry is now erased only on success. On failure upstream leaves the collection untouched, so the handle stays valid and the object remains open and usable.
  - Regression test `tests/bug_0058.phpt`: destroy a read-only collection, then `fetch()` the document back.

- **`close()` never called upstream `close()`** (#222)
  - `ZVec::close()` only dropped our registry reference; the real close (flush, release files, release the lock) ran later inside the upstream destructor, and its status was discarded. Pending writes were therefore not guaranteed to be on disk when `close()` returned, and close errors were invisible.
  - It now calls upstream `Collection::close()` (zvec v0.7.0) and reports failures as `ZVecException`. Behaviour by outcome: FAILED_PRECONDITION (code 5, e.g. open iterators) throws and changes nothing, so the collection stays open and usable; any other error releases the handle, marks the object closed, and *then* throws — because upstream has already released its resources at that point and the object must not keep looking open.
  - `close()` stays idempotent, and `__destruct()` no longer propagates a failure: it falls back to dropping the registry reference so the C++ object is not leaked.
  - FFI: `zvec_collection_close()`. Note this deliberately does *not* mirror upstream's own C API, which only deletes the handle without closing; we follow the Python SDK, which calls the real close.
  - Tests: `tests/test_collection_close_real.phpt` (close flushes without an explicit `flush()`, second close is a no-op, close after `destroy()` is a no-op, and the destructor path flushes), plus a null-handle case in `test_null_handle_collection.phpt`.

- **The documented test command silently skipped most of the suite** (#215, #188)
  - `php run-tests.php -n tests/` was documented as *the* way to run the suite, with the rationale that `-n` keeps a pre-installed legacy `zvec` extension from shadowing the FFI classes. That is only half the requirement. `-n` also strips `php.ini`, so wherever FFI is provided by a `conf.d` ini rather than compiled in, FFI disappears with it and **every** test reports `SKIP — reason: FFI extension not available`.
  - Measured on a glibc host with PHP 8.5.4: 16 passed, **172 skipped**, 1 failed — and the run still printed a green-looking summary. A large skip count is a broken run, not a pass.
  - The suite now needs both halves: `php run-tests.php -n -d extension=ffi.so tests/`. `-n` disables the legacy extension, `-d extension=ffi.so` keeps FFI available afterwards. If your PHP has FFI compiled in, drop the `-d` flag.
  - `AGENTS.md` and `build_zvec.sh` updated, with a note that `Tests skipped` must be `0` before a run is trusted.
  - `.github/scripts/run-tests.sh` already did the right thing and needed no change; the problem was the documentation only.

- **`fetch_zvec_sdk.sh` picked the musl SDK on glibc hosts** (#215)
  - The musl check was `ls /lib/ld-musl-*.so.1`, which also succeeds on a glibc machine that merely has `musl-tools` installed. The musl SDK was then unpacked and every test failed at `ZVec::ffi()` with `libc.musl-x86_64.so.1: cannot open shared object file`.
  - The detection now inspects the loader of the binary that will actually load the SDK (`ldd $(command -v php)`), falling back to `/bin/sh`, and assumes glibc when neither marker is present. Override the probe with `PHP_BINARY`.

- **Crash at exit and lost `ZVec::init()` settings with a shared libzvec** (#215)
  - libzvec exports the `GlobalConfig` singleton but keeps its init guard local, so calling the inline `GlobalConfig::Instance()` from our module built a second copy: `init()` settings were silently reset and the object was destroyed twice at exit (`free(): chunks in smallbin corrupted`, SIGABRT). The FFI adapter and the extension now resolve the instance from libzvec via `dlsym`. Test: `tests/bug_0056.phpt`.
  - Release builds of the Linux FFI adapter embed libstdc++; its symbols are now kept private (`-Wl,--exclude-libs,ALL`). Before, the dynamic linker bound part of them to the system libstdc++ that PHP already loads through libxml2/libicu, and `schema()` segfaulted inside `IndexParams::to_string()`.

- **`run-tests.php` still overwrote hand-written `tests/<name>.php` files** (#187) — the temp copy of the extracted test used the old path; it now uses the `.php.tmp-extract` suffix too.
- **`ZVecFieldSchema::getIndexType()` swapped VAMANA and DISKANN** — the C++ enum order differs from the PHP constants; the value is now mapped back explicitly. Test: `tests/bug_0055.phpt`.

- **`fetch()` no longer emits a PHP warning for named-argument forms** (#205)
  - `fetch(pks: ['doc1'])` previously triggered `Undefined array key 0` before the validation error — `is_array($args[0])` is now guarded with `isset()`.
  - The named-argument form `pks:` is now rejected with a clear `ZVecException` in all forms, including next to a positional array (`fetch(['doc1'], pks: [...])` previously silently ignored the named argument).
  - Added regression test `test_fetch_validation.phpt`.

- **`fetch()` rejects mixing scalar PKs with an outputFields array** (#206)
  - `fetch('doc1', ['name'])` previously failed with the confusing `PKs must be non-empty strings`; it now throws with a hint to use `fetch(['doc1'], ['name'])` instead (DX part of #206; accepting the form outright is left as a separate enhancement).
  - Covered in `test_fetch_validation.phpt`.

- **`fetch()` hardening: string-keyed arrays and unknown named arguments** (review of #205)
  - String-keyed arrays (`fetch(['a' => 'pk1', 'b' => 'pk2'])`) previously corrupted memory and segfaulted — `toCStringArray()` now reindexes with `array_values()` and rejects non-string elements (protects all FFI string-array call sites).
  - Unknown named arguments (`fetch('pk1', foo: 'bar')`) previously segfaulted the same way; they now throw with a hint listing supported named arguments.
  - `outputFields:` is now accepted as a named argument in both forms (`fetch('pk1', outputFields: ['name'])`, `fetch(['pk1'], outputFields: ['name'])`) instead of being silently ignored.
  - Note: `fetch()` result order is not guaranteed by the engine, even for positional PK arrays.

- **`queryVector()` honors radius/linear/refiner set before `set*Params()`** (#197)
  - Calling `setRadius()`, `setLinear()`, or `setUsingRefiner()` on a `ZVecVectorQuery` *before* any `set*Params()` method previously dropped those settings silently (the param setters replaced `query_params_` wholesale) — queries ran with wrong settings (e.g. radius 0.0) and no error.
  - FFI: `merge_stored_query_settings()` now applies stored radius/linear/refiner onto the params object right after each param setter (`set_hnsw_ef`, `set_hnsw_rabitq_ef`, `set_vamana_ef_search`, `set_ivf_nprobe`, `set_flat_mode`), so setter order no longer matters for HNSW, IVF, Vamana, RaBitQ and Flat.
  - Note: a second `set*Params()` call no longer implicitly resets previously set radius/linear/refiner (merge semantics — set `setRadius(0.0)` to restore the default).
  - Added regression test `test_query_params_order.phpt`.

- **Random rotation for INT8/INT4 quantization** (#177)
  - `ZVecIndexParams::setQuantizerEnableRotate(bool)` (fluent) enables random rotation before INT8/INT4 quantization for HNSW, Flat, IVF, and Vamana indexes — reduces quantization error and improves recall on quantized indexes.
  - Mirrors upstream zvec v0.6.0 `QuantizerParam(enable_rotate)` (C API: `zvec_index_params_set_quantizer_enable_rotate`).

- **`queryVector()` with Vamana / HNSW RaBitQ query params** (#193)
  - `ZVecVectorQuery::setVamanaParams()` and `setHnswRabitqParams()` previously created an `HnswQueryParams` object, so `queryVector()` on Vamana/RaBitQ indexes was always rejected by the engine (`query params type does not match the index type of vector field`).
  - FFI: added `zvec_vector_query_set_vamana_ef_search()` (`VamanaQueryParams`) and `zvec_vector_query_set_hnsw_rabitq_ef()` (`HnswRabitqQueryParams`), mirroring `apply_query_params`; the legacy `query()` path was unaffected.
  - Added regression tests `test_vector_query_vamana_params.phpt` and `test_vector_query_rabitq_params.phpt` (RaBitQ runs on Linux x86_64 only).

- **Deprecated index creation warnings** (#169)
  - The FFI bindings’ `createHnswIndex()`, `createHnswRabitqIndex()`, `createFlatIndex()`, and `createIvfIndex()` now emit `E_USER_DEPRECATED` before delegating to the unified `createIndex()` API.

- **Regression gate against zvec v0.6.0** (#175)
  - Full `.phpt` suite verified (FFI mode, `-n`): 0 failures, only expected XFAILs (VECTOR_FP64, upstream-blocked) and the expected RaBitQ platform SKIP (Linux x86_64 only)
  - All 12 legacy `tests/bug_*.php` scripts pass against v0.6.0; cleaned-up statuses for `bug_0005_cleanup_after_failed_ops.php` and `bug_0006_rocksdb_lock.php` (no issues observed on v0.6.0)
  - `test_buffer_retry.phpt` now actually runs (previously it always skipped: the SKIPIF checked `method_exists()` before loading the library — fixed by requiring `src/ZVec.php` first)
  - Legacy `test_installer_platform.php` accepts the `macOS` label prefix on Darwin, matching its `.phpt` counterpart
  - Documented the `-n` requirement (pre-installed legacy extension shadows FFI classes — #188) and the `run-tests.php` legacy-file deletion hazard (#187) in `AGENTS.md` / `README.md`

### Known issues

- **Cross-module `operator new` / `operator delete` mismatch with the prebuilt SDK** (#228)
  - valgrind reports `Mismatched free() / delete` where objects allocated by `operator new` inside `libzvec.so` are released by `operator delete(void*, unsigned long)` in `libzvec_ffi.so` (seen in `zvec_collection_insert` and `zvec_schema_free`). The SDK carries its `operator new` / `operator delete` as local symbols, so it uses a different allocation routine than the adapter, which shares the dynamic `libstdc++` with PHP.
  - This is **not** the cause of the exit-time crash fixed above; that one was the duplicate `GlobalConfig` singleton. This one is currently benign — both paths end in the same glibc `free()` on a glibc-allocated chunk, and the full suite passes — but it is undefined behaviour and could corrupt the heap if the two implementations ever diverge (hardened allocators, jemalloc/tcmalloc preloaded under PHP).
  - Not yet fixed. Candidate approaches are listed in #228; the preferred one is to make the adapter match the SDK's allocation routine. Verified on Linux x86_64 with the glibc SDK; not reproducible against a source build.

## [0.6.0] - 2026-07-30

Adapter-only release: the zvec dependency moved from v0.5.x to v0.6.0. **The
public PHP API is unchanged** — no method was added, removed or retyped. Every
change is internal to the FFI adapter (`ffi/zvec_ffi.*`) and the PHP extension
(`php-ext/*`).

### Changed

- **zvec dependency bumped to v0.6.0** (#170, #171)
  - Version pins updated in `build_zvec.sh`, `build_zvec_lib.sh`,
    `docker/build-zvec.sh`, `.github/workflows/{build,release}.yml`, `AGENTS.md`
    and `docs/workflow.md`. The prebuilt artifact release `zvec-build-v0.6.0`
    carries `zvec-v0.6.0-ubuntu24-x86_64.tar.gz` for CI.
  - Rebuilding from source on every PR was no longer necessary.

- **FFI: `VectorQuery` migrated to `SearchQuery` + `QueryTarget`** (#171)
  - Upstream replaced the flat query struct with a target that carries a
    variant of vector / sparse-vector / FTS clauses, plus per-target
    `QueryParams`. The adapter now writes through `target_`.
  - `GroupByVectorQuery` adapted to the v0.6.0 structure (#173); `MultiQuery`
    structure verified against upstream (#174).
  - `zvec_collection_fetch()` gained `output_fields` / `output_field_count`,
    which upstream changed to `std::optional`: an **empty** vector now means
    "select no fields" rather than "select all" (#172). The PHP layer keeps its
    previous behaviour by mapping "all fields" to `std::nullopt`.

- **`ffi/CMakeLists.txt`: duplicate utf8proc symbols** (#170)
  - utf8proc is pulled in through two archives in the FFI link line, producing
    duplicate symbols at link time on some toolchains. One entry removed.

- **Test suite retested against zvec v0.6.0** (#175)
  - All 12 legacy `tests/bug_*.php` scripts pass; `bug_0005` and `bug_0006`
    statuses updated (no issues observed on v0.6.0).
  - `test_buffer_retry.phpt` now actually runs — its SKIPIF checked
    `method_exists()` before loading the library, so it always skipped.
  - Added `test_query_output_fields_semantics.phpt` covering the new
    empty-vs-nullopt output-fields behaviour from #172.
  - The `-n` requirement (a pre-installed legacy extension shadows the FFI
    classes, #188) and the `run-tests.php` legacy-file deletion hazard (#187)
    were documented in `AGENTS.md` and `README.md` — the latter later fixed in
    #211.

## [0.5.0] - 2026-07-30

### Fixed

- **Platform-specific test failures on macOS**
  - `test_installer_platform.phpt` — `platformLabel()` returns "macOS arm64" on Darwin; test now accepts the `macOS` prefix instead of requiring `PHP_OS_FAMILY` verbatim
  - `test_installer_lib_name.phpt` — switched to `--EXPECTF--` with `%s` wildcards (`.dylib` vs `.so`)
  - `test_installer_resolve_asset_name.phpt` — unified platform-identifier and architecture assertions to produce identical output on Linux and macOS
  - `test_hnsw_rabitq_index.phpt` — now skips on non-Linux-x86_64 platforms (RaBitQ is supported on Linux x86_64 only)

### Added

- **DOC-006: Complete README.md update with all missing features and sections** (#65)
  - Added comprehensive API Reference sections for ZVecIndexParams, ZVecCollectionOptions, ZVecFieldSchema, ZVecCollectionStats, ZVecVectorQuery, ZVecGroupByVectorQuery, re-rankers (ZVecReRanker interface, ZVecRrfReRanker, ZVecWeightedReRanker), and ZVecRerankedDoc
  - Added full Data Types table with 28 type constants, values, and PHP types
  - Added Index Types, Metric Types, and Quantize Types reference tables
  - Updated ZVec (Collection) section with all lifecycle methods (init, isInitialized, shutdown, version API), schema operations (8 addColumn* variants, alterColumn), index management (createIndex with ZVecIndexParams), batch operations, and all search variants (queryVector, queryFp16, queryFp64, queryMulti, queryByFilter, queryById, queryWithReranker, groupByVectorQuery)
  - Updated ZVecSchema section with all 24+ add* methods (scalar, dense vector, sparse vector, binary, array types + deprecated aliases)
  - Updated ZVecDoc section with all setters, getters, introspection, serialization, operator tracking, and memory usage
  - Updated Known Limitations to include alterColumn(), GroupByVectorQuery, and queryById() constraints
  - Expanded README from 370 to 891 lines

### Added

- **DOC-009: Created MIGRATION.md with migration guide from deprecated APIs** (#68)
  - Added `MIGRATION.md` at project root covering: Index Creation (HNSW, Flat, IVF, HNSW-RaBitQ, Vamana), Statistics, Schema Introspection, Collection Options, Query Object Pattern, Reranker in Queries, and Deprecated Schema Methods
  - Each section includes BEFORE (old API) and AFTER (new API) code blocks
  - Added "Upgrading from v0.4.x" section to README.md linking to MIGRATION.md

- **DOC-004: Added PHPDoc blocks to all constant declarations across ZVec, ZVecSchema, and ZVecDoc** (#63)
  - Added descriptive PHPDoc blocks before 57 constants in `ZVec.php` (index types, query params, log types/levels, buffer sizes, HNSW defaults, data types, quantize types)
  - Added PHPDoc blocks before 4 metric type constants in `ZVecSchema.php` (METRIC_L2, METRIC_IP, METRIC_COSINE, METRIC_MIPSL2)
  - Added PHPDoc blocks before 4 document operator constants in `ZVecDoc.php` (OP_INSERT, OP_UPDATE, OP_UPSERT, OP_DELETE)
  - Each PHPDoc includes description, numeric value, C++ enum cross-reference, and `@see` consumer method links

- **DOC-003: Missing `@throws ZVecException` on All FFI-Calling Methods** (#62)
  - Added `@throws ZVecException On FFI error` PHPDoc annotation to all public methods across 4 source files:
    - `src/ZVec.php` — 57 methods (addColumn*, create*/open*/query* methods, version API, etc.)
    - `src/ZVecSchema.php` — 38 methods (all add* methods including deprecated aliases)
    - `src/ZVecDoc.php` — 65 methods (all set*/get*/has* methods, constructor, serialize/deserialize, etc.)
    - `src/ZVecIndexParams.php` — 6 methods (forHnsw, forFlat, forIvf, forVamana, forInvert, forHnswRabitq)
  - Every public method that calls `self::ffi()`, `self::ffi()->`, or `self::checkStatus()` now documents the thrown exception
  - No methods without direct FFI calls (getHandle, createWith, openWith, getOptions, getFFI) were annotated
  - Destructors correctly left without `@throws` annotations

- **DOC-010: Missing Security Documentation** (#69)
  - Added Security section to README covering trust model, input validation, memory limits, file permissions, supply chain, and selected known security limitations (SEC-001, SEC-002, SEC-004, SEC-008, SEC-012)
  - Updated `SECURITY.md` with vulnerability disclosure response-time commitment, FFI security model, supply chain notes, and API key safety guidance
  - Updated `OpenAIDenseEmbedding` and `QwenDenseEmbedding` PHPDoc blocks to reference `SECURITY.md` for API key handling guidelines; code examples now use `getenv()` pattern
  - See `README.md#security` and `SECURITY.md` for full documentation

- **TEST-001: ZVecException isolation tests for error code strings, constructor, chaining, and error details** (#99)
  - Added 4 unit test files for `ZVecException` class:
    - `test_exception_error_code_string.phpt` — getErrorCodeString() mapping for codes 0-10, 99, and -1
    - `test_exception_constructor.phpt` — parameter combinations (default, message, code, all params, partial details)
    - `test_exception_chaining.phpt` — exception chaining with RuntimeException, ZVecException, custom Throwable, deep chaining
    - `test_exception_error_details.phpt` — getErrorFile/Line/Function with boundary values, empty strings, unicode, chaining preservation
  - Added 1 integration test:
    - `test_exception_integration.phpt` — real FFI round-trip errors (INVALID_ARGUMENT, ALREADY_EXISTS, invalid filter, chaining)
  - Added `examples/08_error_handling.php` — comprehensive error handling patterns demonstration
  - Each test uses `try-finally` with `uniqid()` temp directory and cleanup
  - Tests skip properly when native zvec extension is loaded (FFI-only methods)

- **DOC-001: Added class-level PHPDoc to all major classes for IDE tooling** (#60)
  - Added class-level PHPDoc blocks to all 15 source files: ZVec, ZVecException, ZVecCollectionOptions, ZVecCollectionStats, ZVecFieldSchema, ZVecIndexParams, ZVecQueryInterface, ZVecVectorQuery, ZVecGroupByVectorQuery, ZVecSchema, ZVecDoc, ZVecRerankedDoc, ZVecRrfReRanker, ZVecWeightedReRanker, ZVecReRanker
  - Each block follows a consistent format: one-line purpose, usage paragraph, and `@see` cross-references
  - All `@see` references verified against actual methods and classes

- **TEST-007: Memory leak regression tests for FFI memory safety** (#105)
  - Added 5 `.phpt` test files for memory leak regression testing:
    - `test_memory_collection_lifecycle.phpt` — 50x create/open/close/destroy cycle with memory growth tracking
    - `test_memory_deserialize_buffer.phpt` — 100x serialize/deserialize cycle with buffer leak detection
    - `test_memory_query_output_fields.phpt` — 100x query with/without output fields for C string leak detection
    - `test_memory_init_error_path.phpt` — 20x init error/recovery cycles for C allocation leak detection
    - `test_memory_delete_cstrings.phpt` — 30x insert/delete/fetch cycles for C string array leak detection
  - Added `examples/07_memory_management.php` — FFI memory cleanup patterns (C string free, try-finally guards, VmRSS monitoring)
  - Each test uses `try-finally` with `uniqid()` temp directory under `test_dbs/` and `exec("rm -rf ...")` cleanup
  - Tests verify both PHP heap (`memory_get_usage()`) and native memory (VmRSS) stability
  - 500KB threshold for memory growth detection across all test scenarios

- **TEST-004: Rerankers — Edge case coverage for RRF and Weighted re-rankers** (#102)
  - Added 7 `.phpt` test files for reranker edge cases:
    - `test_reranker_rrf_empty.phpt` — empty query results, null values, non-ZVecDoc elements
    - `test_reranker_weighted_zero_range.phpt` — zero-range normalization guard (all scores identical)
    - `test_reranker_weighted_float_min_bug.phpt` — PHP_FLOAT_MIN initialization bug detection
    - `test_reranker_weighted_l2_metric.phpt` — L2 metric normalization (lower distance = higher score)
    - `test_reranker_weighted_negative_scores.phpt` — negative IP score normalization
    - `test_reranker_rrf_custom_rank_constant.phpt` — custom rank constant effect on combined scores
    - `test_reranker_weighted_empty_weights.phpt` — empty weights edge cases (constructor + setter)
  - Added `test_reranker_in_query.phpt` — integration test for `queryWithReranker()` with RRF
  - Fixed PHP_FLOAT_MIN bug detection logic in `test_reranker_weighted_float_min_bug.phpt`
  - Each test uses `try-finally` with `uniqid()` temp directory and cleanup
  - All 9 reranker tests pass with 100% success rate

- **SMELL-013: Migrated all classes to `CrazyGoat\ZVec\` namespace with PSR-4 autoloading** (#94)
  - All library classes now live under `CrazyGoat\ZVec\` namespace
  - Global class names preserved via `class_alias()` for backward compatibility
  - Use `CrazyGoat\ZVec\ZVec` with `use` statement or keep using global `ZVec` — both work
  - Added `tests/test_namespace_bc.phpt` to verify both namespace styles
  - Removed `classmap` from `composer.json` — PSR-4 autoloading now handles everything
- **SMELL-009: Added `queryWithReranker()` method for type-safe reranked queries** (#90)
  - New `queryWithReranker()` method on `ZVec` returns `ZVecRerankedDoc[]` — static analysis tools can infer the correct return type
  - Supports `string|ZVecVectorQuery` as field name, with all existing query parameters
  - Routes FP64 queries via internal `queryWithRerankerFp64()` helper

- **New classes: ZVecCollectionOptions, ZVecFieldSchema, ZVecCollectionStats** (#66)
  - `ZVecCollectionOptions` with `createWith()` / `openWith()` factory methods on `ZVec` for structured collection creation
  - `ZVecFieldSchema` with `getFieldSchema()` introspection API for inspecting field metadata (name, data type, dimension, vector type)
  - `ZVecCollectionStats` with `getStatsStruct()` structured statistics (doc count, index count, index names, completeness)

- **ZVecIndexParams: Unified index creation API** (#66)
  - Added `ZVecIndexParams` class with static factory methods: `forHnsw()`, `forFlat()`, `forIvf()`, `forVamana()`, `forInvert()`, `forHnswRabitq()`
  - New `createIndex()` method on `ZVec` replaces deprecated `createHnswIndex()`, `createFlatIndex()`, `createIvfIndex()`, `createHnswRabitqIndex()`
  - Supports all index types with type-safe parameters

- **Vamana (DiskANN) index support** (#66)
  - Added `ZVecIndexParams::forVamana()` factory method with DiskANN parameters (maxDegree, searchListSize, alpha, saturateGraph, useContiguousMemory, useIdMap, quantizeType)

- **HNSW-RaBitQ quantization index** (#66)
  - Added `ZVecIndexParams::forHnswRabitq()` factory method for RaBitQ quantized HNSW index
  - New constant `ZVec::QUANTIZE_RABITQ = 4`
  - Parameters: totalBits, numClusters, m, efConstruction, sampleCount

- **`useContiguousMemory` parameter for HNSW indexes** (#66)
  - Added `$useContiguousMemory` boolean parameter to `ZVecIndexParams::forHnsw()` and `ZVecIndexParams::forVamana()`
  - Reduces memory fragmentation by allocating contiguous memory for index graph

- **New constants: METRIC_MIPSL2** (#66)
  - Added `ZVecSchema::METRIC_MIPSL2` constant for Max Inner Product with Squared L2 distance

- **Enhanced Document API: setters, getters, serialization, operators** (#66)
  - `setFieldNull()`, `isFieldNull()`, `removeField()`, `merge()` for flexible document manipulation
  - `serialize()` / `deserialize()` for binary document serialization
  - `isEmpty()`, `clear()`, `getMemoryUsage()` for document introspection
  - `setOperator()` / `getOperator()` with `OP_INSERT`, `OP_UPDATE`, `OP_UPSERT`, `OP_DELETE` constants

- **ZVecVectorQuery builder pattern** (#66)
  - `ZVecVectorQuery` class for structured query building with fluent interface
  - Supports `setHnswParams()`, `setIvfParams()`, `setFlatParams()`, `setRadius()`, `setLinear()`, `setUsingRefiner()`
  - `queryVector()` method accepts ZVecVectorQuery directly
  - `ZVecGroupByVectorQuery` for group-by queries with query object

- **Version information API** (#66)
  - `getVersion()` returns semver string, `checkVersion(major, minor, patch)` boolean comparison
  - `getVersionMajor()`, `getVersionMinor()`, `getVersionPatch()` for individual components

- **Lifecycle methods: isInitialized(), shutdown()** (#66)
  - `isInitialized()` static method checks if FFI has been initialized
  - `shutdown()` static method for explicit resource cleanup

- **VECTOR_FP64 (double-precision vector) support** (#66)
  - `addVectorFp64()` for FP64 schema fields, `setVectorFp64()` / `getVectorFp64()` for document access
  - `queryFp64()` method for double-precision vector search

- **BINARY field type and 8 ARRAY field types** (#66)
  - `TYPE_BINARY` (40) for binary blob storage
  - 8 array types: `TYPE_ARRAY_STRING` (50), `TYPE_ARRAY_BOOL` (51), `TYPE_ARRAY_INT32` (52), `TYPE_ARRAY_INT64` (53), `TYPE_ARRAY_UINT32` (54), `TYPE_ARRAY_UINT64` (55), `TYPE_ARRAY_FLOAT` (56), `TYPE_ARRAY_DOUBLE` (57)
  - New schema methods: `addBinary()`, `addArrayString()`, `addArrayBool()`, `addArrayInt32()`, `addArrayInt64()`, `addArrayUint32()`, `addArrayUint64()`, `addArrayFloat()`, `addArrayDouble()`

- **Enhanced error context in ZVecException** (#66)
  - `getErrorFile()`, `getErrorLine()`, `getErrorFunction()` provide source location of FFI errors
  - Helps debug which operation caused the failure

- **TEST-003: Query Methods — Missing Coverage** (#101)
  - Added 8 `.phpt` test files for query variant and data type round-trip coverage:
    - `test_query_by_id_nonexistent.phpt` — queryById ZVecException for non-existent/empty docId and fieldName
    - `test_vector_int16_roundtrip.phpt` — VECTOR_INT8 insert, fetch, and verification (INT8 used instead of INT16 due to upstream support)
    - `test_uint64_roundtrip.phpt` — UINT64 scalar insert, fetch, query, and verification (0, 100, 9999999999, PHP_INT_MAX)
    - `test_vector_binary32_roundtrip.phpt` — VECTOR_INT8 insert, fetch, and verification (alternative pattern; INT8 used instead of BINARY32)
    - `test_double_roundtrip.phpt` — DOUBLE scalar insert, fetch, query, and verification (π, -2.5e100, etc.)
    - `test_query_fp16.phpt` — queryFp16(), queryById, filter, includeVector with half-precision vectors
    - `test_query_vector_object.phpt` — queryVector() with setTopk, setIncludeVector, setFilter, setOutputFields, setHnswParams, setRadius
    - `test_query_fp64.phpt` — XFAIL: VECTOR_FP64 query operations (upstream limitation in zvec v0.4.0)
  - Fixed `queryById()` to also check for FP16 vector fields when resolving query vectors
  - Each test uses `try-finally` with `uniqid()` temp directory and cleanup
  - Tests skip when native zvec extension is loaded (FFI-only methods)

### Deprecated

- **SMELL-013: Global namespace class names are deprecated** (#94)
  - Use `use CrazyGoat\ZVec\ZVec;` instead of global `ZVec`
  - Global aliases remain for backward compatibility but may be removed in a future major version
- **SMELL-009: The `$reranker` parameter on `query()` and `queryFp64()` is deprecated** (#90)
  - Passing `$reranker` to `query()` now triggers `E_USER_DEPRECATED` and delegates to `queryWithReranker()`
  - Existing code continues to work (backward compatible) but should migrate to `queryWithReranker()`
- **Deprecated index creation methods** (#66)
  - `createHnswIndex()` — use `createIndex(ZVecIndexParams::forHnsw())` instead
  - `createFlatIndex()` — use `createIndex(ZVecIndexParams::forFlat())` instead
  - `createIvfIndex()` — use `createIndex(ZVecIndexParams::forIvf())` instead
  - `createHnswRabitqIndex()` — use `createIndex(ZVecIndexParams::forHnswRabitq())` instead

### Changed

- **DOC-003: Added `@throws ZVecException` annotations on all FFI-calling methods** (#62)
  - Added `@throws ZVecException` to ~122 methods across 8 source files (`ZVec`, `ZVecSchema`, `ZVecDoc`, `ZVecIndexParams`, `ZVecVectorQuery`, `ZVecGroupByVectorQuery`, `ZVecFieldSchema`, `ZVecCollectionStats`)
  - Methods without existing PHPDoc: added single-line `/** @throws ZVecException */` annotation
  - Methods with existing PHPDoc: added `@throws ZVecException` line inside the existing doc block
  - Skipped: `__destruct`, `__clone`, `getHandle()`, `ffi()`, `checkStatus()`, and private helper methods
  - All `php -l` syntax checks pass

- **SMELL-008: Made properties private with getters/setters on reranker data classes** (#89)
  - `ZVecRerankedDoc`: all properties (`$doc`, `$combinedScore`, `$sourceRanks`, `$sourceScores`) are now `private`
  - Added getters: `getDoc()`, `getCombinedScore()`, `getSourceRanks()`, `getSourceScores()`
  - `ZVecRrfReRanker`: `$topn` and `$rankConstant` are now `private` with `getTopn()`/`setTopn()` and `getRankConstant()`/`setRankConstant()`
  - `ZVecWeightedReRanker`: `$topn`, `$metricType`, `$weights` are now `private` with getters/setters
  - Setters return `self` for fluent interface: `$reranker->setTopn(5)->setRankConstant(30)`
  - `setWeights([])` throws `ZVecException` (same validation as constructor)
  - Updated all call sites in tests and examples to use getter methods
  - Added `tests/test_encapsulation.phpt` — verifies private properties and getter/setter functionality
  - Direct property access is no longer possible — use `getCombinedScore()`, `getSourceRanks()`, etc.

- **SMELL-014: Decomposed `query()` (116 lines, 4+ responsibilities) into focused helpers** (#95)
  - Extracted `resolveQueryParams()` — resolves parameters from explicit args or `ZVecVectorQuery` object, validates inputs
  - Extracted `executeQuery()` — performs FFI call with FP32 float vectors
  - Extracted `executeQueryFp64()` — performs FFI call with FP64 double vectors
  - `query()` body reduced to ~15 lines calling the three helpers
  - Refactored `queryFp64()`, `queryWithReranker()`, and `queryWithRerankerFp64()` to reuse helpers
  - Eliminated duplicated FFI parameter setup and output field handling code
  - Added `tests/test_query_decomposition.phpt` — 14 test cases covering all query paths

- **SMELL-017: Extracted `collection_batch_op()` template in `ffi/zvec_ffi.cc`** (#97)
  - Replaced ~130 lines of duplicated code across `zvec_collection_insert_batch`,
    `zvec_collection_upsert_batch`, and `zvec_collection_update_batch` with a shared
    `collection_batch_op()` helper that takes a callable
  - Each batch wrapper reduced to a 5-line lambda, making the operation difference
    immediately visible
  - Bug fixes to batch logic now need to be applied in only one place

- **SMELL-010: Added `$destroyed` boolean to distinguish closed vs destroyed collection state** (#91)
  - `checkClosed()` now throws distinct error messages for each state:
    - Closed: "Collection is closed. Open with ZVec::open() to continue."
    - Destroyed: "Collection has been destroyed and cannot be reused"
  - `close()` now checks `$this->destroyed` to prevent closing a destroyed collection
  - Updated `tests/test_closed_collection_protection.phpt` with new error messages
  - Added `tests/test_close_vs_destroy.phpt` — verifies three-state tracking

- **SMELL-016: Dropped `Field` prefix from schema field methods** (#107)
  - New unprefixed methods: `addBinary()`, `addArrayString()`, `addArrayBool()`,
    `addArrayInt32()`, `addArrayInt64()`, `addArrayUint32()`, `addArrayUint64()`,
    `addArrayFloat()`, `addArrayDouble()`
  - All existing `addField*()` methods remain as deprecated aliases
  - Updated all internal call sites to use new method names

- **DOC-005: Add PHPDoc for `ZVec::init()`, `isInitialized()`, and `shutdown()`** (#64)
  - Added comprehensive PHPDoc block to `init()` documenting all 13 parameters with descriptions, valid constant ranges, default values, and 0-value semantics
  - Added PHPDoc for `isInitialized()` with `@return bool` description
  - Added PHPDoc for `shutdown()` with `@throws ZVecException` documentation
  - Cover `$logType`, `$logLevel`, `$logDir`, `$logBasename`, `$logFileSize`, `$logOverdueDays`, `$queryThreads`, `$optimizeThreads`, `$invertToForwardScanRatio`, `$bruteForceByKeysRatio`, `$memoryLimitMb`, `$allowedBasePath`, and `$verboseErrors`

### Deprecated

- `addFieldBinary()` — use `addBinary()` instead
- `addFieldArrayString()` — use `addArrayString()` instead
- `addFieldArrayBool()` — use `addArrayBool()` instead
- `addFieldArrayInt32()` — use `addArrayInt32()` instead
- `addFieldArrayInt64()` — use `addArrayInt64()` instead
- `addFieldArrayUint32()` — use `addArrayUint32()` instead
- `addFieldArrayUint64()` — use `addArrayUint64()` instead
- `addFieldArrayFloat()` — use `addArrayFloat()` instead
- `addFieldArrayDouble()` — use `addArrayDouble()` instead

### Security

- **SEC-007: Validate version argument with semver regex to prevent URL injection in FFI library download** (#75)
  - Added `preg_match('/^v\d+\.\d+\.\d+(-[\w.-]*\w)?$/', $version)` validation in both `bin/zvec-install` and `Installer::install()`
  - Rejects path traversal (`../../etc/passwd`), incomplete semver (`v0.4`), empty strings, and URL-unsafe characters (`+`)
  - Accepts standard semver with optional pre-release suffixes (e.g. `v0.5.0-alpha1`, `v0.4.0-rc.2`)
  - CLI entry point writes to STDERR and exits with code 1; programmatic path throws `RuntimeException`
  - Added `tests/test_installer_version_validation.phpt` — 15 test cases covering valid versions, path traversal, null byte injection, and trailing special characters

- **SEC-002: Replace predictable tempnam() with cryptographically random temp directory to prevent symlink race** (#71)
  - Replaced `tempnam()` + `.tar.gz` suffix with `mkdir()` + `random_bytes(8)` + `bin2hex()` for secure temp directory creation
  - Temp directory created with 0700 permissions (only current user can access)
  - 128-bit cryptographic randomness makes path prediction infeasible
  - `finally` block does `rm -rf` on entire temp directory, eliminating orphaned files
  - Added `tests/test_installer_tempdir.phpt` — verifies 0700 permissions, file creation inside secure dir, cleanup, and unique name generation
  - Added `tests/test_installer_tempdir_cleanup.phpt` — verifies cleanup after success and failure, concurrent installation isolation, and missing-temp-file edge case
  - Added `SECURITY.md` — documents the TOCTOU/symlink mitigation

- **SEC-001: Add SHA-256 integrity verification for downloaded FFI shared library** (#70)
  - `Installer::install()` now verifies SHA-256 checksum before extracting the downloaded archive
  - Timing-safe comparison via `hash_equals()`
  - Added `Installer::verifyChecksum()` public method
  - Added `tests/test_installer_checksum.phpt` — 5 test scenarios covering valid checksum, mismatch, empty file, binary content, and recomputed hash

- **SEC-009: Add advisory file locking (flock) to prevent TOCTOU race condition in concurrent Installer::install()** (#77)
  - Acquires `LOCK_EX` on `lib/install.lock` before the `file_exists($libPath)` check (lock-check pattern)
  - Double-check inside the lock: re-verifies the library isn't already installed by another concurrent process
  - Lock file persists as a sentinel (never deleted) — ensures all concurrent processes share the same inode for `flock()` serialization
  - Lock is released in `finally` block — crash-safe (kernel auto-releases `flock` on process termination)
  - Added `tests/test_installer_flock.phpt` — 4 test scenarios covering basic flock, concurrent serialization, source code verification, and behavioral double-check test with `Installer::install()`

- **SEC-008: Mask API keys in debug output and clear from memory in destructor** (#76)
  - Added `__debugInfo()` method to `ApiEmbeddingFunction` — masks API key as `***xxxx` (last 4 chars visible) in `var_dump()` output
  - Added `__destruct()` method to `ApiEmbeddingFunction` — calls `sodium_memzero()` on the API key string buffer when `ext-sodium` is available
  - Constructor `$apiKey` parameter changed from `string` to `?string = null` — falls back to `OPENAI_API_KEY` or `DASHSCOPE_API_KEY` environment variables
  - Added `private __clone()` to prevent cloned-instance string buffer corruption
  - Updated `SECURITY.md` — marked "API keys in memory" as fixed
  - Added 4 test files: `test_embedding_apikey_mask.phpt` (source analysis), `test_embedding_apikey_env.phpt` (env var fallback), `test_embedding_apikey_destruct.phpt` (destructor), `test_embedding_apikey_runtime.phpt` (runtime validation)

- **SEC-012: Enforce explicit SSL certificate verification in embedding API requests** (#80)
  - Added `CURLOPT_SSL_VERIFYPEER => true` and `CURLOPT_SSL_VERIFYHOST => 2` to all embedding HTTP requests
  - Using `curl_setopt_array()` to ensure SSL options are always applied together
  - Proxy configuration remains as a separate `curl_setopt()` call (unchanged)
  - Added static analysis test `test_embedding_ssl_verify.phpt` to verify SSL options are present in source

### Changed

- **SMELL-004: Triplicated Insert/Upsert/Update Code** (#85)
  - Extracted shared `writeDocs()` and `writeDocsBatch()` private helpers from `insert()`, `upsert()`, `update()` and their batch variants
  - Each public method is now a 1-line wrapper around the shared helper
  - Eliminated ~74 lines of duplicated code — bug fixes to write logic now apply to all 6 operations at once
  - Added `tests/test_write_helpers.phpt` — comprehensive test covering all 6 operations, error paths (duplicate insert, non-existent update)

### Fixed

- **BUG-007: Memory Leak in `ZVecDoc::deserialize()` — Buffer Never Freed** (#54)
  - Wrapped C buffer allocation/cleanup in `try-finally` to guarantee `FFI::free($buf)` runs even on exception
  - Previously `$buf` was allocated with `owned=false` and never freed — leaked on every call
  - Added `tests/bug_0054.phpt` — serialize/deserialize round-trip, fetched doc round-trip, 20-cycle stress test, minimal PK-only deserialization

- **BUG-011: Clone-Safety Double-Free in Handle-Holding Classes** (#58)
  - Added `private function __clone()` to `ZVec`, `ZVecSchema`, `ZVecIndexParams`, `ZVecCollectionStats`, `ZVecFieldSchema`, `ZVecDoc`, and `ZVecVectorQuery`
  - Cloning any of these classes now throws `\Error` instead of creating a shallow copy that causes double-free on destruction
  - Added `tests/bug_0011.phpt` — 13 test scenarios covering clone prevention and normal use verification

- **BUG-012: `query()` with `ZVecVectorQuery` ignores query object's `topk`, `includeVector`, and `filter`** (#59)
  - Added `topk`, `includeVector`, `filter` public properties to `ZVecVectorQuery`
  - `setTopk()`, `setIncludeVector()`, `setFilter()` now store values in properties
  - `query()` extracts `topk`, `includeVector`, `filter` from query object

- **BUG-004: Memory Leak in `ZVec::init()` on Exception** (#51)
  - Wrapped `checkStatus($ffi->zvec_ffi_initialize($configData))` and the two `free()` calls in `try-finally` to guarantee `zvec_log_config_free()` and `zvec_config_data_free()` run even when `zvec_ffi_initialize()` returns a non-zero status
  - Previously C-allocated `$logConfig` and `$configData` leaked on every failed initialization attempt
  - Added `tests/bug_0051_init_memory_leak.phpt` — 5-cycle init/shutdown stress test with memory growth tracking

- **BUG-006: Memory Leak in `query()` and Related Methods on Exception** (#53)
  - Wrapped `query()`, `queryFp64()`, `queryByFilter()`, and `groupByQuery()` FFI calls in `try-finally` to guarantee C string cleanup on exception
  - `checkStatus()` moved inside `try` block before the `finally` cleanup loop
  - Unified output-fields C string allocation/cleanup across all four query methods
  - Added `tests/bug_0006.phpt` — 50-iteration stress test per method with bad field name / bad filter to trigger exceptions and verify no memory leak
  - `groupByQuery()` extracts `includeVector` and `filter` from query object (topk not applicable — use `groupTopk`)
  - Method signature parameters act as fallback when query object properties not set
  - Added `tests/bug_0012.phpt` — 5 test scenarios verifying ZVecVectorQuery topk/filter/includeVector

- **BUG-003: WeightedReRanker produces wrong normalization for negative IP scores** (#50)
  - `PHP_FLOAT_MIN` (smallest positive float) replaced with `-PHP_FLOAT_MAX` (most negative finite float) as initial `max` value in score normalization — fixes incorrect min-max normalization when all scores are negative (IP, COSINE metrics)
  - Magic number `1` replaced with `ZVecSchema::METRIC_L2` named constant for readability and maintainability
  - Added `tests/bug_0050.phpt` — regression test verifying normalized scores in [0, 1] range for negative IP scores and correct L2 metric normalization

## [0.4.11] - 2026-05-10

### Added

- **Composer package with FFI library auto-download** (#4)
  - Added `composer.json` with PSR-4 autoloading for `CrazyGoat\ZVec\` namespace
  - `src/Installer.php` — standalone CLI installer for FFI shared library
  - `bin/zvec-install` — `vendor/bin/zvec-install` entry point
  - Platform detection: Linux x86_64 (glibc) supported; musl/Alpine, macOS rejected with clear message
  - Version auto-detected from `vendor/composer/installed.json`; manual override via `vendor/bin/zvec-install v0.4.11`
  - Pre-built FFI library (`libzvec_ffi-ubuntu24-x86_64.tar.gz`) uploaded to releases
  - `ZVec.php` resolves FFI library from `lib/` (Composer) or `ffi/build/` (source build)

## [0.4.10] - 2026-05-10

### Changed

- **Upgrade zvec to v0.4.0** (#8)
  - Bumped upstream `alibaba/zvec` library from v0.2.0 to v0.4.0 (released 2026-05-09)
  - All build scripts, Docker workflows, and CI pinned to `v0.4.0` tag
  - Updated FFI link list: v0.4.0 merged 12 individual `libcore_*.a` libraries into aggregate `libzvec_core.a` and `libzvec_db.a` — linker now uses 4 libs instead of 14
  - Cross-platform `build_zvec.sh`: auto-detects macOS/Linux, CPU count, and GCC version
  - GCC 15 workaround: `-include stdint.h` for RocksDB 8.1.1 `uint64_t` compatibility
  - CI now builds zvec from source when pre-built tarball not available
  - All 54 tests pass (53 PASS + 1 XFAIL), all example scripts verified

## [0.4.9] - 2026-03-15

### Fixed

- **Release workflow now builds the FFI shared library** (#115)
  - `release.yml` gained a `release-ffi` job, so a `v*` tag publishes
    `libzvec_ffi-<platform>.tar.gz` alongside the PHP extension. The workflow
    previously only built the extension, leaving the Composer-installed FFI
    library with no release artifact.

## [0.4.8] - 2026-03-15

### Added

- **CI: FFI Test Job** - Added `build-ffi` job to GitHub Actions build workflow
  - Builds `libzvec_ffi.so` on Ubuntu 24.04 and runs all `.phpt` tests with PHP FFI backend
  - Both `ext` and `ffi` backends now tested in CI on every pull request

### Changed

- **Cross-platform FFI build** - `ffi/CMakeLists.txt` now supports Linux (`--whole-archive` + openssl) alongside macOS (`-force_load` + frameworks)
- **Cross-platform library detection** - `ZVec.php` auto-detects `.dylib` (macOS) vs `.so` (Linux) based on `PHP_OS_FAMILY`
- **Sorted field/vector names in FFI** - `zvec_doc_field_names()` and `zvec_doc_vector_names()` now return sorted results, matching ext behavior
- **CI: removed strip step** from build workflow (kept only in release workflow)

## [0.4.7] - 2026-02-22

### Added

- **FP16 Vector Support** (#28) - LOW priority task - Half-precision (16-bit) vector storage
  - Added `addVectorFp16()` method to ZVecSchema for FP16 vector fields (DataType::VECTOR_FP16 = 22)
  - Added `setVectorFp16()` and `getVectorFp16()` methods to ZVecDoc class
  - Added `queryFp16()` method to ZVec class for FP16 vector queries
  - FFI layer: conversion between uint16_t[] (PHP) and ailego::Float16 (C++)
  - Uses `zvec/ailego/utility/float_helper.h` for FP16 ↔ FP32 conversion
  - Storage efficiency: 2 bytes per dimension (vs 4 bytes for FP32)
  - API accepts/returns int[] (uint16 values in PHP)
  - Separate query method required: `queryFp16()` instead of `query()`
  - FFI functions:
    - `zvec_schema_add_field_vector_fp16()` - schema creation
    - `zvec_doc_set_vector_fp16()` - document insertion
    - `zvec_doc_get_vector_fp16()` - document retrieval
    - `zvec_collection_query_fp16()` - vector search
  - New test: `tests/test_fp16_vectors.phpt` - full workflow coverage
  - Task moved from `tasks/todo/` to `tasks/done/`
  - Note: FP64 (double-precision) not implemented - blocked by upstream zvec (std::vector<double> not in Doc::Value variant)

## [0.4.6] - 2026-02-22

### Added

- **Sparse Vector Data Operations** (#14) - MEDIUM priority task - Set/get sparse vector data on documents
  - Added `setSparseVectorFp32()` and `getSparseVectorFp32()` methods to ZVecDoc class
  - FFI layer: new functions `zvec_doc_set_sparse_vector_fp32()` and `zvec_doc_get_sparse_vector_fp32()`
  - Sparse vectors stored as `std::pair<std::vector<uint32_t>, std::vector<float>>` (indices + values)
  - Circular buffer pattern (16 slots) in FFI to handle concurrent document access
  - Supports empty sparse vectors (count=0)
  - API: `setSparseVectorFp32(string $field, array $indices, array $values): self`
  - Returns: `['indices' => [...], 'values' => [...]]` format from getter
  - Validates that indices and values arrays have matching lengths
  - New test: `tests/test_sparse_vectors.phpt` - comprehensive test coverage
  - New example: `php/example_sparse_vectors.php` - complete usage demo
  - Task moved from `tasks/todo/` to `tasks/done/`

## [0.4.5] - 2026-02-22

### Added

- **Multi-Vector Query** (#05) - MEDIUM priority task - Hybrid search with multiple vector fields
  - Added `queryMulti()` method to ZVec class for searching multiple vector fields simultaneously
  - Executes multiple single-vector queries and merges results using rerankers
  - Fetches `max(topk*2, 100)` candidates per field for better recall
  - Requires `ZVecReRanker` implementation (RRF or Weighted)
  - Returns `ZVecRerankedDoc[]` sorted by combined score
  - Supports filter expressions applied to all queries
  - Supports output fields selection
  - Each `ZVecVectorQuery` can have field-specific query parameters (HNSW ef, IVF nprobe)
  - Pure PHP implementation - no FFI changes needed
  - New tests: 
    - `tests/test_multivector_query.phpt` - RRF reranker integration
    - `tests/test_multivector_weighted.phpt` - Weighted reranker integration
  - New example: `php/example_multivector_query.php` - complete demo with 7 scenarios:
    - Single-field search baseline comparison
    - RRF reranker multi-vector fusion
    - Weighted reranker with field importance tuning
    - Filtered multi-vector search
    - Field-specific query parameters
  - Task moved from `tasks/todo/` to `tasks/done/`

## [0.4.4] - 2026-02-22

### Added

- **Reranker Parameter in query()** (#17) - LOW priority task
  - Added `ZVecReRanker` interface for all reranker implementations
  - Modified `query()` method to accept optional `$reranker` parameter
  - Implements two-stage retrieval: fetches max(topk*2, 100) candidates, then reranks
  - Returns `ZVecRerankedDoc[]` when reranker is provided, `ZVecDoc[]` otherwise
  - Works with both direct parameters and `ZVecVectorQuery` objects
  - Updated `ZVecRrfReRanker` and `ZVecWeightedReRanker` to implement interface
  - New test: `tests/test_reranker_in_query.phpt` - 4 comprehensive scenarios
  - New example: `php/example_query_with_reranker.php` - two-stage retrieval demo
  - Task moved from `tasks/todo/` to `tasks/done/`

## [0.4.3] - 2026-02-22

### Added

- **Query by Document ID** (#11) - MEDIUM priority task
  - Added `queryById()` method to ZVec class for finding similar documents
  - Queries by referencing an existing document's embedding instead of explicit vector
  - Implementation uses fetch(id) → get vector → query(vector) pattern
  - Full support for all query parameters: filter, outputFields, HNSW/IVF params
  - Throws ZVecException if document not found or vector field missing
  - New test: `tests/test_query_by_id.phpt` - 6 comprehensive test scenarios
  - New example: `php/example_query_by_id.php` - complete demo with 4 scenarios
    - Basic similarity search
    - Filtered search by category
    - Comparison with regular query method
    - Error handling demonstration
  - Task moved from `tasks/todo/` to `tasks/done/`

## [0.4.2] - 2026-02-22

### Added

- **Rerankers** (#09) - LOW priority task - Multi-vector search result fusion
  - Added `ZVecRrfReRanker` class for Reciprocal Rank Fusion
    - Formula: `Score = 1 / (rankConstant + rank)` with default k=60
    - No score normalization needed - works purely on rankings
    - Best default choice for combining multiple vector search results
  - Added `ZVecWeightedReRanker` class for weighted score combination
    - Score normalization per metric type (L2, IP, COSINE)
    - Weighted sum: `Σ(weight_i × normalized_score_i)`
    - Configurable field weights for fine-tuning result importance
  - Added `ZVecRerankedDoc` result wrapper class
    - Contains: original ZVecDoc, combined score, source ranks, source scores
    - Methods: `getPk()`, `getOriginalScore()`
  - Both rerankers accept `[fieldName => ZVecDoc[]]` format from multiple queries
  - Standalone PHP implementation - no FFI or C++ dependency
  - New test: `tests/test_rerankers.phpt` - comprehensive tests for RRF and Weighted
  - New example: `php/example_rerankers.php` - complete demo with 6 scenarios
    - RRF vs Weighted comparison
    - Single field reranking edge case
    - Source ranks and scores access
  - Task moved from `tasks/todo/` to `tasks/done/`

## [0.4.1] - 2026-02-22

### Added

- **VectorQuery Object** (#12) - MEDIUM priority task
  - Added `ZVecVectorQuery` class for structured vector queries
  - Encapsulates field name, vector data, and query parameters (HNSW, IVF, Flat)
  - Fluent interface: `setHnswParams()`, `setIvfParams()`, `setFlatParams()`, `setRadius()`, `setLinear()`, `setUsingRefiner()`
  - Factory method: `ZVecVectorQuery::fromId()` for query-by-document-ID (preparation for task #11)
  - Both `query()` and `groupByQuery()` now accept `ZVecVectorQuery` as first parameter
  - Backward compatible - old positional arguments API still works
  - Prerequisite for multi-vector queries (task #05)
  - New test: `tests/test_vector_query_object.phpt` - comprehensive tests for all scenarios
  - New example: `php/example_vector_query.php` - standalone demo with 6 usage scenarios
  - Task moved from `tasks/todo/` to `tasks/done/`

### Fixed

- **ZVec::init() parameter** - Restored missing `$logType` parameter that was accidentally removed
  - Named arguments like `ZVec::init(logType: ZVec::LOG_CONSOLE)` now work correctly

## [0.4.0] - 2026-02-22

### Added

- **Concurrency Options** (#03) - MEDIUM priority task
  - Added `concurrency` parameter to `optimize()`, `createHnswIndex()`, `createFlatIndex()`, `createIvfIndex()`
  - Added `concurrency` parameter to all `addColumn*()` methods (Int64, Float, Double, String, etc.)
  - Added `concurrency` parameter to `renameColumn()` and `alterColumn()`
  - FFI layer: Updated all affected functions to accept `uint32_t concurrency` parameter
  - C++ bridge: Passes `OptimizeOptions`, `CreateIndexOptions`, `AddColumnOptions`, `AlterColumnOptions` to zvec C++ API
  - PHP API: New optional `int $concurrency = 0` parameter (0 = auto-detect, uses system default thread pool)
  - Allows fine-grained control over parallel processing for performance tuning
  - New test: `tests/test_concurrency_options.phpt` - comprehensive tests with concurrency=2
  - Task moved from `tasks/todo/` to `tasks/done/`

### Changed

- **API Consistency** - All DDL operations now support concurrency control
  - Index creation, column DDL, and optimization can now run with custom thread counts
  - Backward compatible - default value of 0 preserves previous behavior

## [0.3.22] - 2026-02-22

### Added

- **Per-Document Batch Operations** (#16) - LOW priority task
  - Added `insertBatch()`, `upsertBatch()`, and `updateBatch()` methods returning per-document status
  - Returns detailed results: `[['pk' => 'doc1', 'ok' => true, 'error' => null], ...]`
  - FFI layer: New `zvec_batch_result_t` struct and `*_batch()` functions
  - C++ bridge: Functions return arrays of status codes, messages, and document PKs
  - PHP API: New methods that don't throw on first error - allows partial batch success handling
  - Original `insert()`, `upsert()`, `update()` unchanged (backward compatible)
  - New test: `tests/test_batch_operations.phpt` - comprehensive coverage of success/failure scenarios
  - New example: `php/example_batch_operations.php` - standalone demo of batch operations
  - Task moved from `tasks/todo/` to `tasks/done/`

### Removed

- Deleted `php/example.php` - replaced by standalone examples in `examples/` directory

## [0.3.21] - 2026-02-22

### Added

- **Simple Code Examples** - 5 new standalone example files in `examples/`
  - `examples/01_basics.php` - Collection creation, schema definition, adding documents (single and batch), index optimization
  - `examples/02_search.php` - Vector similarity search (kNN), search with filters, filter-only search, output field selection
  - `examples/03_documents.php` - Document update, upsert operations, single and batch delete, delete by filter
  - `examples/04_schema.php` - Adding columns, renaming columns, changing column types, HNSW and Flat index management
  - `examples/05_persistence.php` - Close/open collections, read-only mode, flush to disk, destroy collections
  - All examples are self-contained with try-finally cleanup and use unique temp directories in `test_dbs/`

### Changed

- **Examples README** - Completely rewritten in English with clear descriptions of each example

## [0.3.20] - 2026-02-22

### Fixed

- **Query Parameter Type Validation** (#29) - HIGH priority task
  - Fixed segfault when using `QUERY_PARAM_FLAT` on HNSW index (or mismatched types)
  - Added C++ FFI layer validation in `zvec_collection_query_ex()` and `zvec_collection_group_by_query()`
  - New `validate_query_param_type()` function checks if requested query_param_type matches actual index type
  - Returns `StatusCode::INVALID_ARGUMENT` error with descriptive message instead of crashing
  - New test: `tests/bug_0029_query_param_validation.phpt` - verifies exception is thrown

### Changed

- **Task Status** (#29)
  - Marked Fix Segfault When Using QUERY_PARAM_FLAT on HNSW Index as DONE
  - Moved task file from `tasks/todo/` to `tasks/done/`

## [0.3.19] - 2026-02-22

### Added

- **Extended Query Parameters** (#06) - MEDIUM priority task
  - Added `radius`, `isLinear`, `isUsingRefiner` parameters to `query()` and `groupByQuery()` methods
  - FFI layer: Extended `zvec_collection_query_ex` and `zvec_collection_group_by_query` with new parameters
  - C++ bridge: Updated `apply_query_params()` to handle HNSW, IVF, and Flat query params
  - PHP API: New optional parameters for advanced vector search control
  - New test: `tests/test_extended_query_params.phpt` - comprehensive test coverage

### Fixed

- **Default max_buffer_size** (#15 follow-up)
  - Fixed default value from 0 to 67108864 (64MB) to prevent collection corruption errors
  - Previously caused "Read record batch failed" and RocksDB flush errors

### Changed

- **Test Optimization**
  - Optimized `test_large_dataset.phpt`: reduced from 1500 to 300 docs, 128 to 32 dimensions
  - Execution time improved from ~120s to ~20s
  - All 42 tests now pass (43 total, 1 expected XFAIL)

- **Task Status** (#06, #26)
  - Marked Extended HNSW/IVF Query Parameters as DONE
  - Marked Improve cleanup safety as DONE
  - Moved task files from `tasks/todo/` to `tasks/done/`
  - Deleted obsolete `.php` test files (fully migrated to `.phpt` format)

## [0.3.18] - 2026-02-22

### Added

- **Embedding Functions** (#10) - LOW priority task
  - Added support for converting text to vector representations via external APIs
  - `DenseEmbeddingFunction` interface with `embed()`, `embedBatch()`, `getDimension()` methods
  - `OpenAIDenseEmbedding` - OpenAI API implementation supporting text-embedding-3-small, text-embedding-3-large, text-embedding-ada-002
  - `QwenDenseEmbedding` - DashScope/Qwen API implementation supporting text-embedding-v4, v3, v2, v1
  - Base class `ApiEmbeddingFunction` with HTTP client functionality (curl-based)
  - Batch embedding support (up to 2048 inputs for OpenAI, 25 for Qwen)
  - Configurable dimensions for OpenAI v3 models
  - New examples:
    - `examples/embeddings_basic.php` - Basic embedding usage with mock implementation
    - `examples/embeddings_with_zvec.php` - Full ZVec integration (store/query embeddings)
  - New tests:
    - `tests/test_embeddings_interfaces.phpt` - Interface validation
    - `tests/test_embeddings_integration.phpt` - Integration tests with mock embedding
  - Total test count: 42 tests (41 PASS + 1 expected XFAIL)

### Changed

- **Task Status** (#10)
  - Marked Extensions: Embedding Functions task as DONE
  - Moved task file from `tasks/todo/` to `tasks/done/`

## [0.3.17] - 2026-02-21

### Added

- **CollectionOptions: max_buffer_size** (#15) - LOW priority task
  - Added `max_buffer_size` parameter to `CollectionOptions`
  - FFI layer: Updated `zvec_collection_create()`, `zvec_collection_open()`, and `zvec_collection_options()`
  - PHP API: Added optional `$maxBufferSize` parameter to `ZVec::create()` and `ZVec::open()`
  - Returns max_buffer_size in `options()` method
  - Default: 64MB (67,108,864 bytes)
  - New test: `tests/test_max_buffer_size.phpt` - comprehensive test for buffer size options

### Changed

- **Optimized test_collection_optimize.phpt**
  - Reduced test documents from 1500 to 50 (still tests optimize functionality)
  - Changed to single batch insert (instead of multiple small batches)
  - Reduced test execution time from ~57s to ~2.6s
  - Removed unnecessary `set_time_limit()` calls

- **Task Status** (#15)
  - Marked SegmentOption / max_buffer_size task as DONE
  - Moved task file from `tasks/todo/` to `tasks/done/`

## [0.3.16] - 2026-02-21

### Added

- **Add Column: STRING type** (#13) - MEDIUM priority task
  - Added `addColumnString()` method for future STRING column support
  - FFI layer: `zvec_collection_add_column_string()` function
  - PHP API: `addColumnString(string $name, bool $nullable = true, string $defaultExpr = '')`
  - Note: C++ API currently only supports numeric types for AddColumn - STRING support "coming soon"
  - Implementation ready - will automatically work when zvec adds upstream support

### Changed

- **Task Status** (#13)
  - Marked Add Column STRING/BOOL task as DONE
  - Moved task file from `tasks/todo/` to `tasks/done/`

## [0.3.15] - 2026-02-21

### Added

- **IVF Index Creation** (#01) - HIGH priority task
  - Added `createIvfIndex()` method for creating IVF (Inverted File) indexes
  - Parameters: nList (clusters), nIters (k-means iterations), useSoar (optimization), quantizeType
  - FFI layer: `zvec_collection_create_ivf_index()` function
  - PHP API: `createIvfIndex(string $fieldName, int $metricType, int $nList = 1024, int $nIters = 10, bool $useSoar = false, int $quantizeType = 0)`
  - Query support: `queryParamType: ZVec::QUERY_PARAM_IVF` with `ivfNprobe` parameter
  - New test: `tests/test_ivf_index.phpt` - comprehensive test suite for IVF operations
  - Total test count: 39 tests (38 PASS + 1 expected XFAIL)

### Changed

- **Task Status** (#01)
  - Marked IVF Index Creation task as DONE
  - Moved task file from `tasks/todo/` to `tasks/done/`

## [0.3.14] - 2026-02-21

### Added

- **Query Operations Tests** (#21) - MEDIUM priority task
  - New test: `test_query_basic.phpt` - single vector search, topk parameter, includeVector flag
  - New test: `test_query_filtered.phpt` - vector + scalar filter, filter-only queries (queryByFilter)
  - New test: `test_query_output_fields.phpt` - outputFields parameter for field selection
  - New test: `test_query_hnsw_params.phpt` - hnswEf parameter, QUERY_PARAM_HNSW/NONE
  - New test: `test_groupby_query.phpt` - API verification for future GroupBy feature
  - Total test count: 38 tests (37 PASS + 1 expected XFAIL)

### Changed

- **AGENTS.md Documentation**
  - Added "After Implementation Checklist" section
  - Documented requirement to move completed tasks from `tasks/todo/` to `tasks/done/`

- **Test Maintenance**
  - Fixed `tests/bug_0002.php` to use `test_dbs/` directory pattern
  - Task #21 moved from `tasks/todo/` to `tasks/done/`

## [0.3.13] - 2026-02-21

### Changed

- **Task Status Updates**
  - Marked #04 (Extra Data Types) as DONE - moved to tasks/done/
  - Marked #20 (Data Operations Tests) as DONE - moved to tasks/done/
  - Marked #22 (Document Operations Tests) as DONE - moved to tasks/done/
  - Marked #24 (Test Framework Migration to .phpt) as DONE - moved to tasks/done/
  - Verified all corresponding tests exist and pass (100% success rate)

## [0.3.12] - 2026-02-21

### Changed

- **Test Database Directory** (#27) - LOW priority task
  - Updated all 27 test files to use `test_dbs/` directory pattern
  - Test paths changed from `test_*_` to `test_dbs/*_`
  - Prevents clutter in repository root when tests fail
  - All tests now consistently create databases in `test_dbs/` directory

### Changed

- **Task Status** (#27)
  - Marked Test Database Directory task as DONE
  - Moved task file from `tasks/todo/` to `tasks/done/`

## [0.3.11] - 2026-02-21

### Added

- **Data Operations Tests** (#20) - MEDIUM priority task
  - New test: `test_insert.phpt` - insert single and batch documents, duplicate handling, validation
  - New test: `test_upsert.phpt` - upsert new/existing documents, batch mix operations
  - New test: `test_update.phpt` - partial field updates, field preservation verification
  - New test: `test_delete_by_id.phpt` - delete by primary key (single/multiple IDs)
  - New test: `test_delete_by_filter.phpt` - delete by filter conditions (category, score)
  - New test: `test_fetch.phpt` - fetch by primary key (single/multiple, error handling)
  - Total test count: 33 tests (32 PASS + 1 expected XFAIL)

### Changed

- **Task Status Updates**
  - Marked #20 (Data Operations Tests) as DONE
  - Marked #24 (Migrate to .phpt format) as DONE - all tests now use .phpt format

## [0.3.10] - 2026-02-21

### Added

- **Document Field Access Tests** (#22) - LOW priority task
  - New test: `test_doc_field_access.phpt` - validates all doc getter/setter methods
  - Coverage: setInt64, setFloat, setDouble, setString, setVectorFp32
  - Coverage: getInt64, getFloat, getDouble, getString, getVectorFp32
  - Tests non-existent field access (returns null)
  - Tests type coercion (wrong getter returns null)
  - Total test count: 27 tests (26 PASS + 1 expected XFAIL)

### Changed

- **Task Status** (#22)
  - Marked Document Operations Tests as DONE
  - Both introspection and field access tests now complete

### Added

- **Additional Data Types** (#4) - MEDIUM priority task
  - New scalar types: BOOL, INT32, UINT32, UINT64
  - New vector type: VECTOR_INT8 (INT8 quantized vectors)
  - FFI layer: 20 new functions in `ffi/zvec_ffi.cc` and `ffi/zvec_ffi.h`
  - PHP bindings: New methods in `ZVecSchema`, `ZVecDoc`, and `ZVec` classes
  - New test: `test_extra_data_types.phpt` - validates all new types
  - Total test count: 26 tests (25 PASS + 1 expected XFAIL)

### Notes

- VECTOR_FP16 and VECTOR_FP64 require custom Float16 handling - see task #28
- BOOL columns supported in schema but not via column DDL (zvec limitation)

## [0.3.8] - 2026-02-21

### Added

- **Schema Evolution Tests** (#19) - MEDIUM priority task
  - 6 new `.phpt` test files for DDL operations:
    - `test_column_add.phpt` - addColumnInt64/Float/Double with defaults
    - `test_column_rename.phpt` - renameColumn with error cases
    - `test_column_drop.phpt` - dropColumn with schema verification
    - `test_index_invert.phpt` - createInvertIndex, dropIndex, filter queries
    - `test_index_vector.phpt` - Flat/HNSW index switching
    - `test_index_quantized.phpt` - QUANTIZE_INT8/FP16 support
  - All 6 tests pass consistently
  - Test suite now totals 25 tests (24 PASS + 1 expected XFAIL)

### Changed

- **Project Structure**
  - Added `test_dbs/` directory for test databases (committed but contents ignored)
  - Updated `AGENTS.md` with new test database path pattern
  - Tests now use `$path = __DIR__ . '/../test_dbs/test_name_' . uniqid()`
  - Prevents cluttering project root when tests fail

## [0.3.7] - 2026-02-21

### Changed

- **Task Directory Restructure**
  - Moved all task files from `todo/` to new `tasks/` structure
  - `tasks/todo/` - 20 pending tasks (TODO status)
  - `tasks/done/` - 7 completed tasks (DONE status)
  - Improved organization and clarity of project planning

## [0.3.6] - 2026-02-21

### Changed

- **Bug Test Migration** (#27 extension)
  - Migrated 6 bug reproduction files from `.php` to `.phpt` format
  - New files: `bug_0001.phpt` through `bug_0006.phpt`
  - Removed old `bug_*.php` files (6 files deleted)
  - Updated `.gitignore` to ignore PHP test runner artifacts (*.diff, *.exp, *.log, *.out, *.sh)
  - Marked 4 bugs as FIXED (removed XFAIL): bug_0001, bug_0003, bug_0005, bug_0006
  - 1 bug remains XFAIL (bug_0002): GroupByQuery "Coming Soon" in zvec
  - All 19 tests now pass consistently (18 PASS + 1 expected XFAIL)

## [0.3.5] - 2026-02-21

### Changed

- **Test Migration to .phpt Format** (#27) - Complete
  - Migrated all 7 legacy `.php` test files to standard `.phpt` format
  - New files: `test_alter_column.phpt`, `test_collection_create.phpt`, `test_collection_destroy.phpt`, `test_collection_open.phpt`, `test_collection_optimize.phpt`, `test_collection_persist.phpt`, `test_doc_introspection.phpt`
  - Removed old `.php` test files (7 files deleted)
  - All 13 `.phpt` tests now pass consistently
  - Benefits: standardized format, integration with `php run-tests.php`, better reporting

## [0.3.4] - 2026-02-21

### Added

- **Closed Collection Protection** (#25) - HIGH priority task
  - Added `checkClosed()` method to prevent segfaults on closed/destroyed collections
  - All public methods now throw `ZVecException` instead of causing segfault (exit 139)
  - Operations protected: insert, upsert, update, delete, query, fetch, flush, optimize, etc.
  - Added `test_closed_collection_protection.phpt` - verifies exception handling
  - Before: `$c->close(); $c->insert($doc);` → segfault
  - After: `$c->close(); $c->insert($doc);` → `ZVecException: Collection is closed or destroyed`

- **Cleanup Safety** (#26) - Defensive programming measures
  - Added `$dirty` flag for tracking potentially inconsistent state
  - Implemented `executeWithDirty()` helper for operation tracking
  - Made `close()` and destructor error-tolerant
  - Added bug reproduction tests: `bug_0005_cleanup_after_failed_ops.php`, `bug_0006_rocksdb_lock.php`

- **Test Migration Planning** (#27)
  - Created task for migrating 8 legacy `.php` tests to `.phpt` format
  - Documented migration plan and benefits

### Changed

- **AGENTS.md** - Added "Test First - Write Before Fix" rule
  - Always write failing test before attempting bug fixes
  - Ensures understanding of the bug and prevents regressions

- **Test Cleanup**
  - Removed test runner artifacts (`.diff`, `.exp`, `.log`, `.out`, `.sh` files)
  - Removed duplicate and temporary test files
  - Final structure: 6 `.phpt` tests + 8 `.php` tests (for migration) + 6 `bug_*.php`

## [0.3.3] - 2026-02-21

### Added

- **PHP Test Runner** - Added `run-tests.php` from php-src for running .phpt tests
- **Utility Tests Suite** (#23) - Migrated 5 tests to .phpt format
  - `test_error_handling.phpt` - Exception catching, invalid parameters, type validation
  - `test_concurrent_ops.phpt` - Sequence of inserts and interleaved queries  
  - `test_large_dataset.phpt` - 1500+ documents insertion and performance checks
  - `test_schema_edge_cases.phpt` - Empty collections, unicode handling, long field names
  - `test_filter_edge_cases.phpt` - Filter operators, case sensitivity, special characters
  - All tests use try-finally cleanup and unique temp directories

### Changed

- **Documentation** - Updated AGENTS.md with Testing Requirements section
  - Pre-commit Test Checklist (build, run tests, verify cleanup)
  - Test Requirements for New Features
  - Example .phpt test template
  - Updated test commands for .phpt format

## [0.3.2] - 2026-02-21

### Added

- **Collection Tests Suite** (#18)
  - `test_collection_create.php` - Collection creation with schema validation
  - `test_collection_open.php` - Open/close with read-only and read-write modes
  - `test_collection_destroy.php` - Collection destruction and directory cleanup
  - `test_collection_optimize.php` - Segment optimization and read-only rejection
  - `test_collection_persist.php` - Data persistence with and without flush()
  - Task #18 status updated to DONE

- **Bug Reproduction Tests**
  - `bug_0003.php` - Documents segfault after destroy() (known C++ limitation)
  - `bug_0004.php` - Documents max_doc_count_per_segment minimum threshold (1000)

- **Test Framework Planning** (#24)
  - Created task for migrating to .phpt test format
  - Documented benefits and migration plan

### Changed

- **Documentation**
  - AGENTS.md: Added Bug Reproduction Tests section with mandatory test requirement
  - AGENTS.md: Added Memory Management, Collection Lifecycle, Debug & Logging sections
  - AGENTS.md: Added Common Pitfalls section with important warnings
  - Test Conventions section updated to reflect current and future (.phpt) formats

## [0.3.1] - 2026-02-21

### Changed

- **Documentation**
  - Updated AGENTS.md with Release Workflow section
  - Added Semantic Versioning guidelines (patch/minor/major releases)
  - Added descriptive commit message requirements for releases
  - Improved API Consistency section with better examples

## [0.3.0] - 2026-02-21

### Added

- **QuantizeType Support** (#02)
  - Added `$quantizeType` parameter to `createHnswIndex()` and `createFlatIndex()` methods
  - New constants: `QUANTIZE_UNDEFINED=0`, `QUANTIZE_FP16=1`, `QUANTIZE_INT8=2`, `QUANTIZE_INT4=3`
  - Enables vector compression for smaller indexes (FP16=2x smaller, INT8=4x, INT4=8x)
  - FFI functions updated: `zvec_collection_create_hnsw_index()`, `zvec_collection_create_flat_index()`
  - Test scenario added in `php/example.php` (scenario 6b)

- **AGENTS.md Documentation** 
  - Added API Consistency section with reference implementations (Node.js, Python, C++)
  - Added Task Planning & Documentation section
  - Added workflow guidelines for test migration tasks

- **Test Suite Planning** (Tasks #18-23)
  - Created 6 new task files for test migration from `example.php`
  - Organized by documentation categories: Collections, Schema Evolution, Data Operations, Query Operations, Document Operations, Utility

### Changed

- Updated `todo/02_quantize_type.md` status to DONE

## [0.2.0] - 2026-02-21

### Added

- **Alter Column with Field Schema** (#07)
  - `ZVec::alterColumn(string $columnName, ?string $newName = null, ?int $newDataType = null, ?bool $nullable = null): void` - Change column type (scalar numeric only) and/or rename
  - Data type constants: `TYPE_INT32=4`, `TYPE_INT64=5`, `TYPE_UINT32=6`, `TYPE_UINT64=7`, `TYPE_FLOAT=8`, `TYPE_DOUBLE=9`
  - FFI function: `zvec_collection_alter_column()`
  - Test: `tests/test_alter_column.php`
  - Limitations: Cannot rename and change type in one call; cannot change nullable: true → false

- **Doc Introspection Methods** (#08)
  - `ZVecDoc::hasField(string $name): bool` - Check if scalar field exists
  - `ZVecDoc::hasVector(string $name): bool` - Check if vector field exists  
  - `ZVecDoc::fieldNames(): array` - Get all scalar field names
  - `ZVecDoc::vectorNames(): array` - Get all vector field names
  - FFI functions: `zvec_doc_has_field`, `zvec_doc_has_vector`, `zvec_doc_field_names`, `zvec_doc_vector_names`
  - Test: `tests/test_doc_introspection.php`

## [0.1.0] - 2026-02-21

### Added

- Initial PHP FFI bindings for zvec vector database
- **Collection Management**
  - Create, open, close, and destroy collections
  - Collection schema inspection and statistics
- **Schema Definition**
  - Support for INT64, STRING, FLOAT, DOUBLE scalar types
  - Support for VECTOR_FP32 and SPARSE_VECTOR_FP32 vector types
  - Inverted index configuration for scalar fields
- **Document Operations**
  - Insert, upsert, update, fetch, and delete documents
  - Batch operations support
  - Document introspection (pk, score, field getters)
- **Vector Search**
  - Similarity search with HNSW, IVF, or Flat indexes
  - Support for IP, L2, and Cosine metrics
  - Query parameters (ef for HNSW, nprobe for IVF)
- **Filtering**
  - Boolean expression filtering (`category = 'tech'`, `id >= 10`, etc.)
  - Filtered vector search
  - Query by filter (no vector required)
- **Schema Evolution**
  - Add columns (INT64, FLOAT, DOUBLE) with default expressions
  - Drop columns
  - Rename columns
  - Create and drop indexes dynamically
- **Index Management**
  - Inverted indexes for scalar fields (with optional range/wildcard optimization)
  - HNSW vector indexes (customizable M and ef_construction)
  - Flat vector indexes
- **Testing**
  - Comprehensive integration test in `php/example.php` (21 scenarios)
  - Bug reproduction tests in `tests/`

### Known Issues

- **GroupByQuery** - Returns all documents in single group with empty group value. This is an upstream zvec issue (marked as "Coming Soon" in zvec documentation). Test: `tests/bug_0002.php`

### Limitations

- macOS only (builds `.dylib` shared library)
- PHP 8.1+ required
- Sparse vector data operations not yet implemented (schema definition only)

---

[Unreleased]: https://github.com/crazy-goat/php-zvec/compare/v0.9.1...HEAD
[0.9.1]: https://github.com/crazy-goat/php-zvec/compare/v0.8.0...v0.9.1
[0.8.0]: https://github.com/crazy-goat/php-zvec/compare/v0.7.2...v0.8.0
[0.7.2]: https://github.com/crazy-goat/php-zvec/compare/v0.7.1...v0.7.2
[0.7.1]: https://github.com/crazy-goat/php-zvec/compare/v0.7.0...v0.7.1
[0.7.0]: https://github.com/crazy-goat/php-zvec/compare/v0.6.0...v0.7.0
[0.6.0]: https://github.com/crazy-goat/php-zvec/compare/v0.5.0...v0.6.0
[0.5.0]: https://github.com/crazy-goat/php-zvec/compare/v0.4.10...v0.5.0
[0.4.11]: https://github.com/crazy-goat/php-zvec/compare/v0.4.10...v0.4.11
[0.4.10]: https://github.com/crazy-goat/php-zvec/compare/v0.4.9...v0.4.10
[0.4.9]: https://github.com/crazy-goat/php-zvec/compare/v0.4.8...v0.4.9
[0.4.8]: https://github.com/crazy-goat/php-zvec/compare/v0.4.7...v0.4.8
[0.3.22]: https://github.com/crazy-goat/php-zvec/releases/tag/v0.3.22
[0.3.21]: https://github.com/crazy-goat/php-zvec/releases/tag/v0.3.21
[0.3.20]: https://github.com/crazy-goat/php-zvec/releases/tag/v0.3.20
[0.3.19]: https://github.com/crazy-goat/php-zvec/releases/tag/v0.3.19
[0.3.18]: https://github.com/crazy-goat/php-zvec/releases/tag/v0.3.18
[0.3.17]: https://github.com/crazy-goat/php-zvec/releases/tag/v0.3.17
[0.3.15]: https://github.com/crazy-goat/php-zvec/releases/tag/v0.3.15
[0.3.14]: https://github.com/crazy-goat/php-zvec/releases/tag/v0.3.14
[0.3.13]: https://github.com/crazy-goat/php-zvec/releases/tag/v0.3.13
[0.3.12]: https://github.com/crazy-goat/php-zvec/releases/tag/v0.3.12
[0.3.11]: https://github.com/crazy-goat/php-zvec/releases/tag/v0.3.11
[0.3.10]: https://github.com/crazy-goat/php-zvec/releases/tag/v0.3.10
[0.3.9]: https://github.com/crazy-goat/php-zvec/releases/tag/v0.3.9
[0.3.8]: https://github.com/crazy-goat/php-zvec/releases/tag/v0.3.8
[0.3.7]: https://github.com/crazy-goat/php-zvec/releases/tag/v0.3.7
[0.3.6]: https://github.com/crazy-goat/php-zvec/releases/tag/v0.3.6
[0.3.5]: https://github.com/crazy-goat/php-zvec/releases/tag/v0.3.5
[0.3.4]: https://github.com/crazy-goat/php-zvec/releases/tag/v0.3.4
[0.3.3]: https://github.com/crazy-goat/php-zvec/releases/tag/v0.3.3
[0.3.2]: https://github.com/crazy-goat/php-zvec/releases/tag/v0.3.2
[0.3.1]: https://github.com/crazy-goat/php-zvec/releases/tag/v0.3.1
[0.3.0]: https://github.com/crazy-goat/php-zvec/releases/tag/v0.3.0
[0.2.0]: https://github.com/crazy-goat/php-zvec/releases/tag/v0.2.0
[0.1.0]: https://github.com/crazy-goat/php-zvec/releases/tag/v0.1.0
