# Decisions — Important Choices & Rationale

Knowledge base maintained by `coder`/`review` subagents. Read before
starting a task, append after finishing. See `README.md` for rules.

---

### Enum values must match Node.js / Python SDKs

**Decision:** PHP constants use identical values to the official SDKs
(e.g. `QUANTIZE_INT8 = 2`, `METRIC_IP`, `TYPE_FLOAT = 8`).

**Rationale:** keeps the PHP API compatible across languages; the Node.js
API, Python SDK and C++ headers are the reference implementations.

---

### PHP 8.1+ with full type declarations

**Decision:** all properties, parameters and return types are fully typed;
union types (`FFI\CData|string`) and PHPDoc only where PHP's type system
is insufficient (array generics).

**Rationale:** safety and self-documenting code; no redundant PHPDoc.

---

### FFI declarations inline in `FFI::cdef()`

**Decision:** inline C declarations in `FFI::cdef()` — never load the `.h`
file at runtime.

**Rationale:** no runtime dependency on header paths.

---

### Global classes via Composer classmap

**Decision:** global classes (`ZVec`, `ZVecSchema`, `ZVecDoc`, ...) are
loaded via Composer classmap autoloading; `src/ZVec.php` is a barrel file
for backward compatibility with `require_once`.

---

### Alter column: scalar numeric types only, nullable never turns off

**Decision:** `alterColumn()` supports renaming and type change for scalar
numeric types only; `nullable: true → false` is not supported; rename and
type change cannot be combined in one call.

**Rationale:** limitation of the underlying C++ layer — verify in
`zvec/src/include/zvec/db/` before extending.

---

### fetch(): `includeVector` is a named argument captured from the variadic

**Decision:** `fetch(array|string|bool ...$args)` — `includeVector:` is
read from the variadic as a named argument (default `true`), not declared
as a positional parameter. Positional bools are rejected with
`ZVecException`. Additionally, fetch mirrors upstream
`normalize_nullable_fields_for_fetch` (c_api.cc): absent **nullable**
fields are returned as present-with-null after fetch (`hasField()` true,
`isFieldNull()` true); non-nullable absent fields stay absent.

**Rationale:** PHP grammar forbids parameters after a variadic, and the
declared variadic type must include `bool` or named bools are coerced to
strings in weak-mode callers (`TypeError` under `strict_types=1`). The
normalization matches the upstream C API byte-for-byte
(zvec/src/binding/c/c_api.cc:7024-7050) — one nullable-absent field
round-trips differently than before issue #192 (was: absent; now:
present-null). Note: the Python SDK (pybind `Fetch`) does **not** apply
this normalization — PHP intentionally follows the C API here.

**Reference:** issue #192.

---

### fetch(): scalar PKs may precede the outputFields array

**Decision:** `fetch('pk1', ['name'])` and `fetch('pk1', 'pk2', ['name'])`
are accepted and mean `fetch(['pk1'], ['name'])` / `fetch(['pk1', 'pk2'], ['name'])`.
A positional array can never be a PK, so a single trailing array is
unambiguously outputFields. More than one array, a non-final array, or a
positional array together with named `outputFields:` throw `ZVecException`
with the supported forms.

**Reference:** issue #206.

---

### resetRadiusThreshold(): caller-driven purge instead of automatic mitigation

**Decision:** issue #200 (radius threshold leak) is mitigated with an
explicit `ZVecCollection::resetRadiusThreshold(string $fieldName, array
$vector)` + `ZVec::RADIUS_THRESHOLD_RESET` (3.4028235e38) constant, not by
transparently fixing every radius-less query in the bindings.

**Rationale:** the leak lives in the upstream zvec core (thread-local
context, no-op Flat/IVF reset); hiding it in `queryVector()` would need
per-call purge queries (cost) and could change result semantics. The
explicit call documents the upstream bug at the API surface, costs one
topk-1 query. Empirically verified against the built library for L2, IVF,
COSINE, MIPSL2 and IP (incl. negative-similarity docs): the purge restores
unfiltered results on every metric; it is a no-op only when no doc's
similarity is below `-radius`. For IP, radius filters docs with similarity
< `-radius` (sign-flip denormalization: engine converts radius to internal
distance, `set_threshold()` denormalizes it back — `index_context.h:235-
241`), so with opposite vectors the leak occurs there too.
`RADIUS_THRESHOLD_RESET` survives every metric's denormalization (sign
flip → -FLT_MAX, cosine `-= 1` → FLT_MAX in float32) and mirrors
`reset_threshold()` (FLT_MAX), which is unreachable from the C API.

**Reference:** issue #200.

**Update (zvec v0.9.0):** upstream fixed the leak; the helper remains a
harmless compatibility no-op, and `tests/test_radius_threshold_leak.phpt`
pins the unfiltered result after a radius query.

---

### php-ext is frozen legacy support

**Decision:** `php-ext/` stays as frozen legacy support. Keep the existing global
classes building and usable on PHP 8.4 and PHP 8.6. Do not promise FFI parity and do
not add new extension classes. The `src/ZVec.php` guard stays a documented no-op;
FFI-only classes such as `ZVecIndexParams` stay unavailable when the extension is
loaded. Known gaps, including silent schema status handling in
`php-ext/zvec_schema.cc`, remain documented limitations. FFI mode is the recommended
path.

**Rationale:** the maintainer decision on issue #277. Port and probe work is tracked
by issue #279.

**Reference:** issues #277, #278, #279.

---

### Legacy extension guard: keep the documented no-op

**Decision:** option 1 from issue #278. When the legacy `zvec` extension is
loaded, `src/ZVec.php` and its 18 guarded sibling `src/` files keep the early
return `if (extension_loaded('zvec')) { return; }`. The FFI implementation does
not load in that mode: the barrel returns before its `require_once` calls, the
global alias block at the bottom of `src/ZVec.php` does not run, and FFI-only
classes such as `ZVecIndexParams` stay unavailable. PHP still early-binds the
top-level `CrazyGoat\ZVec\ZVec` class declaration from `src/ZVec.php`, but it
has no loaded FFI implementation and must not be used. Existing global-class
code keeps working. `src/Installer.php` has no guard: it stays namespaced
(`CrazyGoat\ZVec\Installer`) without a global alias because it does not
collide with extension globals, and it remains loadable in legacy mode.

**Rationale:** maintainer decision on 2026-12-19. Failing loudly would break
existing extension users. Dual-loading would require every sibling file to stop
returning and the alias block to skip colliding globals. README, MIGRATION and
AGENTS document both modes; `.github/scripts/probe-extension.sh` and the
`test_legacy_extension_guard*` tests cover the extension loaded and absent.

**Reference:** issue #278.

---

### Vamana two-pass build: follow the zvec default

**Decision:** `ZVecIndexParams::forVamana()` and the adapter use `true` for
`twoPassBuild`, like zvec since v0.8.0. Pass `twoPassBuild: false` for the older,
faster build. The 0.7 branch keeps `false`, the default of zvec 0.7.

**Rationale:** the same parameters should build the same graph in PHP and in the
official SDKs. The change comes with a new minor version, only makes builds
slower, and does not touch existing indexes until they are rebuilt.

**Reference:** issue #370.
