# FAQ — Recurring Pitfalls & Solutions

Knowledge base maintained by `coder`/`review` subagents. Read before
starting a task, append after finishing. See `README.md` for rules.

---

### Run tests with `-n -d extension=ffi.so`

**Problem:** a legacy pre-installed `zvec` PHP extension (v0.4.10) in
`php.ini` makes `src/ZVec.php` return early by design (#278). The FFI
implementation does not load. PHP still early-binds `CrazyGoat\ZVec\ZVec`,
but that class has no loaded FFI implementation and must not be used. Other
namespaced FFI classes, global aliases, and FFI-only classes like
`ZVecIndexParams` never load, so tests fail en masse.

**Solution:** run the suite as `php run-tests.php -n -d extension=ffi.so
tests/`. `-n` disables the legacy extension, and `-d extension=ffi.so` keeps
FFI available where it comes from a conf.d ini. If your PHP compiles in FFI,
use `php run-tests.php -n tests/`. With the legacy extension loaded,
`require_once 'src/ZVec.php'` is a documented no-op; disable the extension to
use FFI mode.

**Reference:** issues #188, #278.

---

### `run-tests.php` deletes legacy `tests/*.php` files

**Problem:** `run-tests.php` derives the executable path from the `.phpt`
basename and unlinks it unconditionally — legacy tracked
`tests/<name>.php` files sharing a basename with a `.phpt` file get
deleted.

**Solution:** back them up first, or restore with
`git checkout -- tests/` after the run. Note the restore also reverts
local edits — keep fixes re-applied.

**Reference:** issue #187.

---

### Always call `optimize()` before performance testing

**Problem:** after inserting docs, `index_completeness: 0` — queries work
but fall back to brute-force scan.

**Solution:** call `optimize()` before performance tests.

---

### Free C strings and follow status checks

**Problem:** memory leaks in FFI bindings.

**Solution:** always convert with `FFI::string($ptr)` and `FFI::free($ptr)`;
never store `FFI\CData` in long-lived variables; check status after every
FFI call via `self::checkStatus()`.

---

### `destroy()` invalidates the handle

**Problem:** after `destroy()` any method call segfaults.

**Solution:** only `close()` if the collection may be reopened; never use
an object after `destroy()`.

---

### queryVector() enforces query-param/index-type match

**Problem:** `queryVector()` rejects a query when the params' index type
(`HnswQueryParams`, `VamanaQueryParams`, ...) differs from the field's index
type (validation in `zvec/src/db/index/common/query.cc`).
`setVamanaParams()`/`setHnswRabitqParams()` used to call
`zvec_vector_query_set_hnsw_ef` (HnswQueryParams), so queryVector() on
Vamana/RaBitQ indexes always failed with INVALID_ARGUMENT.

**Solution:** dedicated FFI setters create the matching params class:
`zvec_vector_query_set_vamana_ef_search` → `VamanaQueryParams`,
`zvec_vector_query_set_hnsw_rabitq_ef` → `HnswRabitqQueryParams`.
The legacy `query()` path was never affected (it rebuilds params per
`queryParamType`).

**Reference:** issue #193.

---

### PHP forbids parameters after a variadic — capture named args instead

**Problem:** adding an option to a variadic API as
`fetch(...$args, ?bool $includeVector = true)` is a parse error
("Only the last parameter can be variadic"), and under
`array|string ...$args` a bool named arg is silently string-coerced
(`includeVector: false` → `""`) before it reaches the method body in
weak-mode callers; `strict_types=1` callers get a `TypeError` instead.

**Solution:** widen the variadic (`array|string|bool ...$args`), extract
the named key (`$args['includeVector'] ?? true`), `unset()` it **before**
any arg-count validation, then validate with `is_bool()`.

**Reference:** issue #192.

---

### Call `close()`/`destroy()` before deleting or moving the collection directory

**Problem:** if the collection directory is removed or moved while the
collection handle is still open (e.g. `rm -rf` only in test `finally`),
RocksDB flushes at process shutdown fail and spew ~10 lines of console
ERROR output (rocksdb_context.cc, inverted_indexer.cc, id_map.cc) —
failing `.phpt` output comparison.

**Solution:** call `$c->close()` (or `destroy()`) inside the test `try`
block, before the `finally` cleanup removes the directory. See
[README Collection Lifecycle](../../README.md#collection-lifecycle).

**Reference:** issue #192 (new test initially failed on shutdown noise), #207.

---

### Radius query poisons later queries on the same thread (Flat/IVF) — fixed in zvec v0.9.0

**Problem (older SDKs):** one `setRadius(>0)` query made every later
radius-less query on the same thread (refiner, plain, any field with the
same index type, even other collections) return only the radius-filtered
subset — silently. Upstream cached the threshold on a `thread_local`
context shared per index type and its Flat/IVF `reset()` was a no-op.

**Solution:** zvec v0.9.0 no longer leaks the threshold; this is pinned by
`tests/test_radius_threshold_leak.phpt` and `tests/test_sparse_query_vector.phpt`.
`$c->resetRadiusThreshold($field, $queryVector)` remains as a harmless
compatibility helper for older libraries: it runs a throwaway topk-1 query
with `radius = FLT_MAX` (`ZVec::RADIUS_THRESHOLD_RESET`), which overwrites
any stale threshold.

**Reference:** issue #200, `tests/test_radius_threshold_leak.phpt`.
