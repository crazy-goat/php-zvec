#ifndef ZVEC_FFI_H
#define ZVEC_FFI_H

#include <stdint.h>
#include <stddef.h>

#ifdef __cplusplus
extern "C" {
#endif

/**
 * @file zvec_ffi.h
 * @brief C-callable FFI bridge between PHP and the upstream zvec C++ library.
 *
 * ffi/zvec_ffi.cc implements these declarations on top of the upstream
 * C++ API (sdk/include/zvec/db/*.h and sdk/include/zvec/ailego/...);
 * it does not go through upstream's own C API (sdk/include/zvec/c_api.h).
 * At runtime PHP does not load this file: ZVec::ffi() in src/ZVec.php
 * strips the comments from ffi/zvec_ffi_php.h and passes the result to
 * FFI::cdef(). The two headers carry the same declaration set (order
 * may differ; the canonical-only IO-backend macros below are absent
 * from the PHP copy). This header is the canonical contract doc.
 *
 * @section lifecycle Lifecycle
 * 1. zvec_ffi_initialize() (or legacy zvec_init()) once per process,
 *    before any other call. The adapter has no once-guard: it forwards
 *    every call to the upstream GlobalConfig singleton's initialize(),
 *    which can be called only once per process: a repeat call still
 *    reports success upstream but does not reapply config (the first
 *    config stays in effect). The singleton is resolved inside libzvec
 *    by global_config_ptr() (see "Thread safety"). zvec_ffi_is_initialized()
 *    reports the adapter flag, set only on a successful initialize.
 * 2. Build a schema with zvec_schema_create() / zvec_schema_add_field_*(),
 *    then zvec_collection_create(); or zvec_collection_open() directly.
 * 3. Operate on the handles, checking every zvec_status_t (code 0 = OK).
 * 4. zvec_collection_close() flushes and releases files/lock, then
 *    zvec_collection_free() drops the handle; zvec_collection_destroy()
 *    deletes the on-disk data and drops the handle on success.
 * 5. zvec_ffi_shutdown() clears the adapter initialized flag. It does
 *    not tear down upstream global state. A later initialize() sets
 *    the flag again on success but cannot reapply a new upstream
 *    config, because upstream initialize() has already run.
 *
 * @section ownership Ownership
 * - Collection handles: create/open hand out the raw Collection* and
 *   keep the owning shared_ptr in the registry in zvec_ffi.cc. The
 *   caller owns the handle and must drop it with zvec_collection_free()
 *   (or a successful zvec_collection_destroy()). close() alone does
 *   not drop it.
 * - Schema, doc, query, index-params and config handles are opaque
 *   caller-owned handles: *_create() returns one, freed with the matching
 *   *_free(). Upstream copies what it needs (create dereferences the
 *   schema, doc setters copy values), so freeing right after the
 *   consuming call is safe.
 * - Query-result docs are caller-owned: zvec_query_result_free()
 *   deletes them; zvec_query_result_free_array() frees only the array
 *   when the caller took ownership of each doc. Batch results are
 *   freed with zvec_batch_result_free(). zvec_doc_serialize() output
 *   is malloc'ed and freed with zvec_free_serialized(). There is no
 *   zvec_free_string(). String storage has five classes: caller
 *   buffers (the inspectors below); thread-local buffers (the doc
 *   getters below); holder-owned strings —
 *   zvec_collection_stats_get_index_name() stays valid until
 *   zvec_collection_stats_free(), and zvec_field_schema_get_name()
 *   stays valid until zvec_field_schema_free(); static literals
 *   (zvec_get_version(), zvec_error_code_to_string(),
 *   zvec_get_io_backend_type_name() — never freed, no expiry); and
 *   adapter-owned strings inside batch/group results, freed by
 *   zvec_batch_result_free() / zvec_group_results_free().
 *
 * @section thread_safety Thread safety
 * - Initialize and shut down from one thread before concurrent use.
 *   Beyond the atomic g_ffi_initialized flag the init/shutdown pair is
 *   not synchronized.
 * - One collection handle per thread. The process-wide collection
 *   registry is protected by g_collections_mutex in zvec_ffi.cc.
 * - Never call zvec::GlobalConfig::Instance() inline in the adapter:
 *   libzvec keeps its own instantiation and an inline copy corrupts
 *   the heap at exit. Resolve it in libzvec instead (global_config_ptr()
 *   in zvec_ffi.cc; rule #215 in AGENTS.md). On Linux v0.8.1 libzvec
 *   hides the inline Instance() symbol, so the adapter runs the local
 *   init guard from libzvec's ELF .symtab with placement new; the
 *   official C API lives in a separate self-contained libzvec_c_api.so
 *   and cannot configure libzvec.so's GlobalConfig.
 *
 * Pointer lifetime and null-safety guarantees (scoped, per function):
 *
 * - Handle arguments: most functions check the handle itself and
 *   return code 1 / 0 / a default for a NULL handle; *_free()
 *   functions no-op on a NULL handle. This says nothing about any
 *   other pointer argument.
 * - Other pointers are dereferenced without checks in the
 *   implementations named in the per-function blocks: the schema and
 *   *out in create/open, buf in the inspectors, *data/*size in
 *   serialize, out-pointers in the getters, coll and params in the
 *   zvec_collection_create_*_index() family and
 *   zvec_collection_create_index(), and the result out-structs in
 *   the batch/query/group-by helpers (result->count etc. are written
 *   unchecked — except zvec_collection_query_multi(), which checks
 *   result first). They are caller preconditions and must be non-NULL.
 *   Survey scope: these are the unchecked-dereference groups found
 *   by scanning ffi/zvec_ffi.cc for casts without a preceding NULL
 *   check; treat any other pointer argument as unchecked unless its
 *   function's block or implementation shows a check.
 * - Repeating a free of the same non-NULL handle is unsafe for the
 *   delete-based handle frees (doc/schema/config/query holders delete
 *   the object; NULL alone is the no-op case). The result frees are
 *   repeat-safe on the same struct: zvec_batch_result_free(),
 *   zvec_query_result_free(), zvec_query_result_free_array() and
 *   zvec_group_results_free() null the pointers after freeing, so a
 *   second call finds nothing. zvec_collection_free() only erases
 *   the registry entry for the exact handle value once: clear your
 *   copy after the first free and never reuse a stale handle value
 *   (address reuse could make a second free erase a new live
 *   collection's entry). zvec_collection_destroy() needs the same
 *   rule: it acts on the handle before any registry lookup, so a
 *   repeat destroy with a stale value could delete a new live
 *   collection after address reuse.
 *
 * Thread-local buffer rules (inventory of zvec_ffi.cc):
 * - Most pointer-out doc getters have their own thread-local buffer;
 *   the out-pointer stays valid until the next successful call to
 *   the same getter in the same thread (a missing-field call returns
 *   0, assigns nothing, and leaves the previous content intact).
 *   Exceptions share a buffer:
 *   zvec_doc_get_vector_int4 shares g_vector_int8_buf with
 *   zvec_doc_get_vector_int8 (valid until the next successful int8
 *   or int4 call), and zvec_doc_get_string shares g_string_buf with
 *   the internal scratch of zvec_doc_get_array_string (valid until
 *   the next successful string call; note zvec_doc_get_array_string()
 *   rebuilds g_string_buf before its size check, so even its -1
 *   return overwrites a held string pointer). Copy immediately (PHP
 *   FFI::string() does).
 * - Sparse FP32 getters rotate through 256 thread-local slots, so an
 *   out-pointer survives until its slot is reused 256 successful
 *   sparse-FP32 calls later (only successful calls advance the
 *   rotation). Sparse FP16 indices rotate the same way, but its
 *   values out-pointer uses one non-rotating thread-local buffer
 *   (g_tmp_fp16_vals), overwritten by the next successful
 *   sparse-FP16 call.
 * - zvec_doc_get_pk() returns a thread-local string overwritten by
 *   the next successful zvec_doc_get_pk() call, and
 *   zvec_get_io_backend_description() a thread-local string it
 *   assigns on every call; the zvec_get_last_error_details() message
 *   points into
 *   the thread-local error string, overwritten by the next failing
 *   call (successful calls leave them unchanged; only an explicit
 *   zvec_clear_error() clears them). The
 *   names getters and the array-string scratch copy into
 *   caller buffers, so nothing borrowed escapes through them. One
 *   further thread_local (g_elem_data_type_name_buf) is declared but
 *   no getter returns it.
 *
 * @section buffers Caller buffers (char *buf, size_t buf_size)
 * Preconditions for every function in this section: buf must be a
 * valid writable buffer and buf_size > 0 (the inspectors write
 * buf[buf_size - 1] unchecked; only the jieba getter checks).
 * Two contracts exist; check the function group:
 * - Status-returning inspectors (zvec_collection_stats/schema/path,
 *   zvec_global_config_get_jieba_dict_dir) copy with strncpy semantics:
 *   NUL-terminated within buf_size, silently truncated when small.
 * - Int-returning getters (zvec_doc_get_array_string/bool,
 *   zvec_doc_field_names/vector_names) return a length/count >= 0 on
 *   success and -1 when buf_size is too small; buf is then untouched.
 *   Exception: zvec_doc_get_array_string() still sets *count (the
 *   element count) before returning -1.
 * PHP starting sizes (doubling to the 1 MB cap): schema 8192;
 * path/stats/jieba-dir 4096; doc array-string 8192, array-bool 4096,
 * field/vector names 8192. Constants: ZVec::SCHEMA_BUFFER_SIZE,
 * PATH_BUFFER_SIZE, MAX_STRING_BUFFER_SIZE.
 */

typedef void *zvec_collection_t;
typedef void *zvec_schema_t;
typedef void *zvec_doc_t;

typedef struct {
    int code;
    char message[512];
} zvec_status_t;

// Batch operation result - per-document status
typedef struct {
    int count;
    int *codes;      // Array of status codes (0 = success)
    char **messages; // Array of messages (NULL if success)
    char **doc_pks;  // Array of document primary keys
} zvec_batch_result_t;

// Error details
typedef struct {
    int code;
    const char *message;
    const char *file;
    int line;
    const char *function;
} zvec_error_details_t;

int zvec_get_last_error_details(zvec_error_details_t *out);
void zvec_clear_error(void);
const char *zvec_error_code_to_string(int error_code);

// Version information
const char *zvec_get_version(void);
int zvec_check_version(int major, int minor, int patch);
int zvec_get_version_major(void);
int zvec_get_version_minor(void);
int zvec_get_version_patch(void);

// DiskANN I/O backend (process-wide, probed lazily; no zvec_init() needed).
// Values match zvec::ailego::IOBackendType and are part of the upstream C ABI.
#define ZVEC_IO_BACKEND_PREAD 0
#define ZVEC_IO_BACKEND_LIBAIO 1
#define ZVEC_IO_BACKEND_IO_URING 2
int zvec_get_io_backend_type(void);
// Returns a static string literal owned by the adapter: "pread", "libaio",
// "io_uring", or "unknown" for any other value.
const char *zvec_get_io_backend_type_name(int type);
// Returns a thread_local buffer, overwritten by the next call in this thread.
const char *zvec_get_io_backend_description(void);

/**
 * @brief Legacy scalar initialization. Prefer the opaque config API below.
 *
 * Like zvec_ffi_initialize(), every call is forwarded upstream with
 * no once-guard; upstream initialize() can run only once per process,
 * so repeat calls report success upstream without reapplying config.
 *
 * @param log_type 0 = console, 1 = file.
 * @param log_level 0 = DEBUG, 1 = INFO, 2 = WARN, 3 = ERROR, 4 = FATAL.
 * @param log_dir Log directory for log_type 1; NULL otherwise.
 * @param log_basename Log file name prefix; NULL for the default.
 * @param log_file_size Max log file size in bytes; 0 = default.
 * @param log_overdue_days Days after which old logs are deleted; 0 = default.
 * @param query_threads Query thread count; 0 = default.
 * @param optimize_threads Optimize thread count; 0 = default.
 * @param invert_to_forward_scan_ratio Scan threshold; 0 = default.
 * @param brute_force_by_keys_ratio Brute-force threshold; 0 = default.
 * @param memory_limit_mb Memory limit in MB; 0 = default.
 * @return zvec_status_t; code 0 on success.
 */
zvec_status_t zvec_init(int log_type, int log_level, const char *log_dir, const char *log_basename,
                        uint32_t log_file_size, uint32_t log_overdue_days, uint32_t query_threads,
                        uint32_t optimize_threads, float invert_to_forward_scan_ratio,
                        float brute_force_by_keys_ratio, uint64_t memory_limit_mb);

// Opaque config initialization API (zvec v0.4.0+)
typedef void *zvec_log_config_t;
typedef void *zvec_config_data_t;

/**
 * @brief Opaque config handles for zvec_ffi_initialize().
 *
 * The *_create() functions return caller-owned handles; setters ignore
 * NULL handles. zvec_ffi_initialize() copies the values, so free the
 * config (and log config) handles right after it returns.
 * zvec_config_data_set_log_config() copies the log config, hence the
 * log config may be freed before the config data.
 *
 * @param level (zvec_log_config_create_console) Log level enum.
 * @param dir (zvec_log_config_create_file) Log directory; NULL = default.
 * @param basename (zvec_log_config_create_file) Log file prefix; NULL = default.
 * @param file_size (zvec_log_config_create_file) Max log file size; 0 = default.
 * @param overdue_days (zvec_log_config_create_file) Auto-delete days; 0 = default.
 * @param config (setters) Config handle; NULL config makes setters no-ops.
 * @param log_config (zvec_config_data_set_log_config) Copied into config.
 * @param bytes (zvec_config_data_set_memory_limit) Memory limit in bytes.
 * @param count (thread-count setters) Thread count.
 * @param ratio (ratio setters) Ratio value.
 * @param dir (zvec_config_data_set_jieba_dict_dir) Jieba dictionary dir;
 *   mapped to ZVEC_JIEBA_DICT_DIR at init when the env var is unset.
 * @return (the *_create functions) a caller-owned handle; the
 *   setters and frees return void.
 */
zvec_log_config_t zvec_log_config_create_console(int level);
zvec_log_config_t zvec_log_config_create_file(int level, const char *dir, const char *basename,
                                              uint32_t file_size, uint32_t overdue_days);
void zvec_log_config_free(zvec_log_config_t config);

zvec_config_data_t zvec_config_data_create(void);
void zvec_config_data_free(zvec_config_data_t config);
void zvec_config_data_set_memory_limit(zvec_config_data_t config, uint64_t bytes);
void zvec_config_data_set_log_config(zvec_config_data_t config, zvec_log_config_t log_config);
void zvec_config_data_set_query_thread_count(zvec_config_data_t config, uint32_t count);
void zvec_config_data_set_optimize_thread_count(zvec_config_data_t config, uint32_t count);
void zvec_config_data_set_invert_to_forward_scan_ratio(zvec_config_data_t config, float ratio);
void zvec_config_data_set_brute_force_by_keys_ratio(zvec_config_data_t config, float ratio);
void zvec_config_data_set_fts_brute_force_by_keys_ratio(zvec_config_data_t config, float ratio);
// A wrong folder is fatal upstream: cppjieba calls abort() instead of returning
// a Status, so the path is checked here before it can reach libzvec.
void zvec_config_data_set_jieba_dict_dir(zvec_config_data_t config, const char *dir);

// Read back the effective process-wide values (valid after init()).
float zvec_global_config_get_fts_brute_force_by_keys_ratio(void);

/**
 * @brief Copy the effective jieba dictionary directory into a caller buffer.
 *
 * Returns the ZVEC_JIEBA_DICT_DIR value (or the init option mapped to it),
 * or "embedded" when zvec's built-in dictionary is used (v0.8.0+).
 * Same strncpy truncation contract as the collection inspectors.
 *
 * @param buf Destination buffer; NUL-terminated, truncated at buf_size - 1.
 * @param buf_size Buffer size in bytes; must be > 0.
 * @return zvec_status_t; code 0 on success, 1 for a NULL/empty buffer.
 */
zvec_status_t zvec_global_config_get_jieba_dict_dir(char *buf, size_t buf_size);

/**
 * @brief Initialize the library from an opaque config handle.
 *
 * Call once per process before any other operation. The adapter has
 * no once-guard: every call is forwarded to upstream
 * GlobalConfig::initialize(), which can be called only once, so a
 * repeat call (including after zvec_ffi_shutdown(), which clears only
 * the adapter flag) reports success upstream but does not reapply
 * config; the first config stays in effect. A NULL config uses
 * upstream defaults (including zvec's embedded jieba dictionary). The
 * caller keeps ownership of config.
 *
 * @param config Handle from zvec_config_data_create(), or NULL.
 * @return zvec_status_t; code 0 on success.
 */
zvec_status_t zvec_ffi_initialize(zvec_config_data_t config);

/**
 * @brief Clear the adapter initialized flag.
 *
 * Does not tear down upstream global state. PHP exposes this as
 * ZVec::shutdown().
 *
 * @return zvec_status_t; always code 0 in the current implementation.
 */
zvec_status_t zvec_ffi_shutdown(void);

/**
 * @brief Report whether the library is currently marked initialized.
 *
 * @return 1 after a successful initialize (until shutdown), else 0.
 */
int zvec_ffi_is_initialized(void);

typedef struct {
    zvec_doc_t *docs;
    int count;
} zvec_query_result_t;

// Schema builder. Every zvec_schema_add_field_* function checks its handle and
// field name (code 1 on NULL) and returns the upstream add_field() status, for
// example AlreadyExists (2) for a duplicate field name.
zvec_schema_t zvec_schema_create(const char *name);
void zvec_schema_free(zvec_schema_t schema);
void zvec_schema_set_max_doc_count_per_segment(zvec_schema_t schema, uint64_t count);

zvec_status_t zvec_schema_add_field_int64(zvec_schema_t schema, const char *name, int nullable,
                                          int with_invert_index);
zvec_status_t zvec_schema_add_field_string(zvec_schema_t schema, const char *name, int nullable,
                                           int with_invert_index);
zvec_status_t zvec_schema_add_field_bool(zvec_schema_t schema, const char *name, int nullable,
                                         int with_invert_index);
zvec_status_t zvec_schema_add_field_int32(zvec_schema_t schema, const char *name, int nullable,
                                          int with_invert_index);
zvec_status_t zvec_schema_add_field_uint32(zvec_schema_t schema, const char *name, int nullable,
                                           int with_invert_index);
zvec_status_t zvec_schema_add_field_uint64(zvec_schema_t schema, const char *name, int nullable,
                                           int with_invert_index);
zvec_status_t zvec_schema_add_field_float(zvec_schema_t schema, const char *name, int nullable);
zvec_status_t zvec_schema_add_field_double(zvec_schema_t schema, const char *name, int nullable);
zvec_status_t zvec_schema_add_field_vector_fp32(zvec_schema_t schema, const char *name,
                                                uint32_t dimension, uint32_t metric_type);
zvec_status_t zvec_schema_add_field_vector_fp64(zvec_schema_t schema, const char *name,
                                                uint32_t dimension, uint32_t metric_type);
zvec_status_t zvec_schema_add_field_vector_int8(zvec_schema_t schema, const char *name,
                                                uint32_t dimension, uint32_t metric_type);
zvec_status_t zvec_schema_add_field_vector_fp16(zvec_schema_t schema, const char *name,
                                                uint32_t dimension, uint32_t metric_type);
zvec_status_t zvec_schema_add_field_sparse_vector_fp32(zvec_schema_t schema, const char *name,
                                                       uint32_t metric_type);
zvec_status_t zvec_schema_add_field_vector_int4(zvec_schema_t schema, const char *name,
                                                uint32_t dimension, uint32_t metric_type);
zvec_status_t zvec_schema_add_field_vector_int16(zvec_schema_t schema, const char *name,
                                                 uint32_t dimension, uint32_t metric_type);
zvec_status_t zvec_schema_add_field_vector_binary32(zvec_schema_t schema, const char *name,
                                                    uint32_t dimension, uint32_t metric_type);
zvec_status_t zvec_schema_add_field_vector_binary64(zvec_schema_t schema, const char *name,
                                                    uint32_t dimension, uint32_t metric_type);
zvec_status_t zvec_schema_add_field_sparse_vector_fp16(zvec_schema_t schema, const char *name,
                                                       uint32_t metric_type);
zvec_status_t zvec_schema_add_field_binary(zvec_schema_t schema, const char *name, int nullable);
zvec_status_t zvec_schema_add_field_array_string(zvec_schema_t schema, const char *name,
                                                 int nullable);
zvec_status_t zvec_schema_add_field_array_bool(zvec_schema_t schema, const char *name,
                                               int nullable);
zvec_status_t zvec_schema_add_field_array_int32(zvec_schema_t schema, const char *name,
                                                int nullable);
zvec_status_t zvec_schema_add_field_array_int64(zvec_schema_t schema, const char *name,
                                                int nullable);
zvec_status_t zvec_schema_add_field_array_uint32(zvec_schema_t schema, const char *name,
                                                 int nullable);
zvec_status_t zvec_schema_add_field_array_uint64(zvec_schema_t schema, const char *name,
                                                 int nullable);
zvec_status_t zvec_schema_add_field_array_float(zvec_schema_t schema, const char *name,
                                                int nullable);
zvec_status_t zvec_schema_add_field_array_double(zvec_schema_t schema, const char *name,
                                                 int nullable);

// Collection lifecycle

/**
 * @brief Create and open a collection from a schema.
 *
 * On success *out receives a caller-owned handle (see the file-level
 * Ownership section). The schema is only read -- upstream copies it --
 * so the caller keeps owning it. On failure *out is NULL.
 *
 * @param path Collection directory path; must be non-NULL.
 * @param schema Schema handle from zvec_schema_create(); must be
 *   non-NULL (dereferenced unchecked).
 * @param read_only Non-zero opens read-only.
 * @param enable_mmap Non-zero enables mmap.
 * @param max_buffer_size I/O buffer size in bytes.
 * @param[out] out receives the collection handle; NULL on failure.
 *   Must be non-NULL (dereferenced unchecked).
 * @return zvec_status_t; code 0 on success.
 */
zvec_status_t zvec_collection_create(const char *path, zvec_schema_t schema, int read_only,
                                     int enable_mmap, uint32_t max_buffer_size,
                                     zvec_collection_t *out);

/**
 * @brief Open an existing collection.
 *
 * On success *out receives a caller-owned handle; on failure *out is NULL.
 *
 * @param path Collection directory path; must be non-NULL.
 * @param read_only Non-zero opens read-only.
 * @param enable_mmap Non-zero enables mmap.
 * @param max_buffer_size I/O buffer size in bytes.
 * @param[out] out receives the collection handle; NULL on failure.
 *   Must be non-NULL (dereferenced unchecked).
 * @return zvec_status_t; code 0 on success.
 */
zvec_status_t zvec_collection_open(const char *path, int read_only, int enable_mmap,
                                   uint32_t max_buffer_size, zvec_collection_t *out);

/**
 * @brief Flush pending writes and release files and the collection lock.
 *
 * Calls zvec::Collection::close(). Does NOT touch the handle registry --
 * the caller must still call zvec_collection_free(). Returns 5
 * (FAILED_PRECONDITION) while iterators are open, in which case the
 * collection stays open and usable. Any other result means it is
 * closed, even on error: upstream releases its resources when the
 * final flush fails. A NULL handle returns code 1.
 *
 * @param coll Collection handle.
 * @return zvec_status_t; code 0 on success.
 */
zvec_status_t zvec_collection_close(zvec_collection_t coll);

/**
 * @brief Drop a collection handle. The data on disk persists.
 *
 * Only erases the registry entry; it does not call
 * Collection::close(). The C++ object is destroyed once its last
 * reference (e.g. an open iterator) is gone. NULL is a no-op.
 * Clear your copy of the handle after the first free and never
 * reuse a stale handle value: address reuse could make a second
 * free erase a new live collection's registry entry. This is NOT
 * zvec_collection_destroy(),
 * which deletes the on-disk data.
 *
 * @param coll Collection handle, or NULL.
 */
void zvec_collection_free(zvec_collection_t coll);

/**
 * @brief Flush pending writes to disk.
 *
 * @param coll Collection handle; NULL returns code 1.
 * @return zvec_status_t; code 0 on success.
 */
zvec_status_t zvec_collection_flush(zvec_collection_t coll);

/**
 * @brief Run collection optimization (index build/merge) upstream.
 *
 * @param coll Collection handle; NULL returns code 1.
 * @param concurrency Worker threads; 0 = upstream default.
 * @return zvec_status_t; code 0 on success.
 */
zvec_status_t zvec_collection_optimize(zvec_collection_t coll, uint32_t concurrency);

/**
 * @brief Delete the collection data on disk and drop the handle.
 *
 * Counterpart of zvec_collection_free(), which only erases the
 * registry entry and leaves the on-disk data in place (it does not
 * call Collection::close()). On failure (e.g. code 5 while iterators
 * are open) the registry entry is kept and the handle stays valid.
 * A NULL handle returns code 1. After a successful destroy, clear
 * your copy of the handle and never reuse a stale handle value:
 * destroy acts on the handle before any registry lookup, so after
 * address reuse a repeat destroy could delete a new live collection
 * and erase its registry entry.
 *
 * @param coll Collection handle.
 * @return zvec_status_t; code 0 on success.
 */
zvec_status_t zvec_collection_destroy(zvec_collection_t coll);

// Collection inspect

/**
 * @brief Inspect a collection into a caller buffer (stats/schema/path below).
 *
 * @param coll Collection handle.
 * @param buf Destination buffer; must be valid and writable with
 *   buf_size > 0 (unchecked here; buf[buf_size - 1] is written).
 *   NUL-terminated within buf_size, truncated when too small
 *   (strncpy semantics).
 * @param buf_size Buffer size in bytes; must be > 0.
 * @return zvec_status_t; code 0 on success, 1 for a NULL handle.
 * @note zvec_collection_options() below instead writes through its
 *   three out-pointers, which must likewise be non-NULL (unchecked).
 */
zvec_status_t zvec_collection_stats(zvec_collection_t coll, char *buf, size_t buf_size);
zvec_status_t zvec_collection_schema(zvec_collection_t coll, char *buf, size_t buf_size);
zvec_status_t zvec_collection_path(zvec_collection_t coll, char *buf, size_t buf_size);
zvec_status_t zvec_collection_options(zvec_collection_t coll, int *read_only, int *enable_mmap,
                                      uint32_t *max_buffer_size);

// Schema evolution - Column DDL
zvec_status_t zvec_collection_add_column_int64(zvec_collection_t coll, const char *name,
                                               int nullable, const char *default_expr,
                                               uint32_t concurrency);
zvec_status_t zvec_collection_add_column_bool(zvec_collection_t coll, const char *name,
                                              int nullable, const char *default_expr,
                                              uint32_t concurrency);
zvec_status_t zvec_collection_add_column_int32(zvec_collection_t coll, const char *name,
                                               int nullable, const char *default_expr,
                                               uint32_t concurrency);
zvec_status_t zvec_collection_add_column_uint32(zvec_collection_t coll, const char *name,
                                                int nullable, const char *default_expr,
                                                uint32_t concurrency);
zvec_status_t zvec_collection_add_column_uint64(zvec_collection_t coll, const char *name,
                                                int nullable, const char *default_expr,
                                                uint32_t concurrency);
zvec_status_t zvec_collection_add_column_float(zvec_collection_t coll, const char *name,
                                               int nullable, const char *default_expr,
                                               uint32_t concurrency);
zvec_status_t zvec_collection_add_column_double(zvec_collection_t coll, const char *name,
                                                int nullable, const char *default_expr,
                                                uint32_t concurrency);
zvec_status_t zvec_collection_add_column_string(zvec_collection_t coll, const char *name,
                                                int nullable, const char *default_expr,
                                                uint32_t concurrency);
zvec_status_t zvec_collection_drop_column(zvec_collection_t coll, const char *name);
zvec_status_t zvec_collection_rename_column(zvec_collection_t coll, const char *old_name,
                                            const char *new_name, uint32_t concurrency);

// Alter column with field schema support (rename + optional type change)
// data_type: 4=INT32, 5=INT64, 6=UINT32, 7=UINT64, 8=FLOAT, 9=DOUBLE
// nullable: 0=false, 1=true
// new_name: can be NULL or empty for no rename
zvec_status_t zvec_collection_alter_column(zvec_collection_t coll, const char *column_name,
                                           const char *new_name, uint32_t data_type, int nullable,
                                           uint32_t concurrency);

// Schema evolution - Index DDL
zvec_status_t zvec_collection_create_invert_index(zvec_collection_t coll, const char *field_name,
                                                  int enable_range, int enable_wildcard);
zvec_status_t zvec_collection_create_hnsw_index(zvec_collection_t coll, const char *field_name,
                                                uint32_t metric_type, int m, int ef_construction,
                                                uint32_t quantize_type, uint32_t concurrency);
zvec_status_t zvec_collection_create_hnsw_rabitq_index(zvec_collection_t coll,
                                                       const char *field_name, uint32_t metric_type,
                                                       int total_bits, int num_clusters, int m,
                                                       int ef_construction, int sample_count,
                                                       uint32_t concurrency);
zvec_status_t zvec_collection_create_flat_index(zvec_collection_t coll, const char *field_name,
                                                uint32_t metric_type, uint32_t quantize_type,
                                                uint32_t concurrency);
zvec_status_t zvec_collection_create_ivf_index(zvec_collection_t coll, const char *field_name,
                                               uint32_t metric_type, int n_list, int n_iters,
                                               int use_soar, uint32_t quantize_type,
                                               uint32_t concurrency);
zvec_status_t zvec_collection_drop_index(zvec_collection_t coll, const char *field_name);

// Unified IndexParams API
// zvec_index_params_create() returns NULL for an unknown index_type or
// metric_type. Every zvec_index_params_set_* function returns code 1 for a NULL
// params handle and for an unknown metric or quantize value (allowed: metric 1-4,
// quantize 0-4); otherwise the setters only stage values for build().
typedef void *zvec_index_params_t;

zvec_index_params_t zvec_index_params_create(int index_type, int metric_type);
void zvec_index_params_free(zvec_index_params_t params);
zvec_status_t zvec_index_params_set_hnsw(zvec_index_params_t params, int m, int ef_construction,
                                         int quantize_type, int use_contiguous_memory);
zvec_status_t zvec_index_params_set_hnsw_rabitq(zvec_index_params_t params, int total_bits,
                                                int num_clusters, int m, int ef_construction,
                                                int sample_count);
zvec_status_t zvec_index_params_set_flat(zvec_index_params_t params, int quantize_type);
zvec_status_t zvec_index_params_set_ivf(zvec_index_params_t params, int n_list, int n_iters,
                                        int use_soar, int quantize_type);
zvec_status_t zvec_index_params_set_ivf_rabitq(zvec_index_params_t params, int nlist,
                                               int total_bits, int sample_count);
zvec_status_t zvec_index_params_set_vamana(zvec_index_params_t params, int max_degree,
                                           int search_list_size, float alpha, int saturate_graph,
                                           int use_contiguous_memory, int use_id_map,
                                           int quantize_type);
// Kept separate from zvec_index_params_set_vamana() so that function's signature
// stays stable for callers compiled against an older header.
zvec_status_t zvec_index_params_set_vamana_two_pass_build(zvec_index_params_t params,
                                                          int two_pass_build);
zvec_status_t zvec_index_params_set_diskann(zvec_index_params_t params, int max_degree,
                                            int list_size, int pq_chunk_num);
zvec_status_t zvec_index_params_set_invert(zvec_index_params_t params, int enable_range,
                                           int enable_wildcard);
zvec_status_t zvec_index_params_set_fts(zvec_index_params_t params, const char *tokenizer_name,
                                        const char **filters, int filter_count,
                                        const char *extra_params);
zvec_status_t zvec_index_params_set_quantize_type(zvec_index_params_t params, int quantize_type);
zvec_status_t zvec_index_params_set_quantizer_enable_rotate(zvec_index_params_t params,
                                                            int enable_rotate);
zvec_status_t zvec_index_params_set_pq(zvec_index_params_t params, int num_chunk, int num_bits,
                                       int fast_scan, uint32_t opq_iter, uint32_t opq_pq_iter);
zvec_status_t zvec_index_params_set_refine_storage(zvec_index_params_t params, uint32_t data_type,
                                                   int use_contiguous_memory);
zvec_status_t zvec_index_params_set_metric_type(zvec_index_params_t params, int metric_type);
zvec_status_t zvec_collection_create_index(zvec_collection_t coll, const char *field_name,
                                           zvec_index_params_t params, uint32_t concurrency);

// Adds a STRING field carrying an explicit scalar index (FTS or INVERT), so the
// index exists from the first insert instead of a later create_index() call.
// params is consumed by this call and may be freed right afterwards. Declared
// here rather than next to zvec_schema_add_field_string because the
// zvec_index_params_t typedef comes later in this header.
// A vector index type is not rejected here: upstream reports it at create time
// with a clearer message, and one source of truth is preferable.
zvec_status_t zvec_schema_add_field_string_with_index(zvec_schema_t schema, const char *name,
                                                      int nullable, zvec_index_params_t params);

// Doc
zvec_doc_t zvec_doc_create(const char *pk);
void zvec_doc_free(zvec_doc_t doc);
void zvec_doc_set_int64(zvec_doc_t doc, const char *field, int64_t value);
void zvec_doc_set_bool(zvec_doc_t doc, const char *field, int value);
void zvec_doc_set_int32(zvec_doc_t doc, const char *field, int32_t value);
void zvec_doc_set_uint32(zvec_doc_t doc, const char *field, uint32_t value);
void zvec_doc_set_uint64(zvec_doc_t doc, const char *field, uint64_t value);
void zvec_doc_set_string(zvec_doc_t doc, const char *field, const char *value);
void zvec_doc_set_float(zvec_doc_t doc, const char *field, float value);
void zvec_doc_set_double(zvec_doc_t doc, const char *field, double value);
void zvec_doc_set_vector_fp32(zvec_doc_t doc, const char *field, const float *data, uint32_t dim);
void zvec_doc_set_vector_fp64(zvec_doc_t doc, const char *field, const double *data, uint32_t dim);
void zvec_doc_set_vector_int8(zvec_doc_t doc, const char *field, const int8_t *data, uint32_t dim);
void zvec_doc_set_vector_fp16(zvec_doc_t doc, const char *field, const uint16_t *data,
                              uint32_t dim);
void zvec_doc_set_sparse_vector_fp32(zvec_doc_t doc, const char *field, const uint32_t *indices,
                                     const float *values, uint32_t count);
void zvec_doc_set_vector_int4(zvec_doc_t doc, const char *field, const int8_t *data, uint32_t dim);
void zvec_doc_set_vector_int16(zvec_doc_t doc, const char *field, const int16_t *data,
                               uint32_t dim);
void zvec_doc_set_vector_binary32(zvec_doc_t doc, const char *field, const uint32_t *data,
                                  uint32_t dim);
void zvec_doc_set_vector_binary64(zvec_doc_t doc, const char *field, const uint64_t *data,
                                  uint32_t dim);
void zvec_doc_set_sparse_vector_fp16(zvec_doc_t doc, const char *field, const uint32_t *indices,
                                     const uint16_t *values, uint32_t count);
void zvec_doc_set_binary(zvec_doc_t doc, const char *field, const uint8_t *data, uint32_t size);
void zvec_doc_set_array_int32(zvec_doc_t doc, const char *field, const int32_t *data,
                              uint32_t count);
void zvec_doc_set_array_int64(zvec_doc_t doc, const char *field, const int64_t *data,
                              uint32_t count);
void zvec_doc_set_array_uint32(zvec_doc_t doc, const char *field, const uint32_t *data,
                               uint32_t count);
void zvec_doc_set_array_uint64(zvec_doc_t doc, const char *field, const uint64_t *data,
                               uint32_t count);
void zvec_doc_set_array_float(zvec_doc_t doc, const char *field, const float *data, uint32_t count);
void zvec_doc_set_array_double(zvec_doc_t doc, const char *field, const double *data,
                               uint32_t count);
void zvec_doc_set_array_string(zvec_doc_t doc, const char *field, const char **strings,
                               uint32_t count);
void zvec_doc_set_array_bool(zvec_doc_t doc, const char *field, const uint8_t *data,
                             uint32_t count);

/**
 * @brief Get the primary key string of a document.
 *
 * @note The result points into the thread_local g_pk_buf buffer in
 *   zvec_ffi.cc, overwritten by the next successful
 *   zvec_doc_get_pk() call in the same thread (a NULL doc returns
 *   NULL and assigns nothing); copy it immediately (PHP
 *   FFI::string() does).
 *
 * @param doc Document handle; NULL returns NULL.
 * @return Primary key string, or NULL for a NULL doc.
 */
const char *zvec_doc_get_pk(zvec_doc_t doc);

/** @brief Internal document id; 0 for a NULL doc. Plain value, no buffer. */
uint64_t zvec_doc_get_doc_id(zvec_doc_t doc);

/** @brief Search score of a query-result doc; 0 for a NULL doc. Plain value. */
float zvec_doc_get_score(zvec_doc_t doc);

/**
 * @brief Document field getters: found flag, out-params, thread-local buffers.
 *
 * The int-returning field getters below (zvec_doc_get_int64() through
 * zvec_doc_get_array_double()) return 1 when the field exists and 0
 * when it does not (the out-param is then untouched); a NULL doc
 * returns 0. Pointer out-params (string, vector, numeric-array and
 * sparse getters) point into per-type thread_local buffers in
 * zvec_ffi.cc: the next successful call to the same getter in the
 * same thread overwrites them (a missing-field call returns 0 and
 * assigns nothing, leaving the previous content intact), so copy
 * the data immediately — PHP copies strings with FFI::string() and
 * numeric/vector values element by element in PHP loops. Shared-
 * buffer exceptions:
 * zvec_doc_get_vector_int4 and zvec_doc_get_vector_int8 share the
 * g_vector_int8_buf buffer, and zvec_doc_get_string shares
 * g_string_buf with the zvec_doc_get_array_string() scratch buffer
 * (rebuilt before its size check, so even a -1 return from
 * zvec_doc_get_array_string() overwrites a held string pointer).
 * Sparse FP32 out-pointers rotate through 256 thread-local slots
 * (only successful calls advance the rotation); sparse FP16 indices
 * rotate the same way, but its values pointer uses the single
 * non-rotating g_tmp_fp16_vals buffer, overwritten by the next
 * successful sparse-FP16 call. Scalar
 * getters (int64, bool, float, ...) write a plain value through the
 * out-param and have no buffer issue. Out-pointers (out, dim, count)
 * must be non-NULL: they are written without NULL checks when the
 * field is found. The two caller-buffer getters
 * (zvec_doc_get_array_string() / zvec_doc_get_array_bool()) have
 * their own contract documented at their declarations.
 *
 * @param doc Document handle; NULL returns 0.
 * @param field Field name.
 * @return 1 if found, 0 if not found or doc is NULL.
 */
int zvec_doc_get_int64(zvec_doc_t doc, const char *field, int64_t *out);
int zvec_doc_get_bool(zvec_doc_t doc, const char *field, int *out);
int zvec_doc_get_int32(zvec_doc_t doc, const char *field, int32_t *out);
int zvec_doc_get_uint32(zvec_doc_t doc, const char *field, uint32_t *out);
int zvec_doc_get_uint64(zvec_doc_t doc, const char *field, uint64_t *out);
int zvec_doc_get_string(zvec_doc_t doc, const char *field, const char **out);
int zvec_doc_get_float(zvec_doc_t doc, const char *field, float *out);
int zvec_doc_get_double(zvec_doc_t doc, const char *field, double *out);
int zvec_doc_get_vector_fp32(zvec_doc_t doc, const char *field, const float **out, uint32_t *dim);
int zvec_doc_get_vector_fp64(zvec_doc_t doc, const char *field, const double **out, uint32_t *dim);
int zvec_doc_get_vector_int8(zvec_doc_t doc, const char *field, const int8_t **out, uint32_t *dim);
int zvec_doc_get_vector_fp16(zvec_doc_t doc, const char *field, const uint16_t **out,
                             uint32_t *dim);
int zvec_doc_get_sparse_vector_fp32(zvec_doc_t doc, const char *field, const uint32_t **indices_out,
                                    const float **values_out, uint32_t *count_out);
int zvec_doc_get_vector_int4(zvec_doc_t doc, const char *field, const int8_t **out, uint32_t *dim);
int zvec_doc_get_vector_int16(zvec_doc_t doc, const char *field, const int16_t **out,
                              uint32_t *dim);
int zvec_doc_get_vector_binary32(zvec_doc_t doc, const char *field, const uint32_t **out,
                                 uint32_t *dim);
int zvec_doc_get_vector_binary64(zvec_doc_t doc, const char *field, const uint64_t **out,
                                 uint32_t *dim);
int zvec_doc_get_sparse_vector_fp16(zvec_doc_t doc, const char *field, const uint32_t **indices_out,
                                    const uint16_t **values_out, uint32_t *count_out);
int zvec_doc_get_binary(zvec_doc_t doc, const char *field, const uint8_t **out, uint32_t *size);
int zvec_doc_get_array_int32(zvec_doc_t doc, const char *field, const int32_t **out,
                             uint32_t *count);
int zvec_doc_get_array_int64(zvec_doc_t doc, const char *field, const int64_t **out,
                             uint32_t *count);
int zvec_doc_get_array_uint32(zvec_doc_t doc, const char *field, const uint32_t **out,
                              uint32_t *count);
int zvec_doc_get_array_uint64(zvec_doc_t doc, const char *field, const uint64_t **out,
                              uint32_t *count);
int zvec_doc_get_array_float(zvec_doc_t doc, const char *field, const float **out, uint32_t *count);
int zvec_doc_get_array_double(zvec_doc_t doc, const char *field, const double **out,
                              uint32_t *count);
/**
 * @brief Read a whole array field into a caller buffer.
 *
 * @param doc Document handle.
 * @param field Field name.
 * @param buf Destination buffer (char for string arrays, uint8_t for bool);
 *   must be valid and writable with buf_size > 0 (caller precondition).
 * @param buf_size Buffer size in bytes; must hold the joined payload
 *   plus NUL (string) or one byte per element (bool).
 * @note zvec_doc_get_array_string() sets *count (element count) even
 *   when it then returns -1; its count out-pointer must be non-NULL
 *   when the field is found. zvec_doc_get_array_bool() below shares
 *   this contract (uint8_t buffer, no count out-param).
 * @return Byte length (string) or element count (bool) >= 0 on success
 *   (0 also when the field is missing), or -1 when buf_size is too
 *   small -- nothing is copied then. PHP starts at 8192 (string) /
 *   4096 (bool) bytes and doubles up to 1 MB on -1.
 */
int zvec_doc_get_array_string(zvec_doc_t doc, const char *field, char *buf, size_t buf_size,
                              uint32_t *count);
int zvec_doc_get_array_bool(zvec_doc_t doc, const char *field, uint8_t *buf, size_t buf_size);

// Doc introspection
int zvec_doc_has_field(zvec_doc_t doc, const char *field);
int zvec_doc_has_vector(zvec_doc_t doc, const char *field);
/**
 * @brief List field/vector names, newline-joined, into a caller buffer.
 *
 * zvec_doc_vector_names() below shares this contract (vector field
 * names instead of scalar field names).
 *
 * @param doc Document handle.
 * @param buf Destination buffer; NUL-terminated when it fits.
 * @param buf_size Buffer size in bytes; must hold the joined names.
 * @return Joined length >= 0 on success (0 when there are none or doc
 *   is NULL), or -1 when buf_size is too small. PHP starts at 8192
 *   bytes and doubles up to 1 MB on -1.
 */
int zvec_doc_field_names(zvec_doc_t doc, char *buf, size_t buf_size);
int zvec_doc_vector_names(zvec_doc_t doc, char *buf, size_t buf_size);

// Enhanced Doc API
void zvec_doc_set_field_null(zvec_doc_t doc, const char *field);
int zvec_doc_is_field_null(zvec_doc_t doc, const char *field);
void zvec_doc_remove_field(zvec_doc_t doc, const char *field);
void zvec_doc_merge(zvec_doc_t doc, zvec_doc_t other);
/**
 * @brief Serialize a doc into a malloc'ed buffer owned by the caller.
 *
 * @param doc Document handle.
 * @param[out] data receives a malloc'ed buffer; free it with
 *   zvec_free_serialized().
 * @param[out] size receives the buffer size in bytes. Both out-params
 *   must be non-NULL (written unchecked after the doc check).
 * @return zvec_status_t; code 0 on success, 1 for a NULL doc.
 */
zvec_status_t zvec_doc_serialize(zvec_doc_t doc, uint8_t **data, size_t *size);

/** @brief Free a buffer from zvec_doc_serialize() (C free()); NULL is safe. */
void zvec_free_serialized(uint8_t *data);

/**
 * @brief Build a caller-owned doc from zvec_doc_serialize() output.
 *
 * @security Input must be zvec_doc_serialize() output from a trusted
 *   source. The format has no integrity checking; malformed or
 *   untrusted data may cause undefined behaviour or a crash in the
 *   C++ layer despite the status return below (mirrors the warning
 *   on ZVecDoc::deserialize() in src/ZVecDoc.php).
 *
 * @param data Serialized bytes; must be valid for size bytes.
 * @param size Serialized size in bytes.
 * @param[out] out receives a doc owned by the caller (free with
 *   zvec_doc_free()); must be non-NULL (written unchecked on success).
 * @return zvec_status_t; code 0 on success. Data that upstream
 *   rejects returns non-zero, but bad data is not guaranteed to be
 *   rejected cleanly (see @security).
 */
zvec_status_t zvec_doc_deserialize(const uint8_t *data, size_t size, zvec_doc_t *out);
int zvec_doc_is_empty(zvec_doc_t doc);
void zvec_doc_clear(zvec_doc_t doc);
size_t zvec_doc_memory_usage(zvec_doc_t doc);
void zvec_doc_set_operator(zvec_doc_t doc, int op);
int zvec_doc_get_operator(zvec_doc_t doc);

// Insert / Upsert / Update / Delete
zvec_status_t zvec_collection_insert(zvec_collection_t coll, zvec_doc_t *docs, int count);
zvec_status_t zvec_collection_upsert(zvec_collection_t coll, zvec_doc_t *docs, int count);
zvec_status_t zvec_collection_update(zvec_collection_t coll, zvec_doc_t *docs, int count);
zvec_status_t zvec_collection_delete(zvec_collection_t coll, const char **pks, int count);
zvec_status_t zvec_collection_delete_by_filter(zvec_collection_t coll, const char *filter);

// Batch operations with per-document status
zvec_status_t zvec_collection_insert_batch(zvec_collection_t coll, zvec_doc_t *docs, int count,
                                           zvec_batch_result_t *result);
zvec_status_t zvec_collection_upsert_batch(zvec_collection_t coll, zvec_doc_t *docs, int count,
                                           zvec_batch_result_t *result);
zvec_status_t zvec_collection_update_batch(zvec_collection_t coll, zvec_doc_t *docs, int count,
                                           zvec_batch_result_t *result);
/**
 * @brief Free a batch result and its per-document codes/messages/pks.
 *
 * The arrays were allocated by the adapter (new[]); NULL is a no-op.
 *
 * @param result Batch result from a *_batch call, or NULL.
 */
void zvec_batch_result_free(zvec_batch_result_t *result);

// VectorQuery opaque object
typedef void *zvec_vector_query_t;
typedef void *zvec_group_by_vector_query_t;

zvec_vector_query_t zvec_vector_query_create(void);
void zvec_vector_query_free(zvec_vector_query_t q);

// VectorQuery setters
void zvec_vector_query_set_field_name(zvec_vector_query_t q, const char *field_name);
void zvec_vector_query_set_topk(zvec_vector_query_t q, int topk);
void zvec_vector_query_set_include_vector(zvec_vector_query_t q, int include);
void zvec_vector_query_set_include_doc_id(zvec_vector_query_t q, int include);
void zvec_vector_query_set_filter(zvec_vector_query_t q, const char *filter);
void zvec_vector_query_set_output_fields(zvec_vector_query_t q, const char **fields, int count);
void zvec_vector_query_set_hnsw_ef(zvec_vector_query_t q, int ef);
void zvec_vector_query_set_hnsw_prefetch(zvec_vector_query_t q, int prefetch_offset,
                                         int prefetch_lines);
void zvec_vector_query_set_vamana_prefetch(zvec_vector_query_t q, int prefetch_offset,
                                           int prefetch_lines);
void zvec_vector_query_set_hnsw_rabitq_ef(zvec_vector_query_t q, int ef);
void zvec_vector_query_set_vamana_ef_search(zvec_vector_query_t q, int ef_search);
void zvec_vector_query_set_fts(zvec_vector_query_t q, const char *field_name,
                               const char *query_string, const char *match_string,
                               const char *default_operator);
void zvec_vector_query_set_diskann_list_size(zvec_vector_query_t q, int list_size);
void zvec_vector_query_set_ivf_nprobe(zvec_vector_query_t q, int nprobe);
void zvec_vector_query_set_ivf_rabitq_nprobe(zvec_vector_query_t q, int nprobe);
void zvec_vector_query_set_flat_mode(zvec_vector_query_t q);
void zvec_vector_query_set_radius(zvec_vector_query_t q, float radius);
void zvec_vector_query_set_is_linear(zvec_vector_query_t q, int is_linear);
void zvec_vector_query_set_using_refiner(zvec_vector_query_t q, int refiner);
void zvec_vector_query_set_refiner_scale_factor(zvec_vector_query_t q, float scale_factor);

// Set query vector for fp32 (float)
void zvec_vector_query_set_vector_fp32(zvec_vector_query_t q, const float *data, uint32_t dim);
// Sparse query vector. The clause is the raw bytes of each array; upstream
// sorts the indices and rejects duplicates. Passing count 0 yields an empty
// sparse vector. Clears any dense vector on the handle.
void zvec_vector_query_set_sparse_vector(zvec_vector_query_t q, const uint32_t *indices,
                                         const float *values, uint32_t count);
void zvec_vector_query_set_vector_fp64(zvec_vector_query_t q, const double *data, uint32_t dim);

// GroupByVectorQuery setters (extends VectorQuery)
zvec_group_by_vector_query_t zvec_group_by_vector_query_create(void);
void zvec_group_by_vector_query_free(zvec_group_by_vector_query_t q);
void zvec_group_by_vector_query_set_field_name(zvec_group_by_vector_query_t q,
                                               const char *field_name);
void zvec_group_by_vector_query_set_vector_fp32(zvec_group_by_vector_query_t q, const float *data,
                                                uint32_t dim);
void zvec_group_by_vector_query_set_group_by_field(zvec_group_by_vector_query_t q,
                                                   const char *field);
void zvec_group_by_vector_query_set_group_count(zvec_group_by_vector_query_t q, uint32_t count);
void zvec_group_by_vector_query_set_group_topk(zvec_group_by_vector_query_t q, uint32_t topk);
void zvec_group_by_vector_query_set_include_vector(zvec_group_by_vector_query_t q, int include);
void zvec_group_by_vector_query_set_filter(zvec_group_by_vector_query_t q, const char *filter);
void zvec_group_by_vector_query_set_output_fields(zvec_group_by_vector_query_t q,
                                                  const char **fields, int count);
void zvec_group_by_vector_query_set_radius(zvec_group_by_vector_query_t q, float radius);
void zvec_group_by_vector_query_set_is_linear(zvec_group_by_vector_query_t q, int is_linear);
void zvec_group_by_vector_query_set_using_refiner(zvec_group_by_vector_query_t q, int refiner);
void zvec_group_by_vector_query_set_refiner_scale_factor(zvec_group_by_vector_query_t q,
                                                         float scale_factor);
void zvec_group_by_vector_query_set_hnsw_ef(zvec_group_by_vector_query_t q, int ef);
void zvec_group_by_vector_query_set_hnsw_prefetch(zvec_group_by_vector_query_t q,
                                                  int prefetch_offset, int prefetch_lines);
void zvec_group_by_vector_query_set_vamana_prefetch(zvec_group_by_vector_query_t q,
                                                    int prefetch_offset, int prefetch_lines);
void zvec_group_by_vector_query_set_hnsw_rabitq_ef(zvec_group_by_vector_query_t q, int ef);
void zvec_group_by_vector_query_set_vamana_ef_search(zvec_group_by_vector_query_t q, int ef_search);
void zvec_group_by_vector_query_set_diskann_list_size(zvec_group_by_vector_query_t q,
                                                      int list_size);
void zvec_group_by_vector_query_set_ivf_nprobe(zvec_group_by_vector_query_t q, int nprobe);
void zvec_group_by_vector_query_set_ivf_rabitq_nprobe(zvec_group_by_vector_query_t q, int nprobe);
void zvec_group_by_vector_query_set_flat_mode(zvec_group_by_vector_query_t q);

// Fetch
zvec_status_t zvec_collection_fetch(zvec_collection_t coll, const char **pks, int count,
                                    const char **output_fields, int output_field_count,
                                    int include_vector, zvec_query_result_t *result);

// Native multi-query (hybrid search, fusion in C++)
// The zvec_ffi_ prefix avoids colliding with upstream's own C API library,
// which exports zvec_multi_query_create / zvec_collection_multi_query with
// different signatures.
typedef void *zvec_multi_query_t;

zvec_multi_query_t zvec_ffi_multi_query_create(void);
void zvec_ffi_multi_query_free(zvec_multi_query_t mq);
// Copies the sub-query (field, vector/FTS clause, query params,
// radius/linear/refiner). The zvec_vector_query_t may be freed right after.
void zvec_ffi_multi_query_add_sub_query(zvec_multi_query_t mq, const zvec_vector_query_t sub,
                                        int num_candidates);
void zvec_ffi_multi_query_set_topk(zvec_multi_query_t mq, int topk);
void zvec_ffi_multi_query_set_filter(zvec_multi_query_t mq, const char *filter);
void zvec_ffi_multi_query_set_include_vector(zvec_multi_query_t mq, int include);
void zvec_ffi_multi_query_set_include_doc_id(zvec_multi_query_t mq, int include);
// NULL or count 0 selects no field; there is no "all fields" variant because
// leaving output_fields unset already means all.
void zvec_ffi_multi_query_set_output_fields(zvec_multi_query_t mq, const char **fields, int count);
void zvec_ffi_multi_query_set_rerank_rrf(zvec_multi_query_t mq, int rank_constant);
// weights are positional (index = sub-query order) and upstream requires one per
// sub-query.
void zvec_ffi_multi_query_set_rerank_weighted(zvec_multi_query_t mq, const double *weights,
                                              int count);
zvec_status_t zvec_collection_query_multi(zvec_collection_t coll, const zvec_multi_query_t mq,
                                          zvec_query_result_t *result);

// Document iterator (zvec v0.7.0 Collection::create_iterator)
//
// Full scan over an isolated snapshot taken at creation time. The iterator
// holds its own reference to the collection, so zvec_collection_free() may be
// called before zvec_doc_iterator_free(). While an iterator is open,
// close/destroy/DDL/optimize on the collection return code 5
// (FAILED_PRECONDITION) and the collection stays open.
typedef void *zvec_doc_iterator_t;

// has_output_fields = 0: return all scalar fields (output_fields ignored).
// has_output_fields = 1: return only the listed scalar fields; count 0 (and
//   output_fields may be NULL) returns no scalar fields, only the PK.
// include_vector: 1 = include vector fields, 0 = skip them.
// On error *out is set to NULL.
zvec_status_t zvec_collection_create_iterator(zvec_collection_t coll, int has_output_fields,
                                              const char **output_fields, int output_field_count,
                                              int include_vector, zvec_doc_iterator_t *out);
// On success *out_doc is a new document owned by the caller (free with
// zvec_doc_free), or NULL at end of iteration. On error *out_doc is NULL.
zvec_status_t zvec_doc_iterator_next(zvec_doc_iterator_t it, zvec_doc_t *out_doc);
// Closes the iterator and releases its snapshot and its collection
// reference. NULL is a no-op.
void zvec_doc_iterator_free(zvec_doc_iterator_t it);

// Query
zvec_status_t zvec_collection_query(zvec_collection_t coll, const char *field_name,
                                    const float *query_vector, uint32_t dim, int topk,
                                    int include_vector, const char *filter,
                                    zvec_query_result_t *result);
zvec_status_t zvec_collection_query_fp16(zvec_collection_t coll, const char *field_name,
                                         const uint16_t *query_vector, uint32_t dim, int topk,
                                         int include_vector, const char *filter,
                                         zvec_query_result_t *result);
zvec_status_t zvec_collection_query_fp64(zvec_collection_t coll, const char *field_name,
                                         const double *query_vector, uint32_t dim, int topk,
                                         int include_vector, const char *filter,
                                         zvec_query_result_t *result);
zvec_status_t zvec_collection_query_ex(zvec_collection_t coll, const char *field_name,
                                       const float *query_vector, uint32_t dim, int topk,
                                       int include_vector, const char *filter,
                                       const char **output_fields, int output_fields_count,
                                       int query_param_type, int hnsw_ef, int ivf_nprobe,
                                       float radius, int is_linear, int is_using_refiner,
                                       zvec_query_result_t *result);
zvec_status_t zvec_collection_query_fp16_ex(zvec_collection_t coll, const char *field_name,
                                            const uint16_t *query_vector, uint32_t dim, int topk,
                                            int include_vector, const char *filter,
                                            const char **output_fields, int output_fields_count,
                                            int query_param_type, int hnsw_ef, int ivf_nprobe,
                                            float radius, int is_linear, int is_using_refiner,
                                            zvec_query_result_t *result);
zvec_status_t zvec_collection_query_fp64_ex(zvec_collection_t coll, const char *field_name,
                                            const double *query_vector, uint32_t dim, int topk,
                                            int include_vector, const char *filter,
                                            const char **output_fields, int output_fields_count,
                                            int query_param_type, int hnsw_ef, int ivf_nprobe,
                                            float radius, int is_linear, int is_using_refiner,
                                            zvec_query_result_t *result);
zvec_status_t zvec_collection_query_filter(zvec_collection_t coll, const char *filter, int topk,
                                           zvec_query_result_t *result);
zvec_status_t zvec_collection_query_filter_ex(zvec_collection_t coll, const char *filter, int topk,
                                              const char **output_fields, int output_fields_count,
                                              zvec_query_result_t *result);

// GroupBy Query
typedef struct {
    zvec_doc_t *docs;
    int count;
    const char *group_by_value;
} zvec_group_result_t;

typedef struct {
    zvec_group_result_t *groups;
    int count;
} zvec_group_results_t;

zvec_status_t zvec_collection_group_by_query(
    zvec_collection_t coll, const char *field_name, const float *query_vector, uint32_t dim,
    const char *group_by_field, uint32_t group_count, uint32_t group_topk, int include_vector,
    const char *filter, const char **output_fields, int output_fields_count, int query_param_type,
    int hnsw_ef, int ivf_nprobe, float radius, int is_linear, int is_using_refiner,
    zvec_group_results_t *result);
void zvec_group_results_free(zvec_group_results_t *result);

// New query entry points using opaque VectorQuery objects
zvec_status_t zvec_collection_query_vector(zvec_collection_t coll, const zvec_vector_query_t q,
                                           zvec_query_result_t *result);
zvec_status_t zvec_collection_group_by_query_vector(zvec_collection_t coll,
                                                    const zvec_group_by_vector_query_t q,
                                                    zvec_group_results_t *result);

// CollectionStats
typedef void *zvec_collection_stats_t;

zvec_status_t zvec_collection_get_stats_struct(zvec_collection_t coll,
                                               zvec_collection_stats_t *out);
void zvec_collection_stats_free(zvec_collection_stats_t stats);

uint64_t zvec_collection_stats_get_doc_count(zvec_collection_stats_t stats);
uint32_t zvec_collection_stats_get_index_count(zvec_collection_stats_t stats);
const char *zvec_collection_stats_get_index_name(zvec_collection_stats_t stats, uint32_t index);
float zvec_collection_stats_get_index_completeness(zvec_collection_stats_t stats, uint32_t index);

/**
 * @brief Free a query result and the docs it owns.
 *
 * Use this when the caller did not take over the docs. When PHP wraps
 * each doc in a ZVecDoc that frees it, call
 * zvec_query_result_free_array() instead (frees only the doc array).
 * NULL is a no-op for both.
 *
 * @param result Query result, or NULL.
 */
void zvec_query_result_free(zvec_query_result_t *result);

/** @brief Free only the docs array; the docs themselves are already caller-owned. */
void zvec_query_result_free_array(zvec_query_result_t *result);

// FieldSchema introspection
typedef void *zvec_field_schema_t;

zvec_status_t zvec_collection_get_field_schema(zvec_collection_t coll, const char *field_name,
                                               zvec_field_schema_t *out);
void zvec_field_schema_free(zvec_field_schema_t schema);

const char *zvec_field_schema_get_name(zvec_field_schema_t schema);
int zvec_field_schema_get_data_type(zvec_field_schema_t schema);
int zvec_field_schema_get_element_data_type(zvec_field_schema_t schema);
size_t zvec_field_schema_get_element_data_size(zvec_field_schema_t schema);
uint32_t zvec_field_schema_get_dimension(zvec_field_schema_t schema);
int zvec_field_schema_is_vector_field(zvec_field_schema_t schema);
int zvec_field_schema_is_dense_vector(zvec_field_schema_t schema);
int zvec_field_schema_is_sparse_vector(zvec_field_schema_t schema);
int zvec_field_schema_is_array_type(zvec_field_schema_t schema);
int zvec_field_schema_is_nullable(zvec_field_schema_t schema);
int zvec_field_schema_has_invert_index(zvec_field_schema_t schema);
int zvec_field_schema_has_index(zvec_field_schema_t schema);
int zvec_field_schema_get_index_type(zvec_field_schema_t schema);

#ifdef __cplusplus
}
#endif

#endif
