# FFI bridge: PHP to upstream zvec

This page documents the contract between the PHP classes in `src/`, the
C++ adapter in `ffi/zvec_ffi.cc`, and the upstream zvec C++ library.
Group contracts in `ffi/zvec_ffi.h` cover initialization, the config
API, collection lifecycle and inspectors, the doc getters, the buffer
getters, serialization, and the batch/query result free functions;
other functions are documented there by group or by name only. Build
commands live in `AGENTS.md` and are not repeated here.

## Layers

| Layer | Files | Role |
|---|---|---|
| PHP API | `src/ZVec.php`, `src/ZVecDoc.php`, `src/ZVecSchema.php`, ... | Public classes. One lazy singleton `FFI` instance (`ZVec::ffi()`). |
| Declarations | `ffi/zvec_ffi_php.h` (runtime copy), `ffi/zvec_ffi.h` (canonical, for the C++ build) | Same declaration set (order may differ; the PHP copy omits the canonical-only IO-backend macros). Keep the two headers in sync. `bin/lint.sh` runs `.github/scripts/check-ffi-headers.php`, which compares the full normalized declaration signatures, including multiplicity, and runs its own `--self-test` cases. |
| Adapter | `ffi/zvec_ffi.cc` (`libzvec_ffi`) | C-callable wrappers. Convert `zvec_status_t`, copy values in and out, hold upstream objects behind opaque handles. |
| Upstream | `sdk/include/zvec/db/*.h` and `sdk/include/zvec/ailego/**` (`libzvec`) | The zvec C++ API. The adapter calls it directly; it does not use upstream's own C API (`sdk/include/zvec/c_api.h`). |

## Runtime loading

`ZVec::ffi()` (in `src/ZVec.php`) runs once per process:

1. It takes the first existing adapter library, in this order:
   `lib/libzvec_ffi.{so,dylib}` (Composer install), then
   `ffi/build/libzvec_ffi.{so,dylib}` (local build).
2. It reads `ffi/zvec_ffi_php.h`, strips `#` lines and all comments, and
   passes the declarations plus the library path to `FFI::cdef()`.
   Comments in that header therefore never reach FFI; put contract
   text in `ffi/zvec_ffi.h`.
3. `libzvec` must sit next to `libzvec_ffi`: the adapter finds it
   through rpath `$ORIGIN` on Linux and `@loader_path` on macOS (see
   `ffi/CMakeLists.txt`). The jieba dictionary is embedded in zvec v0.9.0.

A missing library or header raises `ZVecException` before any FFI call.

## Lifecycle

1. `ZVec::init()` builds opaque config handles and calls
   `zvec_ffi_initialize()` before any other operation. The adapter has
   no once-guard: every call is forwarded to upstream
   `GlobalConfig::initialize()`, which can run only once per process:
   a repeat `init()` reports success upstream but does not reapply
   config (the first config stays in effect).
2. `ZVec::create()` / `ZVec::open()` return a `ZVec` object that owns
   the collection handle.
3. PHP `close()` calls `zvec_collection_close()` (flushes, releases
   files and the lock), then `zvec_collection_free()` — except on
   code 5 (`FAILED_PRECONDITION`, iterators open), when it throws and
   the collection stays open. `zvec_collection_free()` alone only
   erases the registry entry; it does not call `Collection::close()`.
   `destroy()` deletes the on-disk data instead. Clear your copy of
   the handle after the first free or destroy and never reuse a
   stale handle value: after address reuse, a repeat free could
   erase a new live collection's registry entry, and a repeat
   destroy could delete that collection itself (destroy acts before
   any registry lookup). The `ZVec`
   destructor closes the collection and never throws — except that
   on code 5 it catches the `close()` throw, erases the registry
   entry and marks the object closed without upstream
   `Collection::close()`; an open iterator then keeps the C++
   object and its lock alive until the iterator ends. Remove, move or
   delete the collection directory only after `close()` or `destroy()`
   returns: with the handle still open, the RocksDB flush at process
   shutdown fails and logs console ERROR lines.
4. `ZVec::shutdown()` calls `zvec_ffi_shutdown()`, which only clears
   the adapter initialized flag. A later `init()` sets the flag again
   on success but cannot reapply a new upstream config.

## Ownership

| Handle / value | Created by | Released by | Rule |
|---|---|---|---|
| Collection | `zvec_collection_create/open` | `zvec_collection_free` (erases the registry entry only), or `zvec_collection_destroy` on success | The adapter registry keeps the owning `shared_ptr`; the PHP object owns the handle value. PHP `close()` = FFI close then free (except code 5). Clear your copy after the first free/destroy; never reuse a stale handle value. |
| Schema, doc, query, index-params, config | matching `*_create` | matching `*_free` | Caller-owned. Upstream copies values at the consuming call, so free right after (PHP destructors do). |
| Query result docs | `zvec_collection_query*` | `zvec_query_result_free`, or per-doc `zvec_doc_free` plus `zvec_query_result_free_array` | PHP takes ownership of each doc, then frees only the array. |
| Batch result | `zvec_collection_*_batch` | `zvec_batch_result_free` | Adapter-allocated arrays; free as a whole. |
| Group-by results | `zvec_collection_group_by_query_vector` | `zvec_group_results_free` | Caller-owned: PHP wraps each doc (owns it) and copies `group_by_value`, then frees the group result with `zvec_group_results_free`. |
| Serialized doc | `zvec_doc_serialize` | `zvec_free_serialized` | `malloc`'ed buffer. Input to `zvec_doc_deserialize` must be trusted `zvec_doc_serialize` output; untrusted data may crash upstream despite the status return. |
| Strings | getters | copied out by the caller (holder/result strings: see the holder and result rows above) | There is no `zvec_free_string`. Five storage classes: caller buffers; thread-local buffers (below); holder-owned strings (`zvec_collection_stats_get_index_name()` until `zvec_collection_stats_free()`, `zvec_field_schema_get_name()` until `zvec_field_schema_free()`); static literals (`zvec_get_version()`, `zvec_error_code_to_string()`, `zvec_get_io_backend_type_name()` — never freed, no expiry); adapter-owned strings inside batch/group results (freed by `zvec_batch_result_free()`/`zvec_group_results_free()`). |

A failed `close()` with code 5 (`FAILED_PRECONDITION`, iterators open)
leaves the collection open. A failed `destroy()` on an open PHP object
leaves that object open and usable; on a closed PHP object, `destroy()`
reopens a temporary handle, frees it on failure, and the object stays
closed. After a successful `destroy()` the object is invalid; any
further call is a bug.

## Status and errors

Status-returning adapter functions return `zvec_status_t` by value:
`code 0` means success. Other codes are upstream zvec status enum
values, except adapter-generated 1 (null/invalid arguments and
handle-state checks, e.g. "null handle") and 8 ("internal: libzvec
GlobalConfig::Instance symbol not found"). Numerically, adapter 1
coincides with upstream `NOT_FOUND` and adapter 8 with upstream
`INTERNAL_ERROR` (`StatusCode` in `sdk/include/zvec/db/status.h`);
adapter 1 must not be confused with upstream `INVALID_ARGUMENT` (3).
`message` holds a short text. PHP checks every status with
`ZVec::checkStatus()`, which throws `ZVecException` with the status
code. It reads the thread-local error details first, so call it right
after the failed call, before any other failing FFI call can
overwrite them (only failing calls overwrite them; successful calls
leave them unchanged, and only an explicit `zvec_clear_error()`
clears them). The plain `message`
field is the fallback.

There is no exception barrier: the adapter has no `try`/`catch`.
Plain C++ exceptions are NOT contained by the bridge.
`make_status()` (`ffi/zvec_ffi.cc:23-29`) converts returned upstream
`Status` values (and the rare `Status` the adapter constructs
itself, e.g. the allocation failure in `zvec_doc_serialize()`).

## Marshalling

- Strings in: `ZVec::toCStringArray()` allocates each string with
  `FFI::new("char[N]", false)`, copies bytes with `FFI::memcpy()`, and
  the caller frees them with `FFI::free()` (`freeCStringArray()`).
- Strings out: PHP copies with `FFI::string()` immediately. It never
  stores a borrowed `FFI\CData` pointer in a long-lived variable.
- Numeric arrays in: typed `FFI::new()` arrays (float, int64, ...),
  freed by PHP after the call; the adapter copies them into upstream
  containers synchronously.
- Out-params: create/open, getters and query results write through
  caller-provided pointers (`FFI::addr()` on `FFI::new()` values).

## Buffers: two contracts

Functions that take `char *buf, size_t buf_size` follow one of two
contracts. The header groups state which one applies.

| Contract | Functions | Too-small buffer |
|---|---|---|
| Status + `strncpy` | `zvec_collection_stats/schema/path`, `zvec_global_config_get_jieba_dict_dir` | Precondition: valid `buf`, `buf_size > 0` (unchecked except in the jieba getter). NUL-terminated within `buf_size`; silently truncated. PHP starts: schema 8192; path, stats, jieba-dir 4096; doubles to 1 MB to detect truncation. |
| Int return | `zvec_doc_get_array_string/bool`, `zvec_doc_field_names/vector_names` | Precondition: valid `buf`, `buf_size > 0`. Returns `-1` when too small and copies nothing to `buf` — except `zvec_doc_get_array_string()` still sets `*`count` before `-1`. Success returns length/count `>= 0` (0 also when missing). PHP starts: array-string 8192, array-bool 4096, names 8192; doubles to 1 MB on `-1`. |

## Thread safety and thread-local buffers

- Call `init()` once from one thread before concurrent use. Use one
  collection handle per thread.
- The collection registry in `ffi/zvec_ffi.cc` is a function-local
  static map protected by `g_collections_mutex`. Keys are the raw
  `Collection*` handles handed to PHP. Iterators hold their own
  `shared_ptr`, so freeing a collection under a live iterator is safe.
- Pointer-out doc getters point into per-type `thread_local` buffers;
  the next successful call to the same getter in the same thread
  overwrites them (a missing-field call returns 0, assigns nothing,
  and leaves the previous content intact).
  Named exceptions share a buffer: `zvec_doc_get_vector_int4` shares
  `g_vector_int8_buf` with `zvec_doc_get_vector_int8`, and
  `zvec_doc_get_string` shares `g_string_buf` with the
  `zvec_doc_get_array_string` scratch (rebuilt before its size
  check, so even its `-1` return overwrites a held string pointer).
  Sparse FP32 out-pointers rotate
  through 256 slots; sparse FP16 indices rotate the same way, but its
  values pointer uses one non-rotating buffer (`g_tmp_fp16_vals`,
  overwritten by the next successful sparse-FP16 call).
  `zvec_doc_get_pk` returns a thread-local string (next successful
  pk call overwrites; a NULL doc assigns nothing). Copy data before
  the next getter call. Scalar getters
  have no buffer: they return 1 (found) or 0 (not found).
- Error details are thread-local and overwritten by the next failing
  call in the same thread (cleared only by an explicit
  `zvec_clear_error()`); see "Status and errors" above.

## The zvec singleton rule (#215)

Never call `zvec::GlobalConfig::Instance()` inline in the adapter.
libzvec owns the one instantiation; an inline copy in our module gets a
second init guard, resets config values, and double-destroys the object
at exit. `zvec_php::global_config()` in `ffi/zvec_global_config.h`, shared
with `php-ext/zvec_collection.cc`, resolves the instance inside libzvec.
With the v0.9.0 SDK macOS and Linux aarch64 (glibc and musl) export
`Instance()`, and `dlsym` finds it. Linux x86_64 hides it and exports only the
object (`GNU_UNIQUE` on glibc, `GLOBAL` on musl). There the header reads the
guard symbol from `libzvec.so`'s ELF `.symtab`, checks that it is an 8-byte
object in a writable section, acquires it with `__cxa_guard_acquire()`,
constructs `GlobalConfig` in the exported object, releases the guard and
registers the destructor with `std::atexit`. If the constructor throws, the
guard is aborted. `libzvec.so` must therefore not be stripped: without
`.symtab`, `init()` fails with an error instead of guessing an address.
The official C API (`zvec_initialize()`, `zvec_config_data_*`) does not
replace this: v0.9.0 ships it in a separate self-contained
`libzvec_c_api.so` that embeds its own hidden `GlobalConfig` copy, so
initializing it does not configure the `GlobalConfig` used by
`libzvec.so`'s C++ API. Linux builds embed
libstdc++ by default (`-DZVEC_FFI_STATIC_LIBSTDCXX=ON`); keep
`-Wl,--exclude-libs,ALL` in `ffi/CMakeLists.txt` so the embedded runtime
stays private. Embedding it also matches the SDK's local `operator new` /
`operator delete` and avoids cross-boundary `Mismatched free() / delete`
reports from the dynamic libstdc++ operators (#228). Both rules are stated in
`AGENTS.md`.

## Entry-point mapping (representative)

The adapter exports roughly 280 declarations; this table maps the main
entry points only. The full list is `ffi/zvec_ffi.h`.

| PHP | FFI adapter | Upstream C++ |
|---|---|---|
| `ZVec::init()` | `zvec_config_data_*`, `zvec_log_config_*`, `zvec_ffi_initialize` | `GlobalConfig::initialize()` (via `global_config_ptr()`) |
| `ZVec::create()` | `zvec_collection_create` | `Collection::CreateAndOpen()` |
| `ZVec::open()` | `zvec_collection_open` | `Collection::Open()` |
| `ZVec::close()` | `zvec_collection_close`, then `zvec_collection_free` (skipped on code 5) | `Collection::close()` |
| `ZVec::destroy()` | `zvec_collection_destroy` | `Collection::destroy()` |
| `insert()` / `upsert()` / `update()` / `delete()` | `zvec_collection_insert/upsert/update/delete` (and `*_batch`) | `Collection::insert/upsert/update/delete_()` |
| `fetch()` | `zvec_collection_fetch` | `Collection::fetch()` |
| `queryVector()` | `zvec_collection_query_vector` | `Collection::query()` |
| `query()` (scalar FP32 path) | `zvec_collection_query_ex` when output fields or query params are set, else `zvec_collection_query` | `Collection::query()` |
| `query()` exceptions | FP64: `zvec_collection_query_fp64_ex`/`zvec_collection_query_fp64`; sparse `ZVecVectorQuery`: delegates to `queryVector()` (`zvec_collection_query_vector`) | `Collection::query()` |
| `multiQuery()` | `zvec_ffi_multi_query_*`, `zvec_collection_query_multi` | `Collection::query()` on a `MultiQuery` (native fusion) |
| `iterDocs()` | `zvec_collection_create_iterator`, `zvec_doc_iterator_next/free` | `Collection::create_iterator()` |
| `ZVecDoc` setters/getters | `zvec_doc_set_*` / `zvec_doc_get_*` | `Doc::set` / `Doc::get_field<T>()` |
| `ZVecSchema` | `zvec_schema_create`, `zvec_schema_add_field_*` (returns `zvec_status_t` from `add_field()`) | `CollectionSchema::add_field()` |
| `ZVecIndexParams` | `zvec_index_params_create` (`NULL` for an unknown index or metric type), `zvec_index_params_set_*` (returns `zvec_status_t`; code 1 for an unknown metric or quantize value) | Index params constructors and setters |

The `zvec_ffi_` prefix on multi-query functions avoids a clash with
upstream's own C API library, which exports different signatures under
the bare `zvec_multi_query_*` names.
