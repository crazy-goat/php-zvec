# FFI bridge: PHP to upstream zvec

This page documents the contract between the PHP classes in `src/`, the
C++ adapter in `ffi/zvec_ffi.cc`, and the upstream zvec C++ library.
The full per-function contract lives in `ffi/zvec_ffi.h`. Build commands
live in `AGENTS.md` and are not repeated here.

## Layers

| Layer | Files | Role |
|---|---|---|
| PHP API | `src/ZVec.php`, `src/ZVecDoc.php`, `src/ZVecSchema.php`, ... | Public classes. One lazy singleton `FFI` instance (`ZVec::ffi()`). |
| Declarations | `ffi/zvec_ffi_php.h` (runtime copy), `ffi/zvec_ffi.h` (canonical, for the C++ build) | Identical C declarations. Keep the two headers in sync. |
| Adapter | `ffi/zvec_ffi.cc` (`libzvec_ffi`) | C-callable wrappers. Convert `zvec_status_t`, copy values in and out, hold upstream objects behind opaque handles. |
| Upstream | `sdk/include/zvec/db/*.h` (`libzvec`) | The zvec C++ API. The adapter calls it directly; it does not use upstream's own C API (`sdk/include/zvec/c_api.h`). |

## Runtime loading

`ZVec::ffi()` (in `src/ZVec.php`) runs once per process:

1. It takes the first existing adapter library, in this order:
   `lib/libzvec_ffi.{so,dylib}` (Composer install), then
   `ffi/build/libzvec_ffi.{so,dylib}` (local build).
2. It reads `ffi/zvec_ffi_php.h`, strips `#` lines and all comments, and
   passes the declarations plus the library path to `FFI::cdef()`.
   Comments in that header therefore never reach FFI; put contract
   text in `ffi/zvec_ffi.h`.
3. `libzvec` and `zvec_data/` (jieba dictionary) must sit next to
   `libzvec_ffi`: the adapter finds `libzvec` through rpath `$ORIGIN`
   on Linux and `@loader_path` on macOS (see `ffi/CMakeLists.txt`).

A missing library or header raises `ZVecException` before any FFI call.

## Lifecycle

1. `ZVec::init()` builds opaque config handles and calls
   `zvec_ffi_initialize()` once per process, before any other operation.
   Upstream accepts one successful initialization per process.
2. `ZVec::create()` / `ZVec::open()` return a `ZVec` object that owns
   the collection handle.
3. `close()` flushes and releases files and the lock, then drops the
   handle. `destroy()` deletes the on-disk data instead. The `ZVec`
   destructor closes the collection and never throws.
4. `ZVec::shutdown()` calls `zvec_ffi_shutdown()`, which only clears
   the adapter initialized flag.

## Ownership

| Handle / value | Created by | Released by | Rule |
|---|---|---|---|
| Collection | `zvec_collection_create/open` | `zvec_collection_free`, or `zvec_collection_destroy` on success | The adapter registry keeps the owning `shared_ptr`; the PHP object owns the handle value. `close()` alone does not drop it. |
| Schema, doc, query, index-params, config | matching `*_create` | matching `*_free` | Caller-owned. Upstream copies values at the consuming call, so free right after (PHP destructors do). |
| Query result docs | `zvec_collection_query*` | `zvec_query_result_free`, or per-doc `zvec_doc_free` plus `zvec_query_result_free_array` | PHP takes ownership of each doc, then frees only the array. |
| Batch result | `zvec_collection_*_batch` | `zvec_batch_result_free` | Adapter-allocated arrays; free as a whole. |
| Serialized doc | `zvec_doc_serialize` | `zvec_free_serialized` | `malloc`'ed buffer. |
| Strings | getters | nobody | There is no `zvec_free_string`. Strings go out through caller buffers or thread-local buffers (below); PHP copies them at once. |

A failed `close()` with code 5 (`FAILED_PRECONDITION`, iterators open)
and a failed `destroy()` leave the collection open and usable. After a
successful `destroy()` the object is invalid; any further call is a bug.

## Status and errors

Status-returning adapter functions return `zvec_status_t` by value:
`code 0` means success, any other code is an upstream status code and
`message` holds a short text. PHP checks every status with
`ZVec::checkStatus()`, which throws `ZVecException` with the status
code. It reads the thread-local error details first, so call it before
the next FFI call. The plain `message` field is the fallback.

Plain C++ exceptions do not cross the bridge: the adapter converts
upstream `Status` values with `make_status()`.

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
| Status + `strncpy` | `zvec_collection_stats/schema/path`, `zvec_global_config_get_jieba_dict_dir` | Always NUL-terminated and silently truncated. PHP starts at 8192 (schema) or 4096 (path) bytes and doubles to detect truncation, up to 1 MB. |
| Int return | `zvec_doc_get_array_string/bool`, `zvec_doc_field_names/vector_names` | Returns `-1` and copies nothing. Success returns a length/count `>= 0` (0 also when the field is missing). PHP starts at 8192/4096 bytes and doubles up to 1 MB on `-1`. |

## Thread safety and thread-local buffers

- Call `init()` once from one thread before concurrent use. Use one
  collection handle per thread.
- The collection registry in `ffi/zvec_ffi.cc` is a function-local
  static map protected by `g_collections_mutex`. Keys are the raw
  `Collection*` handles handed to PHP. Iterators hold their own
  `shared_ptr`, so freeing a collection under a live iterator is safe.
- Pointer-returning doc getters (`zvec_doc_get_string`, vector and
  array getters, sparse getters, `zvec_doc_get_pk`) point into
  per-type `thread_local` buffers. The next call to the same getter in
  the same thread overwrites them; sparse getters rotate through 256
  slots. Copy the data before the next getter call. Scalar getters
  have no buffer: they return 1 (found) or 0 (not found) and write the
  value through an out-param.
- Error details are thread-local and overwritten by the next failing
  call in the same thread (see "Status and errors" above).

## The zvec singleton rule (#215)

Never call `zvec::GlobalConfig::Instance()` inline in the adapter.
libzvec owns the one instantiation; an inline copy in our module gets a
second init guard, resets config values, and double-destroys the object
at exit. The adapter resolves the instance inside libzvec with `dlsym`
(`global_config_ptr()` in `ffi/zvec_ffi.cc`). Release builds embed
libstdc++ (`-DZVEC_FFI_STATIC_LIBSTDCXX=ON`); keep
`-Wl,--exclude-libs,ALL` in `ffi/CMakeLists.txt` so the embedded runtime
stays private. Both rules are stated in `AGENTS.md`.

## Entry-point mapping (representative)

The adapter exports roughly 280 declarations; this table maps the main
entry points only. The full list is `ffi/zvec_ffi.h`.

| PHP | FFI adapter | Upstream C++ |
|---|---|---|
| `ZVec::init()` | `zvec_config_data_*`, `zvec_log_config_*`, `zvec_ffi_initialize` | `GlobalConfig::initialize()` (via `dlsym` handle) |
| `ZVec::create()` | `zvec_collection_create` | `Collection::CreateAndOpen()` |
| `ZVec::open()` | `zvec_collection_open` | `Collection::Open()` |
| `ZVec::close()` | `zvec_collection_close` + `zvec_collection_free` | `Collection::close()` |
| `ZVec::destroy()` | `zvec_collection_destroy` | `Collection::destroy()` |
| `insert()` / `upsert()` / `update()` / `delete()` | `zvec_collection_insert/upsert/update/delete` (and `*_batch`) | `Collection::insert/upsert/update/delete_()` |
| `fetch()` | `zvec_collection_fetch` | `Collection::fetch()` |
| `queryVector()`, `query()` | `zvec_collection_query_ex`, `zvec_vector_query_*` | `Collection::query()` |
| `multiQuery()` | `zvec_ffi_multi_query_*`, `zvec_collection_query_multi` | `Collection::query()` on a `MultiQuery` (native fusion) |
| `iterDocs()` | `zvec_collection_create_iterator`, `zvec_doc_iterator_next/free` | `Collection::create_iterator()` |
| `ZVecDoc` setters/getters | `zvec_doc_set_*` / `zvec_doc_get_*` | `Doc::set` / `Doc::get_field<T>()` |
| `ZVecSchema` | `zvec_schema_create`, `zvec_schema_add_field_*` | `CollectionSchema::add_field()` |

The `zvec_ffi_` prefix on multi-query functions avoids a clash with
upstream's own C API library, which exports different signatures under
the bare `zvec_multi_query_*` names.