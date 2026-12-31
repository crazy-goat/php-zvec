<?php

declare(strict_types=1);

namespace CrazyGoat\ZVec;

use FFI;

if (extension_loaded('zvec')) {
    return;
}

require_once __DIR__ . '/ZVecException.php';
require_once __DIR__ . '/ZVecCollectionOptions.php';
require_once __DIR__ . '/ZVecCollectionStats.php';
require_once __DIR__ . '/ZVecFieldSchema.php';
require_once __DIR__ . '/ZVecIndexParams.php';
require_once __DIR__ . '/ZVecQueryInterface.php';
require_once __DIR__ . '/ZVecVectorQuery.php';
require_once __DIR__ . '/ZVecGroupByVectorQuery.php';
require_once __DIR__ . '/ZVecSchema.php';
require_once __DIR__ . '/ZVecDoc.php';
require_once __DIR__ . '/ZVecDocIterator.php';
require_once __DIR__ . '/ZVecReRanker.php';
require_once __DIR__ . '/ZVecRerankedDoc.php';
require_once __DIR__ . '/ZVecRrfReRanker.php';
require_once __DIR__ . '/ZVecWeightedReRanker.php';

/**
 * Main entry point for zvec vector database operations.
 *
 * Provides static factory methods (create() / open()) for collection
 * lifecycle, and wraps the FFI bridge to the zvec C++ library.
 * Must call init() once before any other operation.
 *
 * Lifecycle: init() -> create()/open() -> insert/query -> close()/destroy()
 *
 * @see ZVecSchema For defining collection schemas
 * @see ZVecDoc For creating and manipulating documents
 * @see ZVecException For error details
 */
class ZVec
{
    private static ?FFI $ffi = null;
    private static ?string $allowedBasePath = null;
    private static bool $verboseErrors = false;
    private FFI\CData $handle;
    private bool $closed = false;
    private bool $destroyed = false;
    private string $path = '';

    public static function getFFI(): ?FFI
    {
        return self::$ffi;
    }

    /** @internal */
    public static function ffi(): FFI
    {
        if (self::$ffi === null) {
            $ext = PHP_OS_FAMILY === 'Darwin' ? 'dylib' : 'so';
            $candidates = [
                __DIR__ . "/../lib/libzvec_ffi.$ext",
                __DIR__ . "/../ffi/build/libzvec_ffi.$ext",
            ];

            $libPath = null;
            foreach ($candidates as $candidate) {
                if (file_exists($candidate)) {
                    $libPath = $candidate;
                    break;
                }
            }

            if ($libPath === null) {
                throw new ZVecException("Library not found. Run 'composer install' or 'build_zvec.sh'.");
            }

            $headerPath = __DIR__ . '/../ffi/zvec_ffi_php.h';
            if (!file_exists($headerPath)) {
                throw new ZVecException("FFI header not found at {$headerPath}");
            }

            $headerContent = file_get_contents($headerPath);
            if ($headerContent === false) {
                throw new ZVecException("Cannot read FFI header at {$headerPath}");
            }
            $headerContent = preg_replace('/#.*$/m', '', $headerContent);
            $headerContent = preg_replace('/\/\/.*$/m', '', $headerContent);
            $headerContent = preg_replace('/\/\*.*?\*\//s', '', $headerContent);
            $headerContent = preg_replace('/\n{3,}/', "\n\n", $headerContent);

            self::$ffi = FFI::cdef(trim($headerContent), $libPath);
        }
        return self::$ffi;
    }

    /**
     * Rejects values that are not one of the ZVecSchema::METRIC_* constants.
     * Checked in PHP as well, because FFI cuts a larger int to 32 bits.
     *
     * @internal
     * @throws ZVecException
     */
    public static function checkMetricType(int $metricType): void
    {
        if ($metricType < ZVecSchema::METRIC_L2 || $metricType > ZVecSchema::METRIC_MIPSL2) {
            throw new ZVecException("Unsupported metric type: {$metricType}, use one of the ZVecSchema::METRIC_* constants");
        }
    }

    /**
     * Rejects values that are not one of the QUANTIZE_* constants.
     *
     * @internal
     * @throws ZVecException
     */
    public static function checkQuantizeType(int $quantizeType): void
    {
        if ($quantizeType < self::QUANTIZE_UNDEFINED || $quantizeType > self::QUANTIZE_PQ) {
            throw new ZVecException("Unsupported quantize type: {$quantizeType}, use one of the ZVec::QUANTIZE_* constants");
        }
    }

    public static function checkStatus(FFI\CData $status): void
    {
        if ($status->code !== 0) {
            $ffi = self::ffi();
            $details = $ffi->new('zvec_error_details_t');
            $ffi->zvec_get_last_error_details(FFI::addr($details));
            $msg = $details->message !== null ? FFI::string($details->message) : FFI::string($status->message);

            if (self::$verboseErrors) {
                $file = $details->file !== null ? FFI::string($details->file) : null;
                $line = $details->line;
                $function = $details->function !== null ? FFI::string($details->function) : null;
                throw new ZVecException($msg, $status->code, null, $file, $line, $function);
            }

            throw new ZVecException($msg, $status->code);
        }
    }

    /**
     * @internal
     * @param string[] $strings
     * @return array{?FFI\CData, int, FFI\CData[]}
     */
    public static function toCStringArray(FFI $ffi, array $strings): array
    {
        $cStrings = [];
        $count = count($strings);
        if ($count === 0) {
            return [null, 0, $cStrings];
        }
        $arr = $ffi->new("char*[$count]", false);
        foreach (array_values($strings) as $i => $s) {
            if (!is_string($s)) {
                throw new ZVecException('String arrays must contain only strings');
            }
            $len = strlen($s) + 1;
            $cStr = $ffi->new("char[$len]", false);
            FFI::memcpy($cStr, $s, strlen($s));
            $cStr[$len - 1] = "\0";
            $cStrings[] = $cStr;
            $arr[$i] = $cStr;
        }
        return [$arr, $count, $cStrings];
    }

    /**
     * @internal
     * @param FFI\CData[] $cStrings
     */
    public static function freeCStringArray(array $cStrings): void
    {
        foreach ($cStrings as $cStr) {
            FFI::free($cStr);
        }
    }

    private function checkClosed(): void
    {
        if ($this->destroyed) {
            throw new ZVecException("Collection has been destroyed and cannot be reused");
        }
        if ($this->closed) {
            throw new ZVecException("Collection is closed. Open with ZVec::open() to continue.");
        }
    }

    /**
     * Validate and resolve a collection path, preventing directory traversal attacks.
     *
     * When $allowedBasePath is set, the resolved path must fall within that directory.
     * When $allowedBasePath is null (default), the path must be an absolute path or
     * resolve to an absolute path without ".." components that escape the parent directory.
     */
    private static function validateCollectionPath(string $path): string
    {
        if ($path === '') {
            throw new ZVecException('Path must not be empty');
        }

        $normalized = str_replace('\\', '/', $path);
        $parts = explode('/', $normalized);
        $hasDriveLetter = PHP_OS_FAMILY === 'Windows' && preg_match('/^[A-Za-z]:/', $normalized);

        if (self::$allowedBasePath === null) {
            $base = $hasDriveLetter ? $parts[0] . '/' : '/';
            $resolved = $base;
            foreach ($parts as $part) {
                if ($part === '' || $part === '.') {
                    continue;
                }
                if ($part === '..') {
                    $resolved = rtrim($resolved, '/');
                    $resolved = dirname($resolved);
                    if ($resolved === '.') {
                        $resolved = '/';
                    }
                    $resolved = rtrim($resolved, '/') . '/';
                    continue;
                }
                $resolved = rtrim($resolved, '/') . '/' . $part;
            }

            $resolved = rtrim($resolved, '/');
            if ($resolved === '') {
                throw new ZVecException("Invalid collection path: {$path}");
            }

            return $resolved;
        }

        $allowed = realpath(self::$allowedBasePath);
        if ($allowed === false) {
            throw new ZVecException("Allowed base path does not exist: " . self::$allowedBasePath);
        }

        $resolvedDir = realpath(dirname($path));
        $basename = basename($path);

        if ($basename === '' || $basename === '.' || $basename === '..') {
            throw new ZVecException("Invalid collection path: {$path}");
        }

        if ($resolvedDir !== false) {
            $candidate = rtrim($resolvedDir, '/') . '/' . $basename;
            if (!str_starts_with($candidate, rtrim($allowed, '/') . '/') && $candidate !== $allowed) {
                throw new ZVecException(
                    "Collection path not allowed: {$path} (must be within {$allowed})"
                );
            }
            return $candidate;
        }

        $parent = dirname($path);
        if ($parent === '.') {
            throw new ZVecException("Invalid collection path: {$path}");
        }

        $resolvedParent = realpath($parent);
        if ($resolvedParent === false) {
            throw new ZVecException("Parent directory does not exist: {$parent}");
        }

        $candidate = $resolvedParent . '/' . $basename;
        if (!str_starts_with($candidate, rtrim($allowed, '/') . '/') && $candidate !== $allowed) {
            throw new ZVecException(
                "Collection path not allowed: {$path} (must be within {$allowed})"
            );
        }

        return $candidate;
    }

    /**
     * Parse FFI query result into ZVecDoc array and free the result.
     *
     * @return ZVecDoc[]
     */
    private static function parseQueryResult(FFI\CData $result): array
    {
        $ffi = self::ffi();
        $docs = [];
        for ($i = 0; $i < $result->count; $i++) {
            $docs[] = new ZVecDoc($result->docs[$i], true);
        }
        $ffi->zvec_query_result_free_array(FFI::addr($result));
        return $docs;
    }

    /**
     * Parse FFI group query result into indexed array and free the result.
     *
     * @return array<int, array{group_value: string, docs: ZVecDoc[]}>
     */
    private static function parseGroupResult(FFI\CData $result): array
    {
        $ffi = self::ffi();
        $groups = [];
        for ($i = 0; $i < $result->count; $i++) {
            $group = $result->groups[$i];
            $gv = $group->group_by_value;
            $groupValue = is_string($gv) ? $gv : FFI::string($gv);
            $docs = [];
            for ($j = 0; $j < $group->count; $j++) {
                $docs[] = new ZVecDoc($group->docs[$j], true);
            }
            $groups[] = ['group_value' => $groupValue, 'docs' => $docs];
        }
        $ffi->zvec_group_results_free(FFI::addr($result));
        return $groups;
    }

    /**
     * Create a new collection at $path from $schema.
     *
     * @param int $maxBufferSize Maximum buffer size in bytes
     * @throws ZVecException On FFI error
     */
    public static function create(string $path, ZVecSchema $schema, bool $readOnly = false, bool $enableMmap = true, int $maxBufferSize = self::DEFAULT_MAX_BUFFER_SIZE): self
    {
        $path = self::validateCollectionPath($path);
        $ffi = self::ffi();
        $out = $ffi->new('zvec_collection_t');
        $status = $ffi->zvec_collection_create($path, $schema->getHandle(), $readOnly ? 1 : 0, $enableMmap ? 1 : 0, $maxBufferSize, FFI::addr($out));
        self::checkStatus($status);
        return new self($out, $path);
    }

    /**
     * Open the existing collection at $path.
     *
     * @param int $maxBufferSize Maximum buffer size in bytes
     * @throws ZVecException On FFI error
     */
    public static function open(string $path, bool $readOnly = false, bool $enableMmap = true, int $maxBufferSize = self::DEFAULT_MAX_BUFFER_SIZE): self
    {
        $path = self::validateCollectionPath($path);
        $ffi = self::ffi();
        $out = $ffi->new('zvec_collection_t');
        $status = $ffi->zvec_collection_open($path, $readOnly ? 1 : 0, $enableMmap ? 1 : 0, $maxBufferSize, FFI::addr($out));
        self::checkStatus($status);
        return new self($out, $path);
    }

    /**
     * @throws ZVecException On FFI error
     */
    public static function createWith(string $path, ZVecSchema $schema, ZVecCollectionOptions $options): self
    {
        return self::create($path, $schema, $options->readOnly, $options->enableMmap, $options->maxBufferSize);
    }

    /**
     * @throws ZVecException On FFI error
     */
    public static function openWith(string $path, ZVecCollectionOptions $options): self
    {
        return self::open($path, $options->readOnly, $options->enableMmap, $options->maxBufferSize);
    }

    /**
     * @throws ZVecException On FFI error
     */
    public function getOptions(): ZVecCollectionOptions
    {
        $arr = $this->options();
        return new ZVecCollectionOptions(
            readOnly: $arr['read_only'],
            enableMmap: $arr['enable_mmap'],
            maxBufferSize: $arr['max_buffer_size']
        );
    }

    private function __construct(FFI\CData $handle, string $path)
    {
        $this->handle = $handle;
        $this->path = $path;
    }

    public function __destruct()
    {
        // A destructor must never throw: PHP turns an exception raised during
        // shutdown into a fatal error. close() only leaves the object open when
        // upstream refuses the close (FAILED_PRECONDITION, i.e. open iterators);
        // in that case we still have to drop our registry reference, otherwise
        // it would be dropped never and the C++ object would outlive us.
        try {
            $this->close();
        } catch (ZVecException) {
            if (!$this->closed && !$this->destroyed) {
                self::ffi()->zvec_collection_free($this->handle);
                $this->closed = true;
            }
        }
    }

    private function __clone()
    {
    }

    /**
     * Flushes pending writes and releases the collection's files and lock.
     *
     * Idempotent. Throws when upstream refuses the close -- for example while
     * document iterators are open, in which case the collection stays open and
     * usable -- and also when the final flush fails, in which case the
     * collection is closed anyway. Either way the object is not left looking
     * open while its C++ side is gone.
     *
     * @throws ZVecException On FFI error
     */
    public function close(): void
    {
        if ($this->closed || $this->destroyed) {
            return;
        }
        $ffi = self::ffi();
        $status = $ffi->zvec_collection_close($this->handle);
        if ($status->code === self::STATUS_FAILED_PRECONDITION) {
            // Upstream changed nothing, so keep both the registry entry and the
            // open state, and surface the error.
            self::checkStatus($status);
        }
        $ffi->zvec_collection_free($this->handle);
        $this->closed = true;
        // Any other error still means closed: upstream releases its resources
        // even when the final flush fails. checkStatus() reads thread-local
        // error details, which zvec_collection_free() does not touch.
        self::checkStatus($status);
    }

    /**
     * @throws ZVecException On FFI error
     */
    public function flush(): void
    {
        $this->checkClosed();
        self::checkStatus(self::ffi()->zvec_collection_flush($this->handle));
    }

    /**
     * @throws ZVecException On FFI error
     */
    public function optimize(int $concurrency = 0): void
    {
        $this->checkClosed();
        self::checkStatus(self::ffi()->zvec_collection_optimize($this->handle, $concurrency));
    }

    /**
     * Remove the collection directory and all of its data.
     *
     * After a successful call the object is invalid and no further method
     * may be called on it. A failed call throws and leaves the object open
     * and usable.
     *
     * @throws ZVecException On FFI error
     */
    public function destroy(): void
    {
        if ($this->destroyed) {
            return;
        }

        if ($this->closed) {
            // Re-open via stored path so we can destroy the on-disk data
            $ffi = self::ffi();
            $newHandle = $ffi->new('zvec_collection_t');
            $status = $ffi->zvec_collection_open($this->path, 0, 1, self::DEFAULT_MAX_BUFFER_SIZE, FFI::addr($newHandle));
            self::checkStatus($status);
            try {
                self::checkStatus($ffi->zvec_collection_destroy($newHandle));
            } catch (\Throwable $e) {
                // Destroy failed, so the reopened handle is still registered and
                // has to be released explicitly. On success the C function has
                // already erased the entry.
                $ffi->zvec_collection_free($newHandle);
                throw $e;
            }
        } else {
            // A failed destroy throws from checkStatus() before either the free
            // or the state update, so the object stays open and usable.
            self::checkStatus(self::ffi()->zvec_collection_destroy($this->handle));
            self::ffi()->zvec_collection_free($this->handle);
            $this->closed = true;
        }

        $this->destroyed = true;
    }

    /**
     * @throws ZVecException On FFI error
     */
    public function schema(): string
    {
        $this->checkClosed();
        $ffi = self::ffi();
        $bufSize = self::SCHEMA_BUFFER_SIZE;
        while (true) {
            $buf = $ffi->new("char[$bufSize]");
            self::checkStatus($ffi->zvec_collection_schema($this->handle, $buf, $bufSize));
            $str = FFI::string($buf);
            if (strlen($str) < $bufSize - 1) {
                return $str;
            }
            $bufSize *= 2;
            if ($bufSize > self::MAX_STRING_BUFFER_SIZE) {
                throw new ZVecException('Schema string exceeds maximum buffer size of 1 MB');
            }
        }
    }

    /**
     * @throws ZVecException On FFI error
     */
    public function path(): string
    {
        $this->checkClosed();
        $ffi = self::ffi();
        $bufSize = self::PATH_BUFFER_SIZE;
        while (true) {
            $buf = $ffi->new("char[$bufSize]");
            self::checkStatus($ffi->zvec_collection_path($this->handle, $buf, $bufSize));
            $str = FFI::string($buf);
            if (strlen($str) < $bufSize - 1) {
                return $str;
            }
            $bufSize *= 2;
            if ($bufSize > self::MAX_STRING_BUFFER_SIZE) {
                throw new ZVecException('Path string exceeds maximum buffer size of 1 MB');
            }
        }
    }

    /**
     * @return array{read_only: bool, enable_mmap: bool, max_buffer_size: int}
     * @throws ZVecException On FFI error
     */
    public function options(): array
    {
        $this->checkClosed();
        $ffi = self::ffi();
        $readOnly = $ffi->new('int');
        $enableMmap = $ffi->new('int');
        $maxBufferSize = $ffi->new('uint32_t');
        self::checkStatus($ffi->zvec_collection_options($this->handle, FFI::addr($readOnly), FFI::addr($enableMmap), FFI::addr($maxBufferSize)));
        return [
            'read_only' => $readOnly->cdata !== 0,
            'enable_mmap' => $enableMmap->cdata !== 0,
            'max_buffer_size' => (int)$maxBufferSize->cdata,
        ];
    }

    /**
     * @param string $defaultExpr Default value expression for existing documents
     * @throws ZVecException On FFI error
     */
    public function addColumnInt64(string $name, bool $nullable = true, string $defaultExpr = '0', int $concurrency = 0): void
    {
        $this->checkClosed();
        self::checkStatus(self::ffi()->zvec_collection_add_column_int64($this->handle, $name, $nullable ? 1 : 0, $defaultExpr, $concurrency));
    }

    /**
     * @param string $defaultExpr Default value expression for existing documents
     * @throws ZVecException On FFI error
     */
    public function addColumnFloat(string $name, bool $nullable = true, string $defaultExpr = '0', int $concurrency = 0): void
    {
        $this->checkClosed();
        self::checkStatus(self::ffi()->zvec_collection_add_column_float($this->handle, $name, $nullable ? 1 : 0, $defaultExpr, $concurrency));
    }

    /**
     * @param string $defaultExpr Default value expression for existing documents
     * @throws ZVecException On FFI error
     */
    public function addColumnDouble(string $name, bool $nullable = true, string $defaultExpr = '0', int $concurrency = 0): void
    {
        $this->checkClosed();
        self::checkStatus(self::ffi()->zvec_collection_add_column_double($this->handle, $name, $nullable ? 1 : 0, $defaultExpr, $concurrency));
    }

    /**
     * @param string $defaultExpr Default value expression for existing documents
     * @throws ZVecException On FFI error
     */
    public function addColumnString(string $name, bool $nullable = true, string $defaultExpr = '', int $concurrency = 0): void
    {
        $this->checkClosed();
        self::checkStatus(self::ffi()->zvec_collection_add_column_string($this->handle, $name, $nullable ? 1 : 0, $defaultExpr, $concurrency));
    }

    /**
     * @param string $defaultExpr Default value expression for existing documents
     * @throws ZVecException On FFI error
     */
    public function addColumnBool(string $name, bool $nullable = true, string $defaultExpr = 'false', int $concurrency = 0): void
    {
        $this->checkClosed();
        self::checkStatus(self::ffi()->zvec_collection_add_column_bool($this->handle, $name, $nullable ? 1 : 0, $defaultExpr, $concurrency));
    }

    /**
     * @param string $defaultExpr Default value expression for existing documents
     * @throws ZVecException On FFI error
     */
    public function addColumnInt32(string $name, bool $nullable = true, string $defaultExpr = '0', int $concurrency = 0): void
    {
        $this->checkClosed();
        self::checkStatus(self::ffi()->zvec_collection_add_column_int32($this->handle, $name, $nullable ? 1 : 0, $defaultExpr, $concurrency));
    }

    /**
     * @param string $defaultExpr Default value expression for existing documents
     * @throws ZVecException On FFI error
     */
    public function addColumnUint32(string $name, bool $nullable = true, string $defaultExpr = '0', int $concurrency = 0): void
    {
        $this->checkClosed();
        self::checkStatus(self::ffi()->zvec_collection_add_column_uint32($this->handle, $name, $nullable ? 1 : 0, $defaultExpr, $concurrency));
    }

    /**
     * @param string $defaultExpr Default value expression for existing documents
     * @throws ZVecException On FFI error
     */
    public function addColumnUint64(string $name, bool $nullable = true, string $defaultExpr = '0', int $concurrency = 0): void
    {
        $this->checkClosed();
        self::checkStatus(self::ffi()->zvec_collection_add_column_uint64($this->handle, $name, $nullable ? 1 : 0, $defaultExpr, $concurrency));
    }

    /**
     * @throws ZVecException On FFI error
     */
    public function dropColumn(string $name): void
    {
        $this->checkClosed();
        self::checkStatus(self::ffi()->zvec_collection_drop_column($this->handle, $name));
    }

    /**
     * @throws ZVecException On FFI error
     */
    public function renameColumn(string $oldName, string $newName, int $concurrency = 0): void
    {
        $this->checkClosed();
        self::checkStatus(self::ffi()->zvec_collection_rename_column($this->handle, $oldName, $newName, $concurrency));
    }

    /**
     * Rename a column and/or change its data type. Rename and type change
     * in one call is not supported upstream; use two calls.
     *
     * @param string|null $newName New column name, or null to keep the current name
     * @param int|null $newDataType New data type (one of the scalar numeric
     *        TYPE_* constants), or null to keep the current type
     * @param bool|null $nullable New nullability; must be given explicitly
     *        when $newDataType is set
     * @throws ZVecException On FFI error, or when $newDataType is given
     *        without $nullable
     */
    public function alterColumn(string $columnName, ?string $newName = null, ?int $newDataType = null, ?bool $nullable = null, int $concurrency = 0): void
    {
        $this->checkClosed();

        if ($newDataType !== null && $nullable === null) {
            throw new ZVecException(
                'nullable must be explicitly specified when changing data type. '
                . 'Use alterColumn("name", newDataType: TYPE_FLOAT, nullable: true|false).'
            );
        }

        // Data type constants for alter column (scalar numeric only)
        // INT32 = 4, INT64 = 5, UINT32 = 6, UINT64 = 7, FLOAT = 8, DOUBLE = 9
        $dataType = $newDataType ?? 0; // 0 = UNDEFINED (no type change)
        $isNullable = $nullable === null ? 0 : ($nullable ? 1 : 0);
        $rename = $newName ?? '';

        self::checkStatus(self::ffi()->zvec_collection_alter_column($this->handle, $columnName, $rename, $dataType, $isNullable, $concurrency));
    }

    /**
     * @throws ZVecException On FFI error
     */
    public function dropIndex(string $fieldName): void
    {
        $this->checkClosed();
        self::checkStatus(self::ffi()->zvec_collection_drop_index($this->handle, $fieldName));
    }

    /**
     * Create an index using the unified IndexParams API.
     *
     * @throws ZVecException On FFI error
     */
    public function createIndex(string $fieldName, ZVecIndexParams $params, int $concurrency = 0): void
    {
        $this->checkClosed();
        self::checkStatus(self::ffi()->zvec_collection_create_index($this->handle, $fieldName, $params->getHandle(), $concurrency));
    }

    /** @deprecated Use createIndex() with ZVecIndexParams::forInvert() instead
     * @throws ZVecException On FFI error
     */
    public function createInvertIndex(string $fieldName, bool $enableRange = true, bool $enableWildcard = false): void
    {
        $this->createIndex($fieldName, ZVecIndexParams::forInvert($enableRange, $enableWildcard));
    }

    /** @deprecated Use createIndex() with ZVecIndexParams::forHnsw() instead
     * @throws ZVecException On FFI error
     */
    public function createHnswIndex(string $fieldName, int $metricType = ZVecSchema::METRIC_IP, int $m = self::DEFAULT_HNSW_M, int $efConstruction = self::DEFAULT_HNSW_EF_CONSTRUCTION, int $quantizeType = 0, int $concurrency = 0, bool $useContiguousMemory = false): void
    {
        trigger_error('createHnswIndex() is deprecated, use createIndex() with ZVecIndexParams::forHnsw() instead', E_USER_DEPRECATED);
        $this->createIndex($fieldName, ZVecIndexParams::forHnsw($metricType, $m, $efConstruction, $quantizeType, $useContiguousMemory), $concurrency);
    }

    /** @deprecated Use createIndex() with ZVecIndexParams::forHnswRabitq() instead
     * @throws ZVecException On FFI error
     */
    public function createHnswRabitqIndex(string $fieldName, int $metricType = ZVecSchema::METRIC_IP, int $totalBits = 7, int $numClusters = 16, int $m = self::DEFAULT_HNSW_M, int $efConstruction = self::DEFAULT_HNSW_EF_CONSTRUCTION, int $sampleCount = 0, int $concurrency = 0): void
    {
        trigger_error('createHnswRabitqIndex() is deprecated, use createIndex() with ZVecIndexParams::forHnswRabitq() instead', E_USER_DEPRECATED);
        $this->createIndex($fieldName, ZVecIndexParams::forHnswRabitq($metricType, $totalBits, $numClusters, $m, $efConstruction, $sampleCount), $concurrency);
    }

    /** @deprecated Use createIndex() with ZVecIndexParams::forFlat() instead
     * @throws ZVecException On FFI error
     */
    public function createFlatIndex(string $fieldName, int $metricType = ZVecSchema::METRIC_IP, int $quantizeType = 0, int $concurrency = 0): void
    {
        trigger_error('createFlatIndex() is deprecated, use createIndex() with ZVecIndexParams::forFlat() instead', E_USER_DEPRECATED);
        $this->createIndex($fieldName, ZVecIndexParams::forFlat($metricType, $quantizeType), $concurrency);
    }

    /** @deprecated Use createIndex() with ZVecIndexParams::forIvf() instead
     * @throws ZVecException On FFI error
     */
    public function createIvfIndex(string $fieldName, int $metricType = ZVecSchema::METRIC_IP, int $nList = 1024, int $nIters = 10, bool $useSoar = false, int $quantizeType = 0, int $concurrency = 0): void
    {
        trigger_error('createIvfIndex() is deprecated, use createIndex() with ZVecIndexParams::forIvf() instead', E_USER_DEPRECATED);
        $this->createIndex($fieldName, ZVecIndexParams::forIvf($metricType, $nList, $nIters, $useSoar, $quantizeType), $concurrency);
    }

    private function writeDocs(string $operation, ZVecDoc ...$docs): void
    {
        $this->checkClosed();
        $ffi = self::ffi();
        $count = count($docs);
        $arr = $ffi->new("zvec_doc_t[$count]");
        foreach ($docs as $i => $doc) {
            $arr[$i] = $doc->getHandle();
        }
        self::checkStatus($ffi->{"zvec_collection_{$operation}"}($this->handle, $arr, $count));
    }

    /**
     * @throws ZVecException On FFI error
     */
    public function insert(ZVecDoc ...$docs): void
    {
        $this->writeDocs('insert', ...$docs);
    }

    /**
     * @throws ZVecException On FFI error
     */
    public function upsert(ZVecDoc ...$docs): void
    {
        $this->writeDocs('upsert', ...$docs);
    }

    /**
     * @throws ZVecException On FFI error
     */
    public function update(ZVecDoc ...$docs): void
    {
        $this->writeDocs('update', ...$docs);
    }

    /**
     * @return array<int, array{pk: string, ok: bool, error: string|null}>
     */
    private function writeDocsBatch(string $operation, ZVecDoc ...$docs): array
    {
        $this->checkClosed();
        $ffi = self::ffi();
        $count = count($docs);
        $arr = $ffi->new("zvec_doc_t[$count]");
        foreach ($docs as $i => $doc) {
            $arr[$i] = $doc->getHandle();
        }

        $result = $ffi->new('zvec_batch_result_t');
        self::checkStatus($ffi->{"zvec_collection_{$operation}_batch"}($this->handle, $arr, $count, FFI::addr($result)));

        $results = [];
        for ($i = 0; $i < $result->count; $i++) {
            $results[] = [
                'pk' => FFI::string($result->doc_pks[$i]),
                'ok' => $result->codes[$i] === 0,
                'error' => $result->messages[$i] !== null ? FFI::string($result->messages[$i]) : null,
            ];
        }

        $ffi->zvec_batch_result_free(FFI::addr($result));
        return $results;
    }

    /**
     * @return array<int, array{pk: string, ok: bool, error: string|null}>
     * @throws ZVecException On FFI error
     */
    public function insertBatch(ZVecDoc ...$docs): array
    {
        return $this->writeDocsBatch('insert', ...$docs);
    }

    /**
     * @return array<int, array{pk: string, ok: bool, error: string|null}>
     * @throws ZVecException On FFI error
     */
    public function upsertBatch(ZVecDoc ...$docs): array
    {
        return $this->writeDocsBatch('upsert', ...$docs);
    }

    /**
     * @return array<int, array{pk: string, ok: bool, error: string|null}>
     * @throws ZVecException On FFI error
     */
    public function updateBatch(ZVecDoc ...$docs): array
    {
        return $this->writeDocsBatch('update', ...$docs);
    }

    /**
     * @throws ZVecException On FFI error
     */
    public function delete(string ...$pks): void
    {
        $this->checkClosed();
        if (empty($pks)) {
            throw new ZVecException('At least one PK is required');
        }
        $ffi = self::ffi();
        [$arr, $count, $cStrings] = self::toCStringArray($ffi, $pks);
        try {
            self::checkStatus($ffi->zvec_collection_delete($this->handle, $arr, $count));
        } finally {
            self::freeCStringArray($cStrings);
        }
    }

    /**
     * @throws ZVecException On FFI error
     */
    public function deleteByFilter(string $filter): void
    {
        $this->checkClosed();
        self::checkStatus(self::ffi()->zvec_collection_delete_by_filter($this->handle, $filter));
    }

    /**
     * Fetch documents by PK. Supported forms: variadic PK strings
     * (fetch('a', 'b')), an optional outputFields array after scalar PKs
     * (fetch('a', 'b', ['name']) or fetch('a', ['name'])), or a PK array with
     * optional outputFields (fetch(['a', 'b'], ['name'])). Pass
     * includeVector: false to omit vector data from the result.
     *
     * @return ZVecDoc[]
     * @param array<mixed>|string|bool ...$args
     * @throws ZVecException On FFI error or invalid arguments
     */
    public function fetch(array|string|bool ...$args): array
    {
        $this->checkClosed();
        $includeVector = $args['includeVector'] ?? true;
        unset($args['includeVector']);
        if (!is_bool($includeVector)) {
            throw new ZVecException('includeVector must be a bool');
        }
        if (empty($args)) {
            throw new ZVecException('At least one PK is required');
        }
        if (array_key_exists('pks', $args)) {
            throw new ZVecException('Named argument pks: is not supported — use fetch(\'pk1\', \'pk2\') or fetch([\'pk1\', \'pk2\'])');
        }
        if (isset($args[0]) && is_array($args[0])) {
            foreach ($args as $key => $_) {
                if (!is_int($key) && $key !== 'outputFields') {
                    throw new ZVecException(sprintf('Unknown named argument $%s — supported named arguments: outputFields, includeVector', $key));
                }
            }
            if (isset($args[1]) && array_key_exists('outputFields', $args)) {
                throw new ZVecException('outputFields passed both positionally and as a named argument');
            }
            if (count($args) > 2) {
                throw new ZVecException('Unexpected extra arguments: expected pks array and optional outputFields');
            }
            $pks = array_values($args[0]);
            $outputFields = $args[1] ?? $args['outputFields'] ?? null;
        } else {
            $hasNamedOutputFields = array_key_exists('outputFields', $args);
            $namedOutputFields = $args['outputFields'] ?? null;
            $positional = [];
            foreach ($args as $key => $value) {
                if ($key === 'outputFields') {
                    continue;
                }
                if (!is_int($key)) {
                    throw new ZVecException(sprintf('Unknown named argument $%s — supported named arguments: outputFields, includeVector', $key));
                }
                $positional[] = $value;
            }
            $arrayPositions = [];
            foreach ($positional as $i => $value) {
                if (is_array($value)) {
                    $arrayPositions[] = $i;
                }
            }
            if (count($arrayPositions) > 1) {
                throw new ZVecException('Only one outputFields array is allowed — supported forms: fetch(\'pk1\', \'pk2\', [\'name\']) or fetch([\'pk1\', \'pk2\'], [\'name\'])');
            }
            if (count($arrayPositions) === 1 && $hasNamedOutputFields) {
                throw new ZVecException('outputFields passed both positionally and as a named argument');
            }
            if (count($arrayPositions) === 1 && $arrayPositions[0] !== count($positional) - 1) {
                throw new ZVecException('The outputFields array must be the last positional argument — supported forms: fetch(\'pk1\', \'pk2\', [\'name\']) or fetch([\'pk1\', \'pk2\'], [\'name\'])');
            }
            $pks = [];
            $outputFields = $namedOutputFields;
            foreach ($positional as $value) {
                if (is_array($value)) {
                    $outputFields = $value;
                    continue;
                }
                $pks[] = $value;
            }
        }
        if (empty($pks)) {
            throw new ZVecException('At least one PK is required');
        }
        foreach ($pks as $pk) {
            if (!is_string($pk) || $pk === '') {
                throw new ZVecException('PKs must be non-empty strings');
            }
        }
        if ($outputFields !== null) {
            if (!is_array($outputFields)) {
                throw new ZVecException('outputFields must be an array of non-empty strings');
            }
            foreach ($outputFields as $field) {
                if (!is_string($field) || $field === '') {
                    throw new ZVecException('outputFields must contain only non-empty strings');
                }
            }
        }
        $ffi = self::ffi();
        [$arr, $count, $cStrings] = self::toCStringArray($ffi, $pks);
        [$ofArr, $ofCount, $ofCStrings] = self::toCStringArray($ffi, $outputFields ?? []);

        $result = $ffi->new('zvec_query_result_t');
        try {
            $status = $ffi->zvec_collection_fetch($this->handle, $arr, $count, $ofArr, $ofCount, $includeVector ? 1 : 0, FFI::addr($result));
            self::checkStatus($status);
        } finally {
            self::freeCStringArray($cStrings);
            self::freeCStringArray($ofCStrings);
        }

        return self::parseQueryResult($result);
    }

    /**
     * Iterate over every document in the collection.
     *
     * Unlike fetch() this needs no primary keys, and unlike queryByFilter() no
     * filter and no topk — it is the full-scan path, intended for export,
     * backup and migration. Memory use is constant regardless of collection
     * size.
     *
     *     foreach ($collection->iterDocs() as $pk => $doc) { ... }
     *
     * The scan runs over an isolated snapshot taken now, so later writes are
     * invisible to it. On a writable collection each call seals the current
     * writing segment, which may create a small segment.
     *
     * While the returned iterator is open, close(), destroy(), schema DDL and
     * optimize() throw ZVecException (FAILED_PRECONDITION); the iterator closes
     * itself when exhausted, so a completed foreach needs no cleanup.
     *
     * @param string[]|null $outputFields null = all scalar fields, [] = primary
     *                                    key only. Vector fields are not allowed
     *                                    here and are rejected upstream.
     * @param bool $includeVector Whether vector fields are returned
     *
     * @throws ZVecException On FFI error or when the collection is closed
     */
    public function iterDocs(?array $outputFields = null, bool $includeVector = true): ZVecDocIterator
    {
        $this->checkClosed();
        if ($outputFields !== null) {
            foreach ($outputFields as $field) {
                if (!is_string($field) || $field === '') {
                    throw new ZVecException('outputFields must contain only non-empty strings');
                }
            }
        }

        $ffi = self::ffi();
        [$ofArr, $ofCount, $ofCStrings] = self::toCStringArray($ffi, $outputFields ?? []);
        $out = $ffi->new('zvec_doc_iterator_t');
        try {
            self::checkStatus($ffi->zvec_collection_create_iterator(
                $this->handle,
                $outputFields === null ? 0 : 1,
                $ofArr,
                $ofCount,
                $includeVector ? 1 : 0,
                FFI::addr($out),
            ));
        } finally {
            self::freeCStringArray($ofCStrings);
            // toCStringArray() allocates the char*[N] array unmanaged but frees
            // only the strings, so release the array itself here.
            if ($ofArr !== null) {
                FFI::free($ofArr);
            }
        }

        return new ZVecDocIterator($this, $out);
    }

    /**
     * Index type: HNSW (Hierarchical Navigable Small World).
     *
     * Graph-based index optimized for high-dimensional vector search.
     * Supports FP32, FP16, INT8, and INT4 quantization.
     *
     * Value: 1 — matches zvec::IndexType::HNSW
     *
     * @see ZVecIndexParams::forHnsw()
     */
    public const INDEX_TYPE_HNSW = 1;

    /**
     * Index type: IVF (Inverted File).
     *
     * Partition-based index for large-scale vector search.
     * Supports FP32, FP16, INT8, and INT4 quantization.
     *
     * Value: 2 — matches zvec::IndexType::IVF
     *
     * @see ZVecIndexParams::forIvf()
     */
    public const INDEX_TYPE_IVF = 2;

    /**
     * Index type: FLAT (Brute Force).
     *
     * Exact search with no index structure. Use for small datasets
     * or when exact results are required.
     *
     * Value: 3 — matches zvec::IndexType::FLAT
     *
     * @see ZVecIndexParams::forFlat()
     */
    public const INDEX_TYPE_FLAT = 3;

    /**
     * Index type: HNSW-RaBitQ (HNSW + RaBitQ quantization).
     *
     * HNSW with RaBitQ (Randomized Bit Quantization) for
     * memory-efficient approximate search.
     *
     * Value: 4 — matches zvec::IndexType::HNSW_RABITQ
     *
     * @see ZVecIndexParams::forHnswRabitq()
     */
    public const INDEX_TYPE_HNSW_RABITQ = 4;

    /**
     * Index type: IVF partitioned index with RaBitQ quantization.
     *
     * Requires FP32 vectors, dimension 64–4095, metric L2/IP/COSINE, and a CPU
     * with AVX2+FMA or AVX-512. ARM64 works since zvec v0.8.1;
     * on any other CPU createIndex() fails with NOT_SUPPORTED.
     *
     * Value: 7 — matches zvec::IndexType::IVF_RABITQ
     *
     * @see ZVecIndexParams::forIvfRabitq()
     */
    public const INDEX_TYPE_IVF_RABITQ = 7;

    /**
     * Index type: Vamana (DiskANN).
     *
     * Disk-based graph index for large-scale vector search.
     * Recommended for datasets with 10,000+ documents.
     *
     * Value: 5 — matches zvec::IndexType::VAMANA
     *
     * @see ZVecIndexParams::forVamana()
     */
    public const INDEX_TYPE_VAMANA = 5;

    /**
     * Index type: DISKANN (DiskANN).
     *
     * Disk-based graph index, distinct from VAMANA (which is the in-memory
     * graph variant). Targets billion-scale corpora.
     *
     * Value: 6 — matches zvec::IndexType::DISKANN
     *
     * @see ZVecIndexParams::forDiskAnn()
     */
    public const INDEX_TYPE_DISKANN = 6;

    /**
     * Index type: INVERT (Inverted Index).
     *
     * Keyword-based inverted index for sparse vector search.
     *
     * Value: 10 — matches zvec::IndexType::INVERT
     *
     * @see ZVecIndexParams::forInvert()
     */
    public const INDEX_TYPE_INVERT = 10;

    /**
     * Query parameter preset: None (default).
     *
     * Uses index's default search parameters.
     *
     * Value: 0
     */
    public const QUERY_PARAM_NONE = 0;

    /**
     * Query parameter preset: HNSW.
     *
     * Enables HNSW-specific parameters (ef_search).
     *
     * Value: 1
     *
     * @see ZVecVectorQuery::setHnswEf()
     */
    public const QUERY_PARAM_HNSW = 1;

    /**
     * Query parameter preset: IVF.
     *
     * Enables IVF-specific parameters (nprobe).
     *
     * Value: 2
     *
     * @see ZVecVectorQuery::setIvfParams()
     */
    public const QUERY_PARAM_IVF = 2;

    /**
     * Query parameter preset: FLAT.
     *
     * No additional parameters beyond base query settings.
     *
     * Value: 3
     */
    public const QUERY_PARAM_FLAT = 3;

    /**
     * Query parameter preset: HNSW-RaBitQ.
     *
     * Enables HNSW-RaBitQ specific search parameters.
     *
     * Value: 4
     */
    public const QUERY_PARAM_HNSW_RABITQ = 4;

    /**
     * Query parameter preset: Vamana (DiskANN).
     *
     * Enables Vamana-specific search parameters.
     *
     * Value: 5
     */
    public const QUERY_PARAM_VAMANA = 5;

    /**
     * Query parameter preset: IVF-RaBitQ (nprobe).
     *
     * Enables IVF-RaBitQ-specific search parameters.
     *
     * Value: 7
     *
     * @see ZVecVectorQuery::setIvfRabitqParams()
     */
    public const QUERY_PARAM_IVF_RABITQ = 7;

    /**
     * Query parameter preset: FTS.
     *
     * Enables the FTS default boolean operator.
     *
     * Value: 11
     */
    public const QUERY_PARAM_FTS = 11;

    /**
     * Index type: FTS (Full-Text Search).
     *
     * Inverted index over a STRING column with tokenization, token filters and
     * optional stemming.
     *
     * Value: 11 — matches zvec::IndexType::FTS
     *
     * @see ZVecIndexParams::forFts()
     */
    public const INDEX_TYPE_FTS = 11;

    /** FTS default boolean operator: a document may contain any of the terms. */
    public const FTS_OPERATOR_OR = 'OR';

    /** FTS default boolean operator: a document must contain every term. */
    public const FTS_OPERATOR_AND = 'AND';

    /**
     * Query parameter preset: DiskANN.
     *
     * Enables DiskANN-specific search parameters (search list size).
     *
     * Value: 6
     */
    public const QUERY_PARAM_DISKANN = 6;

    /**
     * DiskANN I/O backend: synchronous pread() reads.
     *
     * Always used on macOS. On Linux it means neither io_uring nor libaio
     * could be loaded, so DiskANN disk reads are synchronous.
     *
     * Value: 0
     */
    public const IO_BACKEND_PREAD = 0;

    /**
     * DiskANN I/O backend: libaio.
     *
     * Loaded at runtime via dlopen(), so it depends on libaio being installed
     * on the host.
     *
     * Value: 1
     */
    public const IO_BACKEND_LIBAIO = 1;

    /**
     * DiskANN I/O backend: io_uring via raw kernel syscalls.
     *
     * Preferred on Linux; requires kernel 5.1+ and no extra dependency.
     *
     * Value: 2
     */
    public const IO_BACKEND_IO_URING = 2;

    /**
     * Log destination: Console (stderr).
     *
     * Writes log messages to standard error output.
     * Default log type when no explicit log destination is set.
     *
     * Value: 0
     *
     * @see ZVec::init()
     */
    public const LOG_CONSOLE = 0;

    /**
     * Log destination: File.
     *
     * Writes log messages to a file. Requires $logDir parameter
     * in ZVec::init().
     *
     * Value: 1
     *
     * @see ZVec::init()
     */
    public const LOG_FILE = 1;

    /**
     * Log level: Debug.
     *
     * Most verbose level. Includes all diagnostic messages.
     * Use during development or troubleshooting.
     *
     * Value: 0
     *
     * @see ZVec::init()
     */
    public const LOG_DEBUG = 0;

    /**
     * Log level: Info.
     *
     * General operational messages. Includes startup info,
     * configuration details, and normal operation events.
     *
     * Value: 1
     *
     * @see ZVec::init()
     */
    public const LOG_INFO = 1;

    /**
     * Log level: Warning.
     *
     * Non-critical issues that may require attention.
     * Default log level if not specified.
     *
     * Value: 2
     *
     * @see ZVec::init()
     */
    public const LOG_WARN = 2;

    /**
     * Log level: Error.
     *
     * Error conditions that prevent normal operation
     * but do not crash the process.
     *
     * Value: 3
     *
     * @see ZVec::init()
     */
    public const LOG_ERROR = 3;

    /**
     * Log level: Fatal.
     *
     * Critical errors that cause process termination.
     * Least verbose level.
     *
     * Value: 4
     *
     * @see ZVec::init()
     */
    public const LOG_FATAL = 4;

    /**
     * Default maximum buffer size: 64 MB.
     *
     * Used for internal I/O buffers during collection operations.
     *
     * Value: 67108864 (64 MB)
     */
    public const DEFAULT_MAX_BUFFER_SIZE = 67108864; // 64 MB

    /** zvec::StatusCode::FAILED_PRECONDITION — upstream refused the operation and changed nothing. */
    private const STATUS_FAILED_PRECONDITION = 5;

    /**
     * Schema buffer size: 8192 bytes.
     *
     * Fixed-size buffer for serialized schema strings.
     *
     * Value: 8192
     */
    public const SCHEMA_BUFFER_SIZE = 8192;

    /**
     * Path buffer size: 4096 bytes.
     *
     * Fixed-size buffer for collection path strings.
     *
     * Value: 4096
     */
    public const PATH_BUFFER_SIZE = 4096;

    /**
     * Maximum string buffer size: 1 MB.
     *
     * Upper bound for schema/stats string serialization.
     *
     * Value: 1048576 (1 MB)
     */
    public const MAX_STRING_BUFFER_SIZE = 1048576; // 1 MB max for schema/stats strings

    /**
     * Bytes per megabyte.
     *
     * Convenience constant for size conversions.
     *
     * Value: 1048576
     */
    public const BYTES_PER_MB = 1048576;

    /**
     * Radius used by resetRadiusThreshold() to overwrite a stale threshold
     * leaked into the thread-local Flat/IVF search context (issue #200).
     *
     * Maximum finite float (what upstream's reset_threshold() itself uses),
     * chosen over PHP_FLOAT_MAX: the latter overflows to inf in float32,
     * and it must survive every metric's denormalization (sign flip for
     * IP → -FLT_MAX, cosine `-= 1` → FLT_MAX) and filter nothing.
     *
     * Value: 3.4028235e38 (FLT_MAX)
     */
    public const RADIUS_THRESHOLD_RESET = 3.4028235e38;

    /**
     * Default HNSW parameter: M (max connections per node).
     *
     * Controls the trade-off between recall and memory usage.
     * Higher values improve recall but increase memory.
     *
     * Value: 50
     *
     * @see ZVecIndexParams::forHnsw()
     */
    public const DEFAULT_HNSW_M = 50;

    /**
     * Default HNSW parameter: efConstruction.
     *
     * Dynamic list size during index construction.
     * Higher values improve index quality at the cost
     * of longer build time.
     *
     * Value: 500
     *
     * @see ZVecIndexParams::forHnsw()
     */
    public const DEFAULT_HNSW_EF_CONSTRUCTION = 500;

    /**
     * Data type: 32-bit signed integer.
     *
     * Range: -2147483648 to 2147483647.
     * Supported in alterColumn() for scalar numeric changes.
     *
     * Value: 4 — matches zvec::DataType::INT32
     */
    public const TYPE_INT32 = 4;

    /**
     * Data type: 64-bit signed integer.
     *
     * Range: -9223372036854775808 to 9223372036854775807.
     * Default integer type for document fields.
     *
     * Value: 5 — matches zvec::DataType::INT64
     */
    public const TYPE_INT64 = 5;

    /**
     * Data type: 32-bit unsigned integer.
     *
     * Range: 0 to 4294967295.
     *
     * Value: 6 — matches zvec::DataType::UINT32
     */
    public const TYPE_UINT32 = 6;

    /**
     * Data type: 64-bit unsigned integer.
     *
     * Range: 0 to 18446744073709551615.
     *
     * Value: 7 — matches zvec::DataType::UINT64
     */
    public const TYPE_UINT64 = 7;

    /**
     * Data type: 32-bit float (IEEE 754).
     *
     * Single-precision floating point number.
     *
     * Value: 8 — matches zvec::DataType::FLOAT
     */
    public const TYPE_FLOAT = 8;

    /**
     * Data type: 64-bit double (IEEE 754).
     *
     * Double-precision floating point number.
     *
     * Value: 9 — matches zvec::DataType::DOUBLE
     */
    public const TYPE_DOUBLE = 9;

    /**
     * Data type: Boolean.
     *
     * True/false value.
     *
     * Value: 3 — matches zvec::DataType::BOOL
     */
    public const TYPE_BOOL = 3;

    /**
     * Vector type: 32-bit float vector.
     *
     * Most commonly used vector type for embeddings.
     * Each dimension is a 32-bit float (4 bytes).
     *
     * Value: 23 — matches zvec::DataType::VECTOR_FP32
     *
     * @see ZVecSchema::addVectorFp32()
     */
    public const TYPE_VECTOR_FP32 = 23;

    /**
     * Vector type: 64-bit float vector.
     *
     * Double-precision vector for higher accuracy.
     * Each dimension is a 64-bit double (8 bytes).
     *
     * Value: 24 — matches zvec::DataType::VECTOR_FP64
     *
     * @see ZVecSchema::addVectorFp64()
     */
    public const TYPE_VECTOR_FP64 = 24;

    /**
     * Vector type: 16-bit float vector (half precision).
     *
     * Memory-efficient vector type. Each dimension is
     * a 16-bit half-float (2 bytes).
     *
     * Value: 22 — matches zvec::DataType::VECTOR_FP16
     *
     * @see ZVecSchema::addVectorFp16()
     */
    public const TYPE_VECTOR_FP16 = 22;

    /**
     * Vector type: 4-bit integer vector.
     *
     * Highly compressed vector type. Each dimension is
     * a 4-bit integer (0.5 bytes). Maximum compression
     * with lowest precision.
     *
     * Value: 25 — matches zvec::DataType::VECTOR_INT4
     */
    public const TYPE_VECTOR_INT4 = 25;

    /**
     * Vector type: 8-bit integer vector.
     *
     * Compressed vector type. Each dimension is
     * an 8-bit integer (1 byte).
     *
     * Value: 26 — matches zvec::DataType::VECTOR_INT8
     *
     * @see ZVecSchema::addVectorInt8()
     */
    public const TYPE_VECTOR_INT8 = 26;

    /**
     * Vector type: 16-bit integer vector.
     *
     * Each dimension is a 16-bit integer (2 bytes).
     *
     * Value: 27 — matches zvec::DataType::VECTOR_INT16
     *
     * @see ZVecSchema::addVectorInt16()
     */
    public const TYPE_VECTOR_INT16 = 27;

    /**
     * Vector storage type: UINT8.
     *
     * Not a field type: only a storage type for the refiner's vectors.
     *
     * Value: 28 — matches zvec::DataType::VECTOR_UINT8
     *
     * @see ZVecIndexParams::setRefineStorage()
     */
    public const TYPE_VECTOR_UINT8 = 28;

    /**
     * Vector type: 32-bit binary vector.
     *
     * Binary vector with 32-bit packing.
     * Each dimension is a single bit.
     *
     * Value: 20 — matches zvec::DataType::VECTOR_BINARY32
     */
    public const TYPE_VECTOR_BINARY32 = 20;

    /**
     * Vector type: 64-bit binary vector.
     *
     * Binary vector with 64-bit packing.
     * Each dimension is a single bit.
     *
     * Value: 21 — matches zvec::DataType::VECTOR_BINARY64
     */
    public const TYPE_VECTOR_BINARY64 = 21;

    /**
     * Vector type: Sparse FP32 vector.
     *
     * Sparse representation storing only non-zero dimensions.
     * Uses (index, value) pairs.
     *
     * Value: 31 — matches zvec::DataType::SPARSE_VECTOR_FP32
     *
     * @see ZVecSchema::addSparseVectorFp32()
     */
    public const TYPE_SPARSE_VECTOR_FP32 = 31;

    /**
     * Vector type: Sparse FP16 vector.
     *
     * Sparse representation with half-precision values.
     *
     * Value: 30 — matches zvec::DataType::SPARSE_VECTOR_FP16
     *
     * @see ZVecSchema::addSparseVectorFp16()
     */
    public const TYPE_SPARSE_VECTOR_FP16 = 30;

    /**
     * Data type: Binary blob.
     *
     * Raw binary data field. Not a vector type.
     *
     * Value: 1 — matches zvec::DataType::BINARY
     *
     * @see ZVecSchema::addBinary()
     */
    public const TYPE_BINARY = 1;

    /**
     * Array type: String array.
     *
     * Multi-value field storing an array of strings.
     *
     * Value: 41 — matches zvec::DataType::ARRAY_STRING
     *
     * @see ZVecSchema::addArrayString()
     */
    public const TYPE_ARRAY_STRING = 41;

    /**
     * Array type: Boolean array.
     *
     * Multi-value field storing an array of booleans.
     *
     * Value: 42 — matches zvec::DataType::ARRAY_BOOL
     *
     * @see ZVecSchema::addArrayBool()
     */
    public const TYPE_ARRAY_BOOL = 42;

    /**
     * Array type: Int32 array.
     *
     * Multi-value field storing an array of 32-bit integers.
     *
     * Value: 43 — matches zvec::DataType::ARRAY_INT32
     *
     * @see ZVecSchema::addArrayInt32()
     */
    public const TYPE_ARRAY_INT32 = 43;

    /**
     * Array type: Int64 array.
     *
     * Multi-value field storing an array of 64-bit integers.
     *
     * Value: 44 — matches zvec::DataType::ARRAY_INT64
     *
     * @see ZVecSchema::addArrayInt64()
     */
    public const TYPE_ARRAY_INT64 = 44;

    /**
     * Array type: UInt32 array.
     *
     * Multi-value field storing an array of 32-bit unsigned integers.
     *
     * Value: 45 — matches zvec::DataType::ARRAY_UINT32
     *
     * @see ZVecSchema::addArrayUint32()
     */
    public const TYPE_ARRAY_UINT32 = 45;

    /**
     * Array type: UInt64 array.
     *
     * Multi-value field storing an array of 64-bit unsigned integers.
     *
     * Value: 46 — matches zvec::DataType::ARRAY_UINT64
     *
     * @see ZVecSchema::addArrayUint64()
     */
    public const TYPE_ARRAY_UINT64 = 46;

    /**
     * Array type: Float array.
     *
     * Multi-value field storing an array of 32-bit floats.
     *
     * Value: 47 — matches zvec::DataType::ARRAY_FLOAT
     *
     * @see ZVecSchema::addArrayFloat()
     */
    public const TYPE_ARRAY_FLOAT = 47;

    /**
     * Array type: Double array.
     *
     * Multi-value field storing an array of 64-bit doubles.
     *
     * Value: 48 — matches zvec::DataType::ARRAY_DOUBLE
     *
     * @see ZVecSchema::addArrayDouble()
     */
    public const TYPE_ARRAY_DOUBLE = 48;

    /**
     * Quantize type: Undefined (no quantization).
     *
     * No quantization applied. Full precision storage.
     *
     * Value: 0 — matches zvec::QuantizeType::UNDEFINED
     *
     * @see ZVecIndexParams::forHnsw()
     * @see ZVecIndexParams::forFlat()
     */
    public const QUANTIZE_UNDEFINED = 0;

    /**
     * Quantize type: FP16 (16-bit float).
     *
     * Reduces memory usage by 50% vs FP32 with
     * minimal accuracy loss. Supported on HNSW,
     * Flat, and IVF indexes.
     *
     * Value: 1 — matches zvec::QuantizeType::FP16
     *
     * @see ZVecIndexParams::forHnsw()
     * @see ZVecIndexParams::forFlat()
     */
    public const QUANTIZE_FP16 = 1;

    /**
     * Quantize type: INT8 (8-bit integer).
     *
     * 4x memory reduction vs FP32. Good trade-off
     * between compression and accuracy.
     *
     * Value: 2 — matches zvec::QuantizeType::INT8
     *
     * @see ZVecIndexParams::forHnsw()
     * @see ZVecIndexParams::forFlat()
     */
    public const QUANTIZE_INT8 = 2;

    /**
     * Quantize type: INT4 (4-bit integer).
     *
     * 8x memory reduction vs FP32. Highest compression
     * with the lowest accuracy.
     *
     * Value: 3 — matches zvec::QuantizeType::INT4
     *
     * @see ZVecIndexParams::forHnsw()
     * @see ZVecIndexParams::forFlat()
     */
    public const QUANTIZE_INT4 = 3;

    /**
     * Quantize type: RaBitQ (Randomized Bit Quantization).
     *
     * Specialized quantization for HNSW-RaBitQ index.
     * Provides good accuracy with significant memory reduction.
     *
     * Value: 4 — matches zvec::QuantizeType::RABITQ
     *
     * @see ZVecIndexParams::forHnswRabitq()
     */
    public const QUANTIZE_RABITQ = 4;

    /**
     * Quantize type: uniform UINT7 (one scale for all dimensions).
     *
     * Only for HNSW and Vamana with METRIC_L2. Recall depends on the data; it
     * drops when dimensions have very different ranges.
     *
     * Value: 5 — matches zvec::QuantizeType::UNIFORM_UINT7
     *
     * @see ZVecIndexParams::forHnsw()
     * @see ZVecIndexParams::forVamana()
     */
    public const QUANTIZE_UNIFORM_UINT7 = 5;

    /**
     * Quantize type: uniform UINT8 (one scale for all dimensions).
     *
     * Only for HNSW and Vamana with METRIC_L2. Recall depends on the data; it
     * drops when dimensions have very different ranges.
     *
     * Value: 6 — matches zvec::QuantizeType::UNIFORM_UINT8
     *
     * @see ZVecIndexParams::forHnsw()
     * @see ZVecIndexParams::forVamana()
     */
    public const QUANTIZE_UNIFORM_UINT8 = 6;

    /**
     * Quantize type: uniform UINT4 (one scale for all dimensions).
     *
     * Only for HNSW and Vamana with METRIC_L2. Recall depends on the data; it
     * drops when dimensions have very different ranges.
     *
     * Value: 7 — matches zvec::QuantizeType::UNIFORM_UINT4
     *
     * @see ZVecIndexParams::forHnsw()
     * @see ZVecIndexParams::forVamana()
     */
    public const QUANTIZE_UNIFORM_UINT4 = 7;

    /**
     * Quantize type: product quantization, optionally with a learned rotation (OPQ).
     *
     * Only for HNSW and IVF on FP32 fields with METRIC_L2, METRIC_IP or
     * METRIC_COSINE.
     *
     * Value: 8 — matches zvec::QuantizeType::PQ
     *
     * @see ZVecIndexParams::setPqParams()
     */
    public const QUANTIZE_PQ = 8;

    /**
     * Initialize the zvec library.
     *
     * Must be called once before any other ZVec operation.
     * Subsequent calls are no-ops (idempotent).
     *
     * @param int $logType Log destination. One of:
     *     LOG_CONSOLE (0) — stderr output
     *     LOG_FILE    (1) — file output (requires $logDir)
     * @param int $logLevel Log verbosity filter. One of:
     *     LOG_DEBUG (0) — all messages
     *     LOG_INFO  (1) — informational and above
     *     LOG_WARN  (2) — warnings and above (default)
     *     LOG_ERROR (3) — errors only
     *     LOG_FATAL (4) — fatal errors only
     * @param string|null $logDir Directory for log file output. Required when
     *     $logType is LOG_FILE. Directory must exist and be writable.
     * @param string|null $logBasename Log file name prefix (default: null — library uses "zvec" internally).
     *     Final name: {basename}.YYYY-MM-DD.N.log
     * @param int $logFileSize Maximum single log file size in bytes before
     *     rotation. 0 = unlimited rotation.
     * @param int $logOverdueDays Days after which old log files are auto-deleted.
     *     0 = no auto-deletion.
     * @param int $queryThreads Thread pool size for queries. 0 = auto-detect
     *     (uses hardware concurrency).
     * @param int $optimizeThreads Thread pool size for optimize operations.
     *     0 = auto-detect.
     * @param float $invertToForwardScanRatio Threshold controlling when the
     *     query planner switches from inverted index to forward scan.
     *     0.0 = use library default.
     * @param float $bruteForceByKeysRatio Threshold for brute-force vs indexed
     *     key lookup. 0.0 = use library default.
     * @param int $memoryLimitMb Memory limit for the collection cache in MB.
     *     0 = unlimited.
     * @param string|null $allowedBasePath Restrict database paths to this directory.
     *     All create/open calls will reject paths outside this tree. null = no restriction.
     * @param bool $verboseErrors When true, error messages include file and line information.
     * @param string|null $jiebaDictDir Directory with a custom jieba dictionary for
     *     full-text search. It must contain jieba.dict.utf8 and hmm_model.utf8.
     *     null = use the ZVEC_JIEBA_DICT_DIR environment variable when it is set,
     *     otherwise the dictionary embedded in zvec. The environment variable has
     *     priority over this option.
     * @param float|null $ftsBruteForceByKeysRatio Share of the documents, 0.0 to 1.0,
     *     up to which a full-text query with a filter checks the filtered documents
     *     one by one. null = use the library default; 0.0 is a real value.
     *
     * Like the other options, both take effect only on the first successful init()
     * in a process.
     *
     * @throws ZVecException On FFI initialization failure (e.g., shared library
     *     not found, GPU init failure), when $allowedBasePath or $jiebaDictDir does
     *     not exist, when $jiebaDictDir misses a file, or when
     *     $ftsBruteForceByKeysRatio is NAN or outside 0.0 to 1.0.
     */
    public static function init(
        int $logType = self::LOG_CONSOLE,
        int $logLevel = self::LOG_WARN,
        ?string $logDir = null,
        ?string $logBasename = null,
        int $logFileSize = 0,
        int $logOverdueDays = 0,
        int $queryThreads = 0,
        int $optimizeThreads = 0,
        float $invertToForwardScanRatio = 0.0,
        float $bruteForceByKeysRatio = 0.0,
        int $memoryLimitMb = 0,
        ?string $allowedBasePath = null,
        bool $verboseErrors = false,
        ?string $jiebaDictDir = null,
        ?float $ftsBruteForceByKeysRatio = null,
    ): void {
        self::$verboseErrors = $verboseErrors;

        if ($allowedBasePath !== null && !is_dir($allowedBasePath)) {
            throw new ZVecException("Allowed base path does not exist: {$allowedBasePath}");
        }

        // Validate before any FFI call. Upstream GlobalConfig::initialize() sets
        // its "initialized" flag *before* validating, so a value it rejects still
        // leaves the library marked initialized and every later init() silently
        // does nothing. NAN also passes the upstream range check.
        if ($ftsBruteForceByKeysRatio !== null
            && (is_nan($ftsBruteForceByKeysRatio) || $ftsBruteForceByKeysRatio < 0.0 || $ftsBruteForceByKeysRatio > 1.0)
        ) {
            // var_export(), not interpolation: a NAN would emit a PHP warning here.
            throw new ZVecException(sprintf(
                'ftsBruteForceByKeysRatio must be between 0 and 1, got: %s',
                var_export($ftsBruteForceByKeysRatio, true)
            ));
        }
        // A bad jieba folder is fatal: cppjieba calls abort() rather than
        // returning a Status, killing the process with exit code 134.
        if ($jiebaDictDir !== null) {
            if ($jiebaDictDir === '' || !is_dir($jiebaDictDir)) {
                throw new ZVecException("jiebaDictDir does not exist: {$jiebaDictDir}");
            }
            foreach (['jieba.dict.utf8', 'hmm_model.utf8'] as $file) {
                if (!is_file($jiebaDictDir . '/' . $file)) {
                    throw new ZVecException("jiebaDictDir is missing {$file}: {$jiebaDictDir}");
                }
            }
        }

        self::$allowedBasePath = $allowedBasePath;

        $ffi = self::ffi();

        $logConfig = $logType === self::LOG_FILE
            ? $ffi->zvec_log_config_create_file($logLevel, $logDir, $logBasename, $logFileSize, $logOverdueDays)
            : $ffi->zvec_log_config_create_console($logLevel);

        $configData = $ffi->zvec_config_data_create();
        $ffi->zvec_config_data_set_log_config($configData, $logConfig);

        if ($queryThreads > 0) {
            $ffi->zvec_config_data_set_query_thread_count($configData, $queryThreads);
        }
        if ($optimizeThreads > 0) {
            $ffi->zvec_config_data_set_optimize_thread_count($configData, $optimizeThreads);
        }
        if ($invertToForwardScanRatio > 0.0) {
            $ffi->zvec_config_data_set_invert_to_forward_scan_ratio($configData, $invertToForwardScanRatio);
        }
        if ($bruteForceByKeysRatio > 0.0) {
            $ffi->zvec_config_data_set_brute_force_by_keys_ratio($configData, $bruteForceByKeysRatio);
        }
        if ($memoryLimitMb > 0) {
            $ffi->zvec_config_data_set_memory_limit($configData, $memoryLimitMb * self::BYTES_PER_MB);
        }
        // null (not 0.0) means "keep the upstream default", because 0.0 is a real
        // value here that upstream accepts.
        if ($ftsBruteForceByKeysRatio !== null) {
            $ffi->zvec_config_data_set_fts_brute_force_by_keys_ratio($configData, $ftsBruteForceByKeysRatio);
        }
        if ($jiebaDictDir !== null) {
            $ffi->zvec_config_data_set_jieba_dict_dir($configData, $jiebaDictDir);
        }

        try {
            self::checkStatus($ffi->zvec_ffi_initialize($configData));
        } finally {
            $ffi->zvec_log_config_free($logConfig);
            $ffi->zvec_config_data_free($configData);
        }
    }

    /**
     * Check whether the zvec library has been initialized.
     *
     * @return bool true if init() was called successfully, false otherwise.
     * @throws ZVecException On FFI error
     */
    public static function isInitialized(): bool
    {
        return self::ffi()->zvec_ffi_is_initialized() !== 0;
    }

    /**
     * Effective process-wide FTS candidate-scanning ratio.
     *
     * Point at which an FTS query stops walking the posting lists and starts
     * checking candidates one by one. Separate from
     * $bruteForceByKeysRatio because scoring one FTS candidate costs more.
     * Upstream default is 0.05.
     *
     * @throws ZVecException On FFI error
     */
    public static function getFtsBruteForceByKeysRatio(): float
    {
        return self::ffi()->zvec_global_config_get_fts_brute_force_by_keys_ratio();
    }

    /**
     * Effective jieba dictionary directory used by the jieba FTS tokenizer.
     *
     * zvec embeds the default dictionary since v0.8.0. Lookup order is per-field
     * extraParams jieba_dict_dir, then the ZVEC_JIEBA_DICT_DIR environment
     * variable (ZVec::init(jiebaDictDir:) sets it when unset), then the
     * embedded default. Returns the configured directory or "embedded".
     *
     * @throws ZVecException On FFI error
     */
    public static function getJiebaDictDir(): string
    {
        $ffi = self::ffi();
        $bufSize = self::PATH_BUFFER_SIZE;
        while (true) {
            $buf = $ffi->new("char[$bufSize]");
            self::checkStatus($ffi->zvec_global_config_get_jieba_dict_dir($buf, $bufSize));
            $str = FFI::string($buf);
            if (strlen($str) < $bufSize - 1) {
                return $str;
            }
            $bufSize *= 2;
            if ($bufSize > self::MAX_STRING_BUFFER_SIZE) {
                throw new ZVecException('jiebaDictDir string exceeds maximum buffer size of 1 MB');
            }
        }
    }

    /**
     * Shut down the zvec library and release global resources.
     *
     * Idempotent — safe to call multiple times.
     * After shutdown, init() must be called again before any operations.
     *
     * @throws ZVecException On FFI shutdown error.
     */
    public static function shutdown(): void
    {
        self::ffi()->zvec_ffi_shutdown();
    }

    /**
     * @return array{code: int, message: ?string, file: ?string, line: int, function: ?string}
     * @throws ZVecException On FFI error
     */
    public static function getLastErrorDetails(): array
    {
        $ffi = self::ffi();
        $details = $ffi->new('zvec_error_details_t');
        $ffi->zvec_get_last_error_details(FFI::addr($details));
        $result = [
            'code' => $details->code,
            'message' => $details->message !== null ? FFI::string($details->message) : null,
            'file' => $details->file !== null ? FFI::string($details->file) : null,
            'line' => $details->line,
            'function' => $details->function !== null ? FFI::string($details->function) : null,
        ];

        if (!self::$verboseErrors) {
            $result['file'] = null;
            $result['line'] = 0;
            $result['function'] = null;
        }

        return $result;
    }

    /**
     * @throws ZVecException On FFI error
     */
    public static function clearError(): void
    {
        self::ffi()->zvec_clear_error();
    }

    /**
     * @throws ZVecException On FFI error
     */
    public static function getVersion(): string
    {
        return self::ffi()->zvec_get_version();
    }

    /**
     * @throws ZVecException On FFI error
     */
    public static function checkVersion(int $major, int $minor, int $patch): bool
    {
        return self::ffi()->zvec_check_version($major, $minor, $patch) !== 0;
    }

    /**
     * @throws ZVecException On FFI error
     */
    public static function getVersionMajor(): int
    {
        return self::ffi()->zvec_get_version_major();
    }

    /**
     * @throws ZVecException On FFI error
     */
    public static function getVersionMinor(): int
    {
        return self::ffi()->zvec_get_version_minor();
    }

    /**
     * @throws ZVecException On FFI error
     */
    public static function getVersionPatch(): int
    {
        return self::ffi()->zvec_get_version_patch();
    }

    /**
     * DiskANN I/O backend in use, one of the ZVec::IO_BACKEND_* constants.
     *
     * The choice is process-wide and resolved lazily on the first call, so
     * this works without ZVec::init(). Linux prefers io_uring, then libaio,
     * then falls back to synchronous pread(); macOS always uses pread.
     *
     * @throws ZVecException On FFI error
     */
    public static function getIoBackendType(): int
    {
        return self::ffi()->zvec_get_io_backend_type();
    }

    /**
     * Name of a ZVec::IO_BACKEND_* value, or "unknown" for anything else.
     *
     * @throws ZVecException On FFI error
     */
    public static function getIoBackendTypeName(int $type): string
    {
        return self::ffi()->zvec_get_io_backend_type_name($type);
    }

    /**
     * Human-readable description of the active I/O backend.
     *
     * On Linux the pread variant also explains how to install an async
     * backend, so this is the place to look when DiskANN reads seem slow.
     *
     * @throws ZVecException On FFI error
     */
    public static function getIoBackendDescription(): string
    {
        return self::ffi()->zvec_get_io_backend_description();
    }

    /**
     * Query using a native ZVecVectorQuery object.
     *
     * A query built with ZVecVectorQuery::fromId() carries no vector in its
     * native handle, so its vector is resolved here on every call.
     *
     * @return ZVecDoc[]
     * @throws ZVecException On FFI error
     */
    public function queryVector(ZVecVectorQuery $query): array
    {
        $this->checkClosed();

        $ffi = self::ffi();

        // fromId() carries no vector in the native handle, so resolve it here and
        // set it on the handle. Re-set on every call, so reusing one query object
        // always uses the document's current vector.
        if ($query->docId !== null) {
            if ($query->vector !== []) {
                throw new ZVecException('Cannot provide both docId and vector');
            }
            [$vector, $vectorType] = $this->fetchQueryVector($query->fieldName, $query->docId);
            $dim = count($vector);
            if ($vectorType === 'fp16') {
                throw new ZVecException(
                    "queryVector() with docId does not support FP16 field '{$query->fieldName}'; use queryById() instead"
                );
            }
            if ($vectorType === 'fp64') {
                $data = $ffi->new("double[$dim]");
                foreach ($vector as $i => $value) {
                    $data[$i] = (float)$value;
                }
                $ffi->zvec_vector_query_set_vector_fp64($query->getHandle(), $data, $dim);
            } else {
                // int8 travels the fp32 path, as it does in queryById().
                $data = $ffi->new("float[$dim]");
                foreach ($vector as $i => $value) {
                    $data[$i] = (float)$value;
                }
                $ffi->zvec_vector_query_set_vector_fp32($query->getHandle(), $data, $dim);
            }
        }

        $result = $ffi->new('zvec_query_result_t');
        $status = $ffi->zvec_collection_query_vector($this->handle, $query->getHandle(), FFI::addr($result));
        self::checkStatus($status);

        return self::parseQueryResult($result);
    }

    /**
     * Clear a stale radius threshold in the thread-local search context.
     *
     * Older zvec releases cached the threshold on a thread-local context
     * shared by every index of the same type, so one setRadius() > 0 query
     * made later radius-less queries on that thread return only the
     * radius-filtered subset (issue #200). Upstream zvec v0.9.0 no longer
     * leaks the threshold; this method stays as a harmless compatibility
     * helper. It runs a throwaway topk-1 query with a maximum radius that
     * overwrites any stale threshold with FLT_MAX; its result is discarded.
     *
     * Dense vector fields only: the purge query is always issued as a dense
     * fp32 vector; sparse fields cannot be purged through this method.
     *
     * @param float[]|int[] $vector The query vector of the leaking radius query
     * @throws ZVecException On FFI error
     */
    public function resetRadiusThreshold(string $fieldName, array $vector): void
    {
        $this->checkClosed();

        $query = new ZVecVectorQuery($fieldName, $vector);
        $query->setTopk(1)->setRadius(self::RADIUS_THRESHOLD_RESET);
        $this->queryVector($query);
    }

    /**
     * GroupBy query using a native ZVecGroupByVectorQuery object.
     *
     * @return array<array{group_value: string, docs: ZVecDoc[]}>
     * @throws ZVecException On FFI error
     */
    public function groupByVectorQuery(ZVecGroupByVectorQuery $query): array
    {
        $this->checkClosed();

        $ffi = self::ffi();
        $result = $ffi->new('zvec_group_results_t');
        $status = $ffi->zvec_collection_group_by_query_vector($this->handle, $query->getHandle(), FFI::addr($result));
        self::checkStatus($status);

        return self::parseGroupResult($result);
    }

    /**
     * Resolve query parameters from explicit arguments or ZVecVectorQuery object.
     *
     * @return array{
     *     fieldName: string,
     *     queryVector: float[],
     *     topk: int,
     *     includeVector: bool,
     *     filter: ?string,
     *     outputFields: ?string[],
     *     queryParamType: int,
     *     hnswEf: int,
     *     ivfNprobe: int,
     *     radius: float,
     *     isLinear: bool,
     *     isUsingRefiner: bool,
     *     useFp64: bool
     * }
     * @param float[] $queryVector
     * @param string[]|null $outputFields
     */
    private function resolveQueryParams(
        string|ZVecVectorQuery $fieldName,
        array $queryVector = [],
        int $topk = 10,
        bool $includeVector = false,
        ?string $filter = null,
        ?array $outputFields = null,
        int $queryParamType = self::QUERY_PARAM_NONE,
        int $hnswEf = 200,
        int $ivfNprobe = 10,
        float $radius = 0.0,
        bool $isLinear = false,
        bool $isUsingRefiner = false,
    ): array {
        $useFp64 = false;
        $docId = $fieldName instanceof ZVecVectorQuery ? $fieldName->docId : null;

        if ($fieldName instanceof ZVecVectorQuery) {
            $vq = $fieldName;
            $fieldName = $vq->fieldName;
            $queryVector = $vq->vector;
            $queryParamType = $vq->queryParamType;
            $hnswEf = $vq->hnswEf;
            $ivfNprobe = $vq->ivfNprobe;
            $radius = $vq->radius;
            $isLinear = $vq->isLinear;
            $isUsingRefiner = $vq->isUsingRefiner;
            $topk = $vq->topk ?? $topk;
            $includeVector = $vq->includeVector ?? $includeVector;
            $filter = $vq->filter ?? $filter;
            $useFp64 = $vq->useFp64;
        }

        if ($topk <= 0) {
            throw new ZVecException("topk must be a positive integer, got: {$topk}");
        }
        if ($fieldName === '') {
            throw new ZVecException('Field name must not be empty');
        }

        // Resolved here rather than in the caller so that invalid input fails
        // before any I/O. The fetched vector is deliberately NOT written back
        // into $vq: the query object stays reusable, and if the document changes
        // the next call must see the new vector.
        if ($docId !== null) {
            if ($queryVector !== []) {
                throw new ZVecException('Cannot provide both docId and vector');
            }
            [$queryVector, $vectorType] = $this->fetchQueryVector($fieldName, $docId);
            if ($vectorType === 'fp16') {
                throw new ZVecException(
                    "query() with docId does not support FP16 field '$fieldName'; use queryById() instead"
                );
            }
            if ($vectorType === 'fp64') {
                $useFp64 = true;
            }
        }

        return [
            'fieldName' => $fieldName,
            'queryVector' => $queryVector,
            'topk' => $topk,
            'includeVector' => $includeVector,
            'filter' => $filter,
            'outputFields' => $outputFields,
            'queryParamType' => $queryParamType,
            'hnswEf' => $hnswEf,
            'ivfNprobe' => $ivfNprobe,
            'radius' => $radius,
            'isLinear' => $isLinear,
            'isUsingRefiner' => $isUsingRefiner,
            'useFp64' => $useFp64,
        ];
    }

    /**
     * Execute FP32 vector query via FFI.
     *
     * @param float[] $queryVector
     * @param string[]|null $outputFields
     * @return ZVecDoc[]
     */
    private function executeQuery(
        string $fieldName,
        array $queryVector,
        int $topk,
        bool $includeVector,
        ?string $filter,
        ?array $outputFields,
        int $queryParamType,
        int $hnswEf,
        int $ivfNprobe,
        float $radius,
        bool $isLinear,
        bool $isUsingRefiner,
    ): array {
        $ffi = self::ffi();
        $dim = count($queryVector);
        $vecData = $ffi->new("float[$dim]");
        foreach ($queryVector as $i => $v) {
            $vecData[$i] = $v;
        }

        $result = $ffi->new('zvec_query_result_t');

        $ofCStrings = [];
        try {
            $ofArr = null;
            $ofCount = -1;
            if ($outputFields !== null || $queryParamType !== self::QUERY_PARAM_NONE) {
                if ($outputFields !== null) {
                    [$ofArr, $ofCount, $ofCStrings] = self::toCStringArray($ffi, $outputFields);
                }

                $status = $ffi->zvec_collection_query_ex(
                    $this->handle,
                    $fieldName,
                    $vecData,
                    $dim,
                    $topk,
                    $includeVector ? 1 : 0,
                    $filter ?? '',
                    $ofArr,
                    $ofCount,
                    $queryParamType,
                    $hnswEf,
                    $ivfNprobe,
                    $radius,
                    $isLinear ? 1 : 0,
                    $isUsingRefiner ? 1 : 0,
                    FFI::addr($result)
                );
            } else {
                $status = $ffi->zvec_collection_query(
                    $this->handle,
                    $fieldName,
                    $vecData,
                    $dim,
                    $topk,
                    $includeVector ? 1 : 0,
                    $filter ?? '',
                    FFI::addr($result)
                );
            }
            self::checkStatus($status);
        } finally {
            self::freeCStringArray($ofCStrings);
        }

        return self::parseQueryResult($result);
    }

    /**
     * Execute FP64 vector query via FFI.
     *
     * @param float[] $queryVector
     * @param string[]|null $outputFields
     * @return ZVecDoc[]
     */
    private function executeQueryFp64(
        string $fieldName,
        array $queryVector,
        int $topk,
        bool $includeVector,
        ?string $filter,
        ?array $outputFields,
        int $queryParamType,
        int $hnswEf,
        int $ivfNprobe,
        float $radius,
        bool $isLinear,
        bool $isUsingRefiner,
    ): array {
        $ffi = self::ffi();
        $dim = count($queryVector);
        $vecData = $ffi->new("double[$dim]");
        foreach ($queryVector as $i => $v) {
            $vecData[$i] = $v;
        }

        $result = $ffi->new('zvec_query_result_t');

        $ofCStrings = [];
        try {
            $ofArr = null;
            $ofCount = -1;
            if ($outputFields !== null || $queryParamType !== self::QUERY_PARAM_NONE) {
                if ($outputFields !== null) {
                    [$ofArr, $ofCount, $ofCStrings] = self::toCStringArray($ffi, $outputFields);
                }

                $status = $ffi->zvec_collection_query_fp64_ex(
                    $this->handle,
                    $fieldName,
                    $vecData,
                    $dim,
                    $topk,
                    $includeVector ? 1 : 0,
                    $filter ?? '',
                    $ofArr,
                    $ofCount,
                    $queryParamType,
                    $hnswEf,
                    $ivfNprobe,
                    $radius,
                    $isLinear ? 1 : 0,
                    $isUsingRefiner ? 1 : 0,
                    FFI::addr($result)
                );
            } else {
                $status = $ffi->zvec_collection_query_fp64(
                    $this->handle,
                    $fieldName,
                    $vecData,
                    $dim,
                    $topk,
                    $includeVector ? 1 : 0,
                    $filter ?? '',
                    FFI::addr($result)
                );
            }
            self::checkStatus($status);
        } finally {
            self::freeCStringArray($ofCStrings);
        }

        return self::parseQueryResult($result);
    }

    /**
     * Execute FP16 vector query via FFI.
     *
     * @param int[] $queryVector
     * @param string[]|null $outputFields
     * @return ZVecDoc[]
     */
    private function executeQueryFp16(
        string $fieldName,
        array $queryVector,
        int $topk,
        bool $includeVector,
        ?string $filter,
        ?array $outputFields,
        int $queryParamType,
        int $hnswEf,
        int $ivfNprobe,
        float $radius,
        bool $isLinear,
        bool $isUsingRefiner,
    ): array {
        $ffi = self::ffi();
        $dim = count($queryVector);
        $vecData = $ffi->new("uint16_t[$dim]");
        foreach ($queryVector as $i => $v) {
            $vecData[$i] = $v;
        }

        $result = $ffi->new('zvec_query_result_t');

        $ofCStrings = [];
        try {
            $ofArr = null;
            $ofCount = -1;
            if ($outputFields !== null || $queryParamType !== self::QUERY_PARAM_NONE) {
                if ($outputFields !== null) {
                    [$ofArr, $ofCount, $ofCStrings] = self::toCStringArray($ffi, $outputFields);
                }

                $status = $ffi->zvec_collection_query_fp16_ex(
                    $this->handle,
                    $fieldName,
                    $vecData,
                    $dim,
                    $topk,
                    $includeVector ? 1 : 0,
                    $filter ?? '',
                    $ofArr,
                    $ofCount,
                    $queryParamType,
                    $hnswEf,
                    $ivfNprobe,
                    $radius,
                    $isLinear ? 1 : 0,
                    $isUsingRefiner ? 1 : 0,
                    FFI::addr($result)
                );
            } else {
                $status = $ffi->zvec_collection_query_fp16(
                    $this->handle,
                    $fieldName,
                    $vecData,
                    $dim,
                    $topk,
                    $includeVector ? 1 : 0,
                    $filter ?? '',
                    FFI::addr($result)
                );
            }
            self::checkStatus($status);
        } finally {
            self::freeCStringArray($ofCStrings);
        }

        return self::parseQueryResult($result);
    }

    /**
     * @param string|ZVecVectorQuery $fieldName Vector field name, or a
     *        pre-built query object whose vector and settings are used
     *        instead of $queryVector and the matching parameters
     * @param float[] $queryVector Query vector; ignored when $fieldName is
     *        a ZVecVectorQuery object
     * @param int $topk Number of results to return; must be positive
     * @param string|null $filter Optional filter expression
     * @param string[]|null $outputFields Fields to include in results
     * @param float $radius Range threshold for the metric and index. Values <= 0 disable filtering. See ZVecVectorQuery::setRadius().
     *        Ignored when $fieldName is a ZVecVectorQuery.
     * @return ($reranker is null ? ZVecDoc[] : ZVecRerankedDoc[]) Result documents; when the
     *        deprecated $reranker parameter is set, ZVecRerankedDoc[]
     *        results from queryWithReranker()
     * @throws ZVecException On FFI error
     * @deprecated Use queryWithReranker() when passing a $reranker. The $reranker parameter is deprecated.
     */
    public function query(
        string|ZVecVectorQuery $fieldName,
        array $queryVector = [],
        int $topk = 10,
        bool $includeVector = false,
        ?string $filter = null,
        ?array $outputFields = null,
        int $queryParamType = self::QUERY_PARAM_NONE,
        int $hnswEf = 200,
        int $ivfNprobe = 10,
        float $radius = 0.0,
        bool $isLinear = false,
        bool $isUsingRefiner = false,
        ?ZVecReRanker $reranker = null
    ): array {
        if ($reranker !== null) {
            trigger_error(
                'query(): Passing $reranker is deprecated. Use queryWithReranker() instead.',
                E_USER_DEPRECATED
            );
            return $this->queryWithReranker(
                fieldName: $fieldName,
                queryVector: $queryVector,
                topk: $topk,
                includeVector: $includeVector,
                filter: $filter,
                outputFields: $outputFields,
                queryParamType: $queryParamType,
                hnswEf: $hnswEf,
                ivfNprobe: $ivfNprobe,
                radius: $radius,
                isLinear: $isLinear,
                isUsingRefiner: $isUsingRefiner,
                reranker: $reranker
            );
        }

        $this->checkClosed();

        // A sparse query has no dense vector to hand to the scalar path, which
        // would fail on an empty float buffer. The native query object already
        // carries the sparse clause, so run it through the vector path instead
        // rather than duplicating the sparse marshalling here.
        if ($fieldName instanceof ZVecVectorQuery && $fieldName->sparseIndices !== []) {
            $fieldName->setTopk($topk);
            if ($filter !== null) {
                $fieldName->setFilter($filter);
            }
            if ($includeVector) {
                $fieldName->setIncludeVector(true);
            }
            if ($outputFields !== null) {
                $fieldName->setOutputFields($outputFields);
            }
            return $this->queryVector($fieldName);
        }

        $params = $this->resolveQueryParams(
            $fieldName,
            $queryVector,
            $topk,
            $includeVector,
            $filter,
            $outputFields,
            $queryParamType,
            $hnswEf,
            $ivfNprobe,
            $radius,
            $isLinear,
            $isUsingRefiner
        );

        if ($params['useFp64']) {
            return $this->executeQueryFp64(
                $params['fieldName'],
                $params['queryVector'],
                $params['topk'],
                $params['includeVector'],
                $params['filter'],
                $params['outputFields'],
                $params['queryParamType'],
                $params['hnswEf'],
                $params['ivfNprobe'],
                $params['radius'],
                $params['isLinear'],
                $params['isUsingRefiner']
            );
        }

        return $this->executeQuery(
            $params['fieldName'],
            $params['queryVector'],
            $params['topk'],
            $params['includeVector'],
            $params['filter'],
            $params['outputFields'],
            $params['queryParamType'],
            $params['hnswEf'],
            $params['ivfNprobe'],
            $params['radius'],
            $params['isLinear'],
            $params['isUsingRefiner']
        );
    }

    /**
     * @param int[] $queryVector Half-precision bit patterns, for example 0x3C00 for 1.0
     * @param string[]|null $outputFields Fields to include in results
     * @param int $queryParamType Query parameter type (QUERY_PARAM_NONE, QUERY_PARAM_HNSW, etc.)
     * @param float $radius Range threshold for the metric and index. Values <= 0 disable filtering. See ZVecVectorQuery::setRadius().
     * @return ZVecDoc[]
     * @throws ZVecException On FFI error
     */
    public function queryFp16(
        string $fieldName,
        array $queryVector,
        int $topk = 10,
        bool $includeVector = false,
        ?string $filter = null,
        ?array $outputFields = null,
        int $queryParamType = self::QUERY_PARAM_NONE,
        int $hnswEf = 200,
        int $ivfNprobe = 10,
        float $radius = 0.0,
        bool $isLinear = false,
        bool $isUsingRefiner = false
    ): array {
        $this->checkClosed();
        if ($topk <= 0) {
            throw new ZVecException("topk must be a positive integer, got: {$topk}");
        }
        if ($fieldName === '') {
            throw new ZVecException('Field name must not be empty');
        }

        return $this->executeQueryFp16(
            $fieldName,
            $queryVector,
            $topk,
            $includeVector,
            $filter,
            $outputFields,
            $queryParamType,
            $hnswEf,
            $ivfNprobe,
            $radius,
            $isLinear,
            $isUsingRefiner
        );
    }

    /**
     * @param float[] $queryVector
     * @param string[]|null $outputFields
     * @param float $radius Range threshold for the metric and index. Values <= 0 disable filtering. See ZVecVectorQuery::setRadius().
     * @return ($reranker is null ? ZVecDoc[] : ZVecRerankedDoc[]) Result documents; when the
     *        deprecated $reranker parameter is set, ZVecRerankedDoc[]
     *        results from queryWithRerankerFp64()
     * @throws ZVecException On FFI error
     * @deprecated Use queryWithReranker() when passing a $reranker. The $reranker parameter is deprecated.
     */
    public function queryFp64(
        string $fieldName,
        array $queryVector,
        int $topk = 10,
        bool $includeVector = false,
        ?string $filter = null,
        ?array $outputFields = null,
        int $queryParamType = self::QUERY_PARAM_NONE,
        int $hnswEf = 200,
        int $ivfNprobe = 10,
        float $radius = 0.0,
        bool $isLinear = false,
        bool $isUsingRefiner = false,
        ?ZVecReRanker $reranker = null
    ): array {
        if ($reranker !== null) {
            trigger_error(
                'queryFp64(): Passing $reranker is deprecated. Use queryWithReranker() instead.',
                E_USER_DEPRECATED
            );
            return $this->queryWithRerankerFp64(
                fieldName: $fieldName,
                queryVector: $queryVector,
                topk: $topk,
                includeVector: $includeVector,
                filter: $filter,
                outputFields: $outputFields,
                queryParamType: $queryParamType,
                hnswEf: $hnswEf,
                ivfNprobe: $ivfNprobe,
                radius: $radius,
                isLinear: $isLinear,
                isUsingRefiner: $isUsingRefiner,
                reranker: $reranker
            );
        }

        $this->checkClosed();

        if ($topk <= 0) {
            throw new ZVecException("topk must be a positive integer, got: {$topk}");
        }
        if ($fieldName === '') {
            throw new ZVecException('Field name must not be empty');
        }

        return $this->executeQueryFp64(
            $fieldName,
            $queryVector,
            $topk,
            $includeVector,
            $filter,
            $outputFields,
            $queryParamType,
            $hnswEf,
            $ivfNprobe,
            $radius,
            $isLinear,
            $isUsingRefiner
        );
    }

    /**
     * Two-stage retrieval: fetch candidates then rerank to top results.
     *
     * @param float[] $queryVector
     * @param string[]|null $outputFields
     * @param float $radius Range threshold for the metric and index. Values <= 0 disable filtering. See ZVecVectorQuery::setRadius().
     *        Ignored when $fieldName is a ZVecVectorQuery.
     * @return ZVecRerankedDoc[] Reranked results sorted by combined score
     * @throws ZVecException On FFI error
     */
    public function queryWithReranker(
        string|ZVecVectorQuery $fieldName,
        array $queryVector = [],
        int $topk = 10,
        bool $includeVector = false,
        ?string $filter = null,
        ?array $outputFields = null,
        int $queryParamType = self::QUERY_PARAM_NONE,
        int $hnswEf = 200,
        int $ivfNprobe = 10,
        float $radius = 0.0,
        bool $isLinear = false,
        bool $isUsingRefiner = false,
        ?ZVecReRanker $reranker = null
    ): array {
        $this->checkClosed();
        if ($reranker === null) {
            throw new ZVecException('queryWithReranker() requires a $reranker argument');
        }

        $params = $this->resolveQueryParams(
            $fieldName,
            $queryVector,
            $topk,
            $includeVector,
            $filter,
            $outputFields,
            $queryParamType,
            $hnswEf,
            $ivfNprobe,
            $radius,
            $isLinear,
            $isUsingRefiner
        );

        // Fetch more results for two-stage retrieval
        $fetchTopk = max($params['topk'] * 2, 100);

        if ($params['useFp64']) {
            $docs = $this->executeQueryFp64(
                $params['fieldName'],
                $params['queryVector'],
                $fetchTopk,
                $params['includeVector'],
                $params['filter'],
                $params['outputFields'],
                $params['queryParamType'],
                $params['hnswEf'],
                $params['ivfNprobe'],
                $params['radius'],
                $params['isLinear'],
                $params['isUsingRefiner']
            );
        } else {
            $docs = $this->executeQuery(
                $params['fieldName'],
                $params['queryVector'],
                $fetchTopk,
                $params['includeVector'],
                $params['filter'],
                $params['outputFields'],
                $params['queryParamType'],
                $params['hnswEf'],
                $params['ivfNprobe'],
                $params['radius'],
                $params['isLinear'],
                $params['isUsingRefiner']
            );
        }

        $queryResults = [$params['fieldName'] => $docs];
        return $reranker->rerank($queryResults);
    }

    /**
     * Two-stage retrieval for FP64 vectors.
     *
     * @param float[] $queryVector
     * @param string[]|null $outputFields
     * @return ZVecRerankedDoc[] Reranked results sorted by combined score
     */
    private function queryWithRerankerFp64(
        string $fieldName,
        array $queryVector,
        int $topk = 10,
        bool $includeVector = false,
        ?string $filter = null,
        ?array $outputFields = null,
        int $queryParamType = self::QUERY_PARAM_NONE,
        int $hnswEf = 200,
        int $ivfNprobe = 10,
        float $radius = 0.0,
        bool $isLinear = false,
        bool $isUsingRefiner = false,
        ?ZVecReRanker $reranker = null
    ): array {
        $this->checkClosed();
        if ($reranker === null) {
            throw new ZVecException('queryWithRerankerFp64() requires a $reranker argument');
        }
        if ($topk <= 0) {
            throw new ZVecException("topk must be a positive integer, got: {$topk}");
        }
        if ($fieldName === '') {
            throw new ZVecException('Field name must not be empty');
        }

        $fetchTopk = max($topk * 2, 100);

        $docs = $this->executeQueryFp64(
            $fieldName,
            $queryVector,
            $fetchTopk,
            $includeVector,
            $filter,
            $outputFields,
            $queryParamType,
            $hnswEf,
            $ivfNprobe,
            $radius,
            $isLinear,
            $isUsingRefiner
        );

        $queryResults = [$fieldName => $docs];
        return $reranker->rerank($queryResults);
    }

    /**
     * Multi-vector query - search across multiple vector fields simultaneously.
     *
     * Executes queries against multiple vector fields and merges results using
     * a reranker algorithm (RRF or Weighted). This enables hybrid search scenarios
     * like combining dense and sparse embeddings, or fusing multiple embedding types.
     *
     * @param ZVecVectorQuery[] $vectorQueries Array of vector queries, one per field
     * @param ZVecReRanker $reranker Reranker for merging results (required)
     * @param int $topk Number of top results to return after reranking
     * @param string|null $filter Optional filter expression applied to all queries
     * @param string[]|null $outputFields Fields to include in returned documents
     * @return ZVecRerankedDoc[] Reranked results sorted by combined score
     * @throws ZVecException On FFI error
     */
    public function queryMulti(
        array $vectorQueries,
        ZVecReRanker $reranker,
        int $topk = 10,
        ?string $filter = null,
        ?array $outputFields = null
    ): array {
        $this->checkClosed();

        if (empty($vectorQueries)) {
            throw new ZVecException("At least one vector query is required");
        }

        // Execute each vector query individually
        $queryResults = [];
        foreach ($vectorQueries as $vq) {
            if (!($vq instanceof ZVecVectorQuery)) {
                throw new ZVecException("All queries must be ZVecVectorQuery instances");
            }
            // An FTS sub-query has no vector, and this path builds a float buffer
            // from it -- it used to fail with "Cannot instantiate FFI\CData of
            // zero size". That is not a usable error, and the fix is not here.
            if ($vq->vector === [] && ($vq->ftsQueryString !== null || $vq->ftsMatchString !== null)) {
                throw new ZVecException(
                    'queryMulti() cannot run FTS sub-queries; use multiQuery() for hybrid FTS + vector search'
                );
            }

            // For multi-vector, fetch more candidates to give reranker enough data
            $fetchTopk = max($topk * 2, 100);

            $docs = $this->query(
                fieldName: $vq,
                queryVector: [],
                topk: $fetchTopk,
                includeVector: false,
                filter: $filter,
                outputFields: $outputFields,
                queryParamType: $vq->queryParamType,
                hnswEf: $vq->hnswEf,
                ivfNprobe: $vq->ivfNprobe,
                radius: $vq->radius,
                isLinear: $vq->isLinear,
                isUsingRefiner: $vq->isUsingRefiner,
                reranker: null // Don't rerank individual queries
            );

            // Keyed by field name, so a second query on the same field would
            // silently replace the first one's results. Upstream allows
            // duplicate field names; multiQuery() handles that case.
            if (array_key_exists($vq->fieldName, $queryResults)) {
                throw new ZVecException(
                    "queryMulti() got two sub-queries on field '{$vq->fieldName}'; use multiQuery() instead"
                );
            }
            $queryResults[$vq->fieldName] = $docs;
        }

        // Apply reranker to merge results
        return $reranker->rerank($queryResults);
    }
    /**
     * Hybrid search across several fields, with the fusion done in C++.
     *
     * Unlike {@see queryMulti()}, which runs each sub-query separately through
     * the legacy scalar path and fuses in PHP, this builds one upstream
     * MultiQuery. That is what makes hybrid dense + full-text possible: an FTS
     * sub-query has no vector, and the scalar path could not carry it at all
     * (it crashed trying to allocate a zero-length float buffer).
     *
     *     $docs = $collection->multiQuery(
     *         [
     *             (new ZVecVectorQuery('body', []))->setFts('body', 'fox'),
     *             new ZVecVectorQuery('embedding', $queryVector),
     *         ],
     *         new ZVecRrfReRanker(),
     *         topk: 10,
     *     );
     *
     * $numCandidates is how many hits each sub-query contributes before fusion.
     * Leave it null to use a value derived from $topk. Bigger values mean
     * better recall and more work.
     *
     * **The fused score is in $doc->getScore(), and it is not comparable with
     * queryMulti().** Upstream normalises weighted fusion per field with atan
     * rather than min-max, so the numbers differ from ZVecWeightedReRanker even
     * for the same inputs. RRF is the same 1/(k + rank + 1) in both.
     *
     * The reranker is used for its parameters only, not for its PHP logic —
     * except ZVecRrfReRanker / ZVecWeightedReRanker, which are the two the
     * native path understands. A custom ZVecReRanker has no native equivalent;
     * use queryMulti() for those.
     *
     * @param ZVecVectorQuery[] $subQueries
     * @param int|null $numCandidates Candidates per sub-query before fusion
     * @param string[]|null $outputFields null = all fields, [] = none
     *
     * @return ZVecDoc[] fused results, best first
     * @throws ZVecException On FFI error or invalid arguments
     */
    public function multiQuery(
        array $subQueries,
        ZVecRrfReRanker|ZVecWeightedReRanker $reranker,
        int $topk = 10,
        ?int $numCandidates = null,
        ?string $filter = null,
        ?array $outputFields = null,
        bool $includeVector = false,
        bool $includeDocId = false
    ): array {
        $this->checkClosed();

        // Upstream requires at least two sub-queries for fusion to mean anything.
        if (count($subQueries) < 2) {
            throw new ZVecException('multiQuery() needs at least 2 sub-queries');
        }
        if ($topk <= 0) {
            throw new ZVecException("topk must be a positive integer, got: {$topk}");
        }
        if ($numCandidates !== null && $numCandidates <= 0) {
            throw new ZVecException("numCandidates must be a positive integer, got: {$numCandidates}");
        }

        // Weighted fusion is positional upstream, and duplicate field names are
        // legal, so a field-keyed map cannot be mapped onto it unambiguously.
        $weighted = $reranker instanceof ZVecWeightedReRanker;
        $weights = [];
        if ($weighted) {
            $configured = $reranker->getWeights();
            // Weighted fusion is positional upstream, so a field-keyed map has no
            // defined meaning even when the field names are unique. Say so
            // before complaining about the count.
            if (!array_is_list($configured)) {
                throw new ZVecException(
                    'multiQuery() needs positional weights (a list) because fusion is positional, '
                    . 'not a field-keyed map'
                );
            }
            $weights = $configured;
            if (count($weights) !== count($subQueries)) {
                throw new ZVecException('Weighted reranker needs exactly one weight per sub-query');
            }
        }

        $candidates = $numCandidates ?? max($topk * 2, 100);

        $ffi = self::ffi();
        $mq = $ffi->zvec_ffi_multi_query_create();
        try {
            $seenFields = [];
            foreach ($subQueries as $sub) {
                if (!($sub instanceof ZVecVectorQuery)) {
                    throw new ZVecException('All sub-queries must be ZVecVectorQuery instances');
                }
                if ($sub->docId !== null) {
                    throw new ZVecException(
                        'multiQuery() does not support fromId() sub-queries yet; fetch the vector first'
                    );
                }
                $seenFields[] = $sub->fieldName;
                $ffi->zvec_ffi_multi_query_add_sub_query($mq, $sub->getHandle(), $candidates);
            }

            $ffi->zvec_ffi_multi_query_set_topk($mq, $topk);
            $ffi->zvec_ffi_multi_query_set_include_vector($mq, $includeVector ? 1 : 0);
            $ffi->zvec_ffi_multi_query_set_include_doc_id($mq, $includeDocId ? 1 : 0);

            if ($filter !== null) {
                $ffi->zvec_ffi_multi_query_set_filter($mq, $filter);
            }
            if ($outputFields !== null) {
                [$ofArr, $ofCount, $ofCStrings] = self::toCStringArray($ffi, $outputFields);
                try {
                    $ffi->zvec_ffi_multi_query_set_output_fields($mq, $ofArr, $ofCount);
                } finally {
                    self::freeCStringArray($ofCStrings);
                    if ($ofArr !== null) {
                        FFI::free($ofArr);
                    }
                }
            }

            if ($weighted) {
                $wArr = $ffi->new("double[" . count($weights) . ']', false);
                foreach ($weights as $i => $w) {
                    $wArr[$i] = (float)$w;
                }
                try {
                    $ffi->zvec_ffi_multi_query_set_rerank_weighted($mq, $wArr, count($weights));
                } finally {
                    FFI::free($wArr);
                }
            } else {
                $ffi->zvec_ffi_multi_query_set_rerank_rrf($mq, $reranker->getRankConstant());
            }

            $result = $ffi->new('zvec_query_result_t');
            self::checkStatus($ffi->zvec_collection_query_multi($this->handle, $mq, FFI::addr($result)));
            return self::parseQueryResult($result);
        } finally {
            $ffi->zvec_ffi_multi_query_free($mq);
        }
    }

    /**
     * @param string $filter Filter expression
     * @param int $topk Number of results to return; must be positive
     * @param string[]|null $outputFields Fields to include in results
     * @return ZVecDoc[]
     * @throws ZVecException On FFI error
     */
    public function queryByFilter(string $filter, int $topk = 100, ?array $outputFields = null): array
    {
        $this->checkClosed();
        if ($topk <= 0) {
            throw new ZVecException("topk must be a positive integer, got: {$topk}");
        }
        $ffi = self::ffi();
        $result = $ffi->new('zvec_query_result_t');

        $ofCStrings = [];
        try {
            if ($outputFields !== null) {
                [$ofArr, $ofCount, $ofCStrings] = self::toCStringArray($ffi, $outputFields);

                $status = $ffi->zvec_collection_query_filter_ex(
                    $this->handle,
                    $filter,
                    $topk,
                    $ofArr,
                    $ofCount,
                    FFI::addr($result)
                );
            } else {
                $status = $ffi->zvec_collection_query_filter($this->handle, $filter, $topk, FFI::addr($result));
            }
            self::checkStatus($status);
        } finally {
            self::freeCStringArray($ofCStrings);
        }

        return self::parseQueryResult($result);
    }

    /**
     * Fetch $docId and return its vector for $fieldName.
     *
     * Upstream has no native "query by document id", so this is the client-side
     * approach the Python SDK also uses: fetch the document, read the vector,
     * then run a normal query. Lookup order is fp32, fp64, fp16, int8.
     *
     * @return array{float[]|int[], 'fp32'|'fp64'|'fp16'|'int8'} [vector, type]
     * @throws ZVecException When the document or the vector field is missing
     */
    private function fetchQueryVector(string $fieldName, string $docId): array
    {
        if ($docId === '') {
            throw new ZVecException('Document ID must not be empty');
        }

        // includeVector must stay true, or the typed getters below return null.
        $docs = $this->fetch($docId);
        if ($docs === []) {
            throw new ZVecException("Document not found: $docId");
        }

        foreach (['getVectorFp32' => 'fp32', 'getVectorFp64' => 'fp64', 'getVectorFp16' => 'fp16', 'getVectorInt8' => 'int8'] as $getter => $type) {
            $vector = $docs[0]->{$getter}($fieldName);
            if ($vector !== null) {
                return [$vector, $type];
            }
        }

        throw new ZVecException("Vector field '$fieldName' not found in document: $docId");
    }

    /**
     * Query by document ID - find similar documents using an existing document's embedding.
     *
     * @param string $fieldName Vector field name to use for similarity
     * @param string $docId Document ID to use as the query source
     * @param int $topk Number of results to return
     * @param bool $includeVector Whether to include vector data in results
     * @param string|null $filter Optional filter expression
     * @param string[]|null $outputFields Fields to include in results
     * @param int $queryParamType Query parameter type (QUERY_PARAM_NONE, QUERY_PARAM_HNSW, etc.)
     * @param int $hnswEf HNSW ef parameter
     * @param int $ivfNprobe IVF nprobe parameter
     * @param float $radius Range threshold for the metric and index. Values <= 0 disable filtering. See ZVecVectorQuery::setRadius().
     * @param bool $isLinear Use linear search
     * @param bool $isUsingRefiner Use refiner
     * @return ZVecDoc[]
     * @throws ZVecException On FFI error
     */
    public function queryById(
        string $fieldName,
        string $docId,
        int $topk = 10,
        bool $includeVector = false,
        ?string $filter = null,
        ?array $outputFields = null,
        int $queryParamType = self::QUERY_PARAM_NONE,
        int $hnswEf = 200,
        int $ivfNprobe = 10,
        float $radius = 0.0,
        bool $isLinear = false,
        bool $isUsingRefiner = false
    ): array {
        $this->checkClosed();
        if ($topk <= 0) {
            throw new ZVecException("topk must be a positive integer, got: {$topk}");
        }
        if ($fieldName === '') {
            throw new ZVecException('Field name must not be empty');
        }
        if ($docId === '') {
            throw new ZVecException('Document ID must not be empty');
        }

        [$vector, $vectorType] = $this->fetchQueryVector($fieldName, $docId);

        if ($vectorType === 'fp64') {
            return $this->queryFp64(
                $fieldName,
                $vector,
                $topk,
                $includeVector,
                $filter,
                $outputFields,
                $queryParamType,
                $hnswEf,
                $ivfNprobe,
                $radius,
                $isLinear,
                $isUsingRefiner
            );
        }

        if ($vectorType === 'fp16') {
            return $this->queryFp16(
                $fieldName,
                $vector,
                $topk,
                $includeVector,
                $filter,
                $outputFields,
                $queryParamType,
                $hnswEf,
                $ivfNprobe,
                $radius,
                $isLinear,
                $isUsingRefiner
            );
        }
        return $this->query(
            $fieldName,
            $vector,
            $topk,
            $includeVector,
            $filter,
            $outputFields,
            $queryParamType,
            $hnswEf,
            $ivfNprobe,
            $radius,
            $isLinear,
            $isUsingRefiner
        );
    }

    /**
     * @param string|ZVecVectorQuery $fieldName Vector field name, or a
     *        pre-built query object whose vector is used instead of
     *        $queryVector
     * @param float[] $queryVector Query vector; ignored when $fieldName is
     *        a ZVecVectorQuery object
     * @param string $groupByField Field to group results by
     * @param int $groupCount Number of groups to return; must be positive
     * @param int $groupTopk Results per group; must be positive
     * @param string|null $filter Optional filter expression
     * @param string[]|null $outputFields Fields to include in results
     * @param float $radius Range threshold for the metric and index. Values <= 0 disable filtering. See ZVecVectorQuery::setRadius().
     *        Ignored when $fieldName is a ZVecVectorQuery.
     * @return array<array{group_value: string, docs: ZVecDoc[]}>
     * @throws ZVecException On FFI error
     */
    public function groupByQuery(
        string|ZVecVectorQuery $fieldName,
        array $queryVector,
        string $groupByField,
        int $groupCount = 2,
        int $groupTopk = 3,
        bool $includeVector = false,
        ?string $filter = null,
        ?array $outputFields = null,
        int $queryParamType = self::QUERY_PARAM_NONE,
        int $hnswEf = 200,
        int $ivfNprobe = 10,
        float $radius = 0.0,
        bool $isLinear = false,
        bool $isUsingRefiner = false
    ): array {
        $this->checkClosed();

        // Handle ZVecVectorQuery object
        $docId = $fieldName instanceof ZVecVectorQuery ? $fieldName->docId : null;
        if ($fieldName instanceof ZVecVectorQuery) {
            $vq = $fieldName;
            $fieldName = $vq->fieldName;
            $queryVector = $vq->vector;
            $queryParamType = $vq->queryParamType;
            $hnswEf = $vq->hnswEf;
            $ivfNprobe = $vq->ivfNprobe;
            $radius = $vq->radius;
            $isLinear = $vq->isLinear;
            $isUsingRefiner = $vq->isUsingRefiner;
            $includeVector = $vq->includeVector ?? $includeVector;
            $filter = $vq->filter ?? $filter;
        }

        if ($groupCount <= 0) {
            throw new ZVecException("groupCount must be a positive integer, got: {$groupCount}");
        }
        if ($groupTopk <= 0) {
            throw new ZVecException("groupTopk must be a positive integer, got: {$groupTopk}");
        }
        if ($fieldName === '') {
            throw new ZVecException('Field name must not be empty');
        }
        if ($groupByField === '') {
            throw new ZVecException('Group by field must not be empty');
        }

        // Same client-side resolution as query()/queryVector(), after the
        // validation above so bad arguments fail before any I/O. Group-by only
        // builds a float[] buffer, so fp64 fields are not supported here.
        if ($docId !== null) {
            if ($queryVector !== []) {
                throw new ZVecException('Cannot provide both docId and vector');
            }
            [$queryVector, $vectorType] = $this->fetchQueryVector($fieldName, $docId);
            if ($vectorType !== 'fp32' && $vectorType !== 'int8') {
                throw new ZVecException(
                    "groupByQuery() with docId supports only FP32 vector fields, field '$fieldName' is $vectorType"
                );
            }
        }

        $ffi = self::ffi();
        $dim = count($queryVector);
        $vecData = $ffi->new("float[$dim]");
        foreach ($queryVector as $i => $v) {
            $vecData[$i] = $v;
        }

        $ofArr = null;
        $ofCount = -1;
        $ofCStrings = [];
        $result = $ffi->new('zvec_group_results_t');
        try {
            if ($outputFields !== null) {
                [$ofArr, $ofCount, $ofCStrings] = self::toCStringArray($ffi, $outputFields);
            }
            $status = $ffi->zvec_collection_group_by_query(
                $this->handle,
                $fieldName,
                $vecData,
                $dim,
                $groupByField,
                $groupCount,
                $groupTopk,
                $includeVector ? 1 : 0,
                $filter ?? '',
                $ofArr,
                $ofCount,
                $queryParamType,
                $hnswEf,
                $ivfNprobe,
                $radius,
                $isLinear ? 1 : 0,
                $isUsingRefiner ? 1 : 0,
                FFI::addr($result)
            );
            self::checkStatus($status);
        } finally {
            self::freeCStringArray($ofCStrings);
        }

        return self::parseGroupResult($result);
    }

    /**
     * @throws ZVecException On FFI error
     */
    public function stats(): string
    {
        $this->checkClosed();
        $ffi = self::ffi();
        $bufSize = self::PATH_BUFFER_SIZE;
        while (true) {
            $buf = $ffi->new("char[$bufSize]");
            self::checkStatus($ffi->zvec_collection_stats($this->handle, $buf, $bufSize));
            $str = FFI::string($buf);
            if (strlen($str) < $bufSize - 1) {
                return $str;
            }
            $bufSize *= 2;
            if ($bufSize > self::MAX_STRING_BUFFER_SIZE) {
                throw new ZVecException('Stats string exceeds maximum buffer size of 1 MB');
            }
        }
    }

    /**
     * Get structured collection stats.
     *
     * @throws ZVecException On FFI error
     */
    public function getStatsStruct(): ZVecCollectionStats
    {
        $this->checkClosed();
        $ffi = self::ffi();
        $out = $ffi->new('zvec_collection_stats_t');
        self::checkStatus($ffi->zvec_collection_get_stats_struct($this->handle, FFI::addr($out)));
        return new ZVecCollectionStats($out);
    }

    /**
     * Get structured field schema for a specific field.
     *
     * @throws ZVecException On FFI error
     */
    public function getFieldSchema(string $fieldName): ZVecFieldSchema
    {
        $this->checkClosed();
        $ffi = self::ffi();
        $out = $ffi->new('zvec_field_schema_t');
        self::checkStatus($ffi->zvec_collection_get_field_schema($this->handle, $fieldName, FFI::addr($out)));
        return new ZVecFieldSchema($out);
    }
}

// Backward-compatible aliases for global namespace usage
class_alias(ZVec::class, 'ZVec');
class_alias(ZVecException::class, 'ZVecException');
class_alias(ZVecSchema::class, 'ZVecSchema');
class_alias(ZVecDoc::class, 'ZVecDoc');
class_alias(ZVecCollectionOptions::class, 'ZVecCollectionOptions');
class_alias(ZVecCollectionStats::class, 'ZVecCollectionStats');
class_alias(ZVecFieldSchema::class, 'ZVecFieldSchema');
class_alias(ZVecIndexParams::class, 'ZVecIndexParams');
\class_alias(ZVecQueryInterface::class, 'ZVecQueryInterface');
class_alias(ZVecVectorQuery::class, 'ZVecVectorQuery');
class_alias(ZVecGroupByVectorQuery::class, 'ZVecGroupByVectorQuery');
class_alias(ZVecDocIterator::class, 'ZVecDocIterator');
\class_alias(ZVecReRanker::class, 'ZVecReRanker');
class_alias(ZVecRerankedDoc::class, 'ZVecRerankedDoc');
class_alias(ZVecRrfReRanker::class, 'ZVecRrfReRanker');
class_alias(ZVecWeightedReRanker::class, 'ZVecWeightedReRanker');
