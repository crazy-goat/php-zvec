<?php

declare(strict_types=1);

namespace CrazyGoat\ZVec;

use FFI;

if (extension_loaded('zvec')) {
    return;
}

/**
 * Index creation parameter builder.
 *
 * Replaces the deprecated createHnswIndex(), createFlatIndex(),
 * createIvfIndex(), and createHnswRabitqIndex() methods with a
 * unified, type-safe API. Use factory methods: forHnsw(), forFlat(),
 * forIvf(), forIvfRabitq(), forVamana(), forHnswRabitq(), forDiskAnn(),
 * forFts(), or forInvert().
 * The underlying CData handle is freed on destruction.
 *
 * @see ZVec::createIndex()
 */
class ZVecIndexParams
{
    private FFI\CData $handle;

    private function __construct(FFI\CData $handle)
    {
        $this->handle = $handle;
    }

    public function __destruct()
    {
        self::ffi()->zvec_index_params_free($this->handle);
    }

    private function __clone()
    {
    }

    public function getHandle(): FFI\CData
    {
        return $this->handle;
    }

    private static function createHandle(int $indexType, int $metricType): FFI\CData
    {
        ZVec::checkMetricType($metricType);
        $handle = self::ffi()->zvec_index_params_create($indexType, $metricType);
        if ($handle === null) {
            throw new ZVecException("Unsupported index type: {$indexType}");
        }
        return $handle;
    }

    /**
     * Create HNSW index params
     *
     * @param int $metricType One of the METRIC_* constants
     * @param int $m Maximum connections per node; must be positive
     * @param int $efConstruction Dynamic list size during index construction;
     *        must be positive
     * @param int $quantizeType One of the QUANTIZE_* constants
     * @throws ZVecException On FFI error or on non-positive $m/$efConstruction
     */
    public static function forHnsw(int $metricType, int $m = ZVec::DEFAULT_HNSW_M, int $efConstruction = ZVec::DEFAULT_HNSW_EF_CONSTRUCTION, int $quantizeType = ZVec::QUANTIZE_UNDEFINED, bool $useContiguousMemory = false): self
    {
        ZVec::checkQuantizeType($quantizeType);
        if ($m <= 0) {
            throw new ZVecException("m must be a positive integer, got: {$m}");
        }
        if ($efConstruction <= 0) {
            throw new ZVecException("efConstruction must be a positive integer, got: {$efConstruction}");
        }
        $ffi = self::ffi();
        $handle = self::createHandle(ZVec::INDEX_TYPE_HNSW, $metricType);
        ZVec::checkStatus($ffi->zvec_index_params_set_hnsw($handle, $m, $efConstruction, $quantizeType, $useContiguousMemory ? 1 : 0));
        return new self($handle);
    }

    /**
     * Create HNSW with RaBitQ index params
     *
     * @param int $metricType One of the METRIC_* constants
     * @param int $m Maximum connections per node; must be positive
     * @param int $efConstruction Dynamic list size during index construction;
     *        must be positive
     * @throws ZVecException On FFI error or on non-positive $m/$efConstruction
     */
    public static function forHnswRabitq(int $metricType, int $totalBits = 7, int $numClusters = 16, int $m = ZVec::DEFAULT_HNSW_M, int $efConstruction = ZVec::DEFAULT_HNSW_EF_CONSTRUCTION, int $sampleCount = 0): self
    {
        if ($m <= 0) {
            throw new ZVecException("m must be a positive integer, got: {$m}");
        }
        if ($efConstruction <= 0) {
            throw new ZVecException("efConstruction must be a positive integer, got: {$efConstruction}");
        }
        $ffi = self::ffi();
        $handle = self::createHandle(ZVec::INDEX_TYPE_HNSW_RABITQ, $metricType);
        ZVec::checkStatus($ffi->zvec_index_params_set_hnsw_rabitq($handle, $totalBits, $numClusters, $m, $efConstruction, $sampleCount));
        return new self($handle);
    }

    /**
     * Create Flat index params
     *
     * @param int $metricType One of the METRIC_* constants
     * @param int $quantizeType One of the QUANTIZE_* constants
     * @throws ZVecException On FFI error
     */
    public static function forFlat(int $metricType, int $quantizeType = ZVec::QUANTIZE_UNDEFINED): self
    {
        ZVec::checkQuantizeType($quantizeType);
        $ffi = self::ffi();
        $handle = self::createHandle(ZVec::INDEX_TYPE_FLAT, $metricType);
        ZVec::checkStatus($ffi->zvec_index_params_set_flat($handle, $quantizeType));
        return new self($handle);
    }

    /**
     * Create IVF index params
     *
     * @param int $metricType One of the METRIC_* constants
     * @param int $nList Number of IVF partitions; must be positive
     * @param int $nIters Must be positive
     * @param int $quantizeType One of the QUANTIZE_* constants
     * @throws ZVecException On FFI error or on non-positive $nList/$nIters
     */
    public static function forIvf(int $metricType, int $nList = 1024, int $nIters = 10, bool $useSoar = false, int $quantizeType = ZVec::QUANTIZE_UNDEFINED): self
    {
        ZVec::checkQuantizeType($quantizeType);
        if ($nList <= 0) {
            throw new ZVecException("nList must be a positive integer, got: {$nList}");
        }
        if ($nIters <= 0) {
            throw new ZVecException("nIters must be a positive integer, got: {$nIters}");
        }
        $ffi = self::ffi();
        $handle = self::createHandle(ZVec::INDEX_TYPE_IVF, $metricType);
        ZVec::checkStatus($ffi->zvec_index_params_set_ivf($handle, $nList, $nIters, $useSoar ? 1 : 0, $quantizeType));
        return new self($handle);
    }

    /**
     * Create IVF-RaBitQ index params.
     *
     * An IVF partitioned index storing RaBitQ-quantized vectors. Upstream
     * supports RaBitQ on x86_64 with AVX2+FMA or AVX-512 and on ARM64; on any
     * other CPU ZVec::createIndex() fails with NOT_SUPPORTED. The vector
     * field must be FP32 with dimension 64–4095 and metric L2, IP or COSINE.
     *
     * @param int $metricType One of the METRIC_* constants
     * @param int $nList       Number of IVF partitions
     * @param int $totalBits   RaBitQ bits per vector, 1–9 (upstream default 7)
     * @param int $sampleCount Clustering sample count, >= 0
     *
     * @throws ZVecException On invalid parameter values or FFI error
     */
    public static function forIvfRabitq(int $metricType, int $nList = 1024, int $totalBits = 7, int $sampleCount = 0): self
    {
        if ($nList <= 0) {
            throw new ZVecException("nlist must be a positive integer, got: {$nList}");
        }
        // The upstream core only logs an error for out-of-range total_bits at
        // build time, so reject it here instead.
        if ($totalBits < 1 || $totalBits > 9) {
            throw new ZVecException("totalBits must be between 1 and 9, got: {$totalBits}");
        }
        if ($sampleCount < 0) {
            throw new ZVecException("sampleCount must be >= 0, got: {$sampleCount}");
        }
        $ffi = self::ffi();
        $handle = self::createHandle(ZVec::INDEX_TYPE_IVF_RABITQ, $metricType);
        ZVec::checkStatus($ffi->zvec_index_params_set_ivf_rabitq($handle, $nList, $totalBits, $sampleCount));
        return new self($handle);
    }

    /**
     * Create Vamana index params
     *
     * @param int $metricType One of the METRIC_* constants
     * @param int $quantizeType One of the QUANTIZE_* constants
     * @param bool $twoPassBuild Run a second full-graph Vamana construction
     *        pass for better graph quality at the cost of build time. The
     *        default follows zvec, which changed it to true in v0.8.0
     * @throws ZVecException On FFI error
     */
    public static function forVamana(int $metricType, int $maxDegree = 64, int $searchListSize = 100, float $alpha = 1.2, bool $saturateGraph = false, bool $useContiguousMemory = false, bool $useIdMap = false, int $quantizeType = ZVec::QUANTIZE_UNDEFINED, bool $twoPassBuild = true): self
    {
        ZVec::checkQuantizeType($quantizeType);
        if ($maxDegree <= 0) {
            throw new ZVecException("maxDegree must be a positive integer, got: {$maxDegree}");
        }
        if ($searchListSize <= 0) {
            throw new ZVecException("searchListSize must be a positive integer, got: {$searchListSize}");
        }
        $ffi = self::ffi();
        $handle = self::createHandle(ZVec::INDEX_TYPE_VAMANA, $metricType);
        ZVec::checkStatus($ffi->zvec_index_params_set_vamana($handle, $maxDegree, $searchListSize, $alpha, $saturateGraph ? 1 : 0, $useContiguousMemory ? 1 : 0, $useIdMap ? 1 : 0, $quantizeType));
        ZVec::checkStatus($ffi->zvec_index_params_set_vamana_two_pass_build($handle, $twoPassBuild ? 1 : 0));
        return new self($handle);
    }

    /**
     * Create DiskANN index params
     *
     * Disk-based graph index for billion-scale corpora, distinct from the
     * in-memory Vamana graph. Mirrors the official Go SDK signature
     * NewDiskANNIndexParams(metric, maxDegree, listSize, pqChunkNum).
     *
     * @param int $metricType One of the METRIC_* constants
     * @param int $maxDegree    Maximum out-degree of the graph
     * @param int $listSize     Search list size used at build time
     * @param int $pqChunkNum   PQ chunks for on-disk compression, 0 lets zvec choose
     * @param int $quantizeType Vector quantization type
     *
     * @throws ZVecException On FFI error
     */
    public static function forDiskAnn(int $metricType, int $maxDegree = 100, int $listSize = 50, int $pqChunkNum = 0, int $quantizeType = ZVec::QUANTIZE_UNDEFINED): self
    {
        ZVec::checkQuantizeType($quantizeType);
        if ($maxDegree <= 0) {
            throw new ZVecException("maxDegree must be a positive integer, got: {$maxDegree}");
        }
        if ($listSize <= 0) {
            throw new ZVecException("listSize must be a positive integer, got: {$listSize}");
        }
        if ($pqChunkNum < 0) {
            throw new ZVecException("pqChunkNum must be >= 0, got: {$pqChunkNum}");
        }
        $ffi = self::ffi();
        $handle = self::createHandle(ZVec::INDEX_TYPE_DISKANN, $metricType);
        ZVec::checkStatus($ffi->zvec_index_params_set_diskann($handle, $maxDegree, $listSize, $pqChunkNum));
        if ($quantizeType !== ZVec::QUANTIZE_UNDEFINED) {
            ZVec::checkStatus($ffi->zvec_index_params_set_quantize_type($handle, $quantizeType));
        }
        return new self($handle);
    }

    /**
     * Create Full-Text Search index params
     *
     * Inverted index over a STRING column. Mirrors the official Go SDK
     * NewFTSIndexParams(tokenizerName, filters, extraParams).
     *
     * @param string   $tokenizer   "standard", "ngram", "jieba" or "whitespace"
     * @param string[] $filters     Any of "lowercase", "ascii_folding", "stemmer", "code";
     *                              put "code", which splits identifiers, before "lowercase"
     * @param string   $extraParams JSON object, e.g. '{"stemmer_lang":"english"}',
     *                              '{"ngram_min":2,"ngram_max":3}', '{"cut_mode":"mix"}'
     *
     * @throws ZVecException On invalid parameters or FFI error
     */
    public static function forFts(string $tokenizer = 'standard', array $filters = ['lowercase'], string $extraParams = ''): self
    {
        if ($tokenizer === '') {
            throw new ZVecException('tokenizer must be a non-empty string');
        }
        foreach ($filters as $filter) {
            if (!is_string($filter) || $filter === '') {
                throw new ZVecException('each FTS filter must be a non-empty string');
            }
        }
        $ffi = self::ffi();
        $handle = self::createHandle(ZVec::INDEX_TYPE_FTS, ZVecSchema::METRIC_IP);

        [$arr, $count, $cStrings] = ZVec::toCStringArray($ffi, $filters);
        try {
            ZVec::checkStatus($ffi->zvec_index_params_set_fts($handle, $tokenizer, $arr, $count, $extraParams));
        } finally {
            ZVec::freeCStringArray($cStrings);
        }
        return new self($handle);
    }

    /**
     * Create invert index params.
     *
     * @param bool $enableRange Enable range optimization
     * @param bool $enableWildcard Enable extended wildcard
     * @throws ZVecException On FFI error
     */
    public static function forInvert(bool $enableRange = true, bool $enableWildcard = false): self
    {
        $ffi = self::ffi();
        $handle = self::createHandle(ZVec::INDEX_TYPE_INVERT, ZVecSchema::METRIC_IP);
        ZVec::checkStatus($ffi->zvec_index_params_set_invert($handle, $enableRange ? 1 : 0, $enableWildcard ? 1 : 0));
        return new self($handle);
    }

    /**
     * Enable/disable rotation before quantization.
     *
     * Effective with QUANTIZE_INT8 and QUANTIZE_INT4 (random rotation) and with
     * QUANTIZE_PQ (learned rotation, OPQ; see setPqParams()).
     * When enabled, vectors are randomly rotated before quantization to
     * reduce quantization error (improves recall for quantized indexes).
     *
     * @return self For method chaining
     * @throws ZVecException On FFI error
     */
    public function setQuantizerEnableRotate(bool $enableRotate): self
    {
        ZVec::checkStatus(self::ffi()->zvec_index_params_set_quantizer_enable_rotate($this->handle, $enableRotate ? 1 : 0));
        return $this;
    }

    /**
     * Configure product quantization for QUANTIZE_PQ.
     *
     * zvec supports PQ on HNSW and IVF indexes of FP32 fields. Limits that
     * depend on the field, such as $numChunks <= dimension, are checked by
     * ZVec::createIndex().
     *
     * @param int $numChunks Sub-vectors per vector; with 4 bits the dimension
     *        must be divisible by it
     * @param int $numBits Bits per sub-vector code, 4 or 8
     * @param bool $fastScan Fast scan; only for IVF with 4 bits
     * @param int $opqIterations OPQ training rounds, used with
     *        setQuantizerEnableRotate(true)
     * @param int $opqPqIterations PQ training rounds inside each OPQ round
     * @return self For method chaining
     * @throws ZVecException On an invalid value
     */
    public function setPqParams(int $numChunks = 8, int $numBits = 8, bool $fastScan = false, int $opqIterations = 5, int $opqPqIterations = 4): self
    {
        if ($numBits !== 4 && $numBits !== 8) {
            throw new ZVecException("numBits must be 4 or 8, got: {$numBits}");
        }
        if ($fastScan && $numBits !== 4) {
            throw new ZVecException('fastScan requires numBits: 4');
        }
        foreach (['numChunks' => $numChunks, 'opqIterations' => $opqIterations, 'opqPqIterations' => $opqPqIterations] as $name => $value) {
            // The upper bound keeps the value from wrapping in a C int.
            if ($value <= 0 || $value > 0x7FFFFFFF) {
                throw new ZVecException("{$name} must be a positive 32-bit integer, got: {$value}");
            }
        }
        ZVec::checkStatus(self::ffi()->zvec_index_params_set_pq($this->handle, $numChunks, $numBits, $fastScan ? 1 : 0, $opqIterations, $opqPqIterations));
        return $this;
    }

    /**
     * Choose how HNSW and Vamana store the vectors that the refiner reads.
     *
     * Only quantized indexes keep these separate vectors; see
     * ZVecVectorQuery::setUsingRefiner().
     *
     * @param int $dataType ZVec::TYPE_VECTOR_FP32, TYPE_VECTOR_FP16 (half the
     *        memory) or TYPE_VECTOR_UINT8 (L2 metric only)
     * @param bool $useContiguousMemory Keep them in one memory block: faster
     *        queries, higher peak memory use
     * @return self For method chaining
     * @throws ZVecException On another index type or data type
     */
    public function setRefineStorage(int $dataType = ZVec::TYPE_VECTOR_FP32, bool $useContiguousMemory = false): self
    {
        if (!in_array($dataType, [ZVec::TYPE_VECTOR_FP32, ZVec::TYPE_VECTOR_FP16, ZVec::TYPE_VECTOR_UINT8], true)) {
            throw new ZVecException("Unsupported refine storage type: {$dataType}, use TYPE_VECTOR_FP32, TYPE_VECTOR_FP16 or TYPE_VECTOR_UINT8");
        }
        ZVec::checkStatus(self::ffi()->zvec_index_params_set_refine_storage($this->handle, $dataType, $useContiguousMemory ? 1 : 0));
        return $this;
    }

    private static function ffi(): FFI
    {
        return ZVec::ffi();
    }
}
