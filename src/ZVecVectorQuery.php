<?php

declare(strict_types=1);

namespace CrazyGoat\ZVec;

use FFI;

if (extension_loaded('zvec')) {
    return;
}

/**
 * Query builder for vector search.
 *
 * Supports search parameters (HNSW ef, IVF nprobe, radius, linear mode),
 * reranking via ZVecReRanker, and filter expressions. Create via constructor
 * with field name and query vector, or use fromId() for document-based queries.
 * Return type of ZVec::query() differs when a reranker is attached.
 *
 * @see ZVec::query()
 * @see ZVecGroupByVectorQuery For grouped queries
 * @see ZVecReRanker
 */
class ZVecVectorQuery implements ZVecQueryInterface
{
    private FFI\CData $handle;
    private bool $closed = false;

    public string $fieldName;

    /**
     * @var float[]|int[] Sparse vectors: [index => weight], Dense vectors: [0.1, 0.2, ...]
     */
    public array $vector;

    /**
     * For query by document ID instead of explicit vector
     */
    public ?string $docId = null;

    public int $queryParamType;
    public int $hnswEf;
    public int $ivfNprobe;
    public float $radius;
    public bool $isLinear;
    public bool $isUsingRefiner;
    public bool $useFp64 = false;
    public ?int $topk = null;
    public ?bool $includeVector = null;
    public ?bool $includeDocId = null;
    public ?int $prefetchOffset = null;
    public ?int $prefetchLines = null;
    public ?int $diskAnnListSize = null;
    public ?string $ftsField = null;
    public ?string $ftsQueryString = null;
    public ?string $ftsMatchString = null;
    public ?string $ftsDefaultOperator = null;
    public ?string $filter = null;

    /**
     * @var int[] Sparse query indices, set by setSparseVector()
     */
    public array $sparseIndices = [];

    /**
     * @var float[] Sparse query values, set by setSparseVector()
     */
    public array $sparseValues = [];

    /**
     * @param float[] $vector Dense vector data
     * @throws ZVecException
     */
    public function __construct(string $fieldName, array $vector)
    {
        if ($fieldName === '') {
            throw new ZVecException('Field name must not be empty');
        }
        $ffi = self::ffi();
        $this->handle = $ffi->zvec_vector_query_create();
        $this->fieldName = $fieldName;
        $this->vector = $vector;
        $this->queryParamType = ZVec::QUERY_PARAM_NONE;
        $this->hnswEf = 200;
        $this->ivfNprobe = 10;
        $this->radius = 0.0;
        $this->isLinear = false;
        $this->isUsingRefiner = false;

        $ffi->zvec_vector_query_set_field_name($this->handle, $fieldName);
        $dim = count($vector);
        if ($dim > 0) {
            $data = $ffi->new("float[$dim]");
            foreach ($vector as $i => $v) {
                $data[$i] = (float)$v;
            }
            $ffi->zvec_vector_query_set_vector_fp32($this->handle, $data, $dim);
        }
    }

    public function __destruct()
    {
        if (!$this->closed) {
            $this->free();
        }
    }

    private function __clone()
    {
    }

    public function getHandle(): FFI\CData
    {
        return $this->handle;
    }

    public function free(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        try {
            self::ffi()->zvec_vector_query_free($this->handle);
        } catch (\Throwable) {
        }
    }

    /**
     * Treat the query vector as float64 instead of float32.
     *
     * @return self For method chaining
     */
    public function setFp64(bool $fp64 = true): self
    {
        $this->useFp64 = $fp64;
        return $this;
    }

    /**
     * Set a sparse query vector from parallel index and value arrays.
     *
     * Sparse similarity scores are not normalised the way dense ones are, so a
     * radius on a sparse field compares against the sparse score directly and can
     * be negative. Without this, a query built for a sparse field carried a
     * dense payload, which upstream converted into a single 0-index entry — every
     * document scored 0.0, so a radius could no longer distinguish
     * matching documents from unrelated ones.
     *
     * Indices need not be sorted; upstream sorts them and rejects duplicates.
     *
     * @param int[] $indices Zero-based dimension index per entry
     * @param float[] $values One weight per index, same order
     *
     * @return self For method chaining
     * @throws ZVecException On mismatched or otherwise invalid input
     */
    public function setSparseVector(array $indices, array $values): self
    {
        if ($indices === []) {
            throw new ZVecException('Sparse query vector needs at least one index');
        }
        if (count($indices) !== count($values)) {
            throw new ZVecException(sprintf(
                'Sparse vector needs one value per index, got %d indices and %d values',
                count($indices),
                count($values)
            ));
        }

        $indices = array_values($indices);
        $values = array_values($values);
        $count = count($indices);
        foreach ($indices as $i => $index) {
            if (!is_int($index) || $index < 0) {
                throw new ZVecException("Sparse index at position $i must be a non-negative integer");
            }
        }
        foreach ($values as $i => $value) {
            if (!is_int($value) && !is_float($value)) {
                throw new ZVecException("Sparse value at position $i must be a number");
            }
            if (is_float($value) && is_nan($value)) {
                throw new ZVecException("Sparse value at position $i must not be NAN");
            }
        }

        $ffi = self::ffi();
        $idxArr = $ffi->new("uint32_t[$count]", false);
        $valArr = $ffi->new("float[$count]", false);
        foreach ($indices as $i => $index) {
            $idxArr[$i] = $index;
        }
        foreach ($values as $i => $value) {
            $valArr[$i] = (float)$value;
        }
        try {
            $ffi->zvec_vector_query_set_sparse_vector($this->handle, $idxArr, $valArr, $count);
        } finally {
            FFI::free($idxArr);
            FFI::free($valArr);
        }

        // The handle now holds a sparse clause, so a later setSparseVector() or
        // setVectorFp64() must not be told there is a dense vector here. Callers
        // that read $vector (e.g. resolveQueryParams) would otherwise take the
        // dense path and hit "missing query clause".
        $this->vector = [];
        $this->sparseIndices = $indices;
        $this->sparseValues = $values;
        return $this;
    }

    /**
     * Create a VectorQuery from a document ID (find documents similar to it).
     *
     * The vector is fetched when the query runs, not here, so the query object
     * stays reusable: if the document changes, the next call picks up the new
     * vector. Works with query(), queryVector(), queryWithReranker(),
     * queryMulti() and groupByQuery().
     *
     * The source document is normally the first result, but is not removed from
     * it — same as the Python SDK and queryById(). FP16 fields need
     * queryById(), which has a dedicated half-precision path.
     *
     * @throws ZVecException If $docId is an empty string
     */
    public static function fromId(string $fieldName, string $docId): self
    {
        if ($docId === '') {
            throw new ZVecException('Document ID must not be empty');
        }
        $query = new self($fieldName, []);
        $query->docId = $docId;
        return $query;
    }

    /**
     * @return self For method chaining
     * @throws ZVecException
     */
    public function setHnswParams(int $ef): self
    {
        $this->queryParamType = ZVec::QUERY_PARAM_HNSW;
        $this->hnswEf = $ef;
        self::ffi()->zvec_vector_query_set_hnsw_ef($this->handle, $ef);
        return $this;
    }

    /** @throws ZVecException */
    /**
     * Request the internal numeric document id alongside the primary key.
     *
     * Only populated on documents returned by a query that enabled this flag;
     * read it back with {@see ZVecDoc::getDocId()}.
     *
     * @return self For method chaining
     * @throws ZVecException
     */
    public function setIncludeDocId(bool $include): self
    {
        $this->includeDocId = $include;
        self::ffi()->zvec_vector_query_set_include_doc_id($this->handle, $include ? 1 : 0);
        return $this;
    }

    /**
     * Tune HNSW search-time software prefetch.
     *
     * Only meaningful for HNSW indexes. Both values are remembered by the query,
     * so the call order relative to {@see setHnswParams()} does not matter.
     *
     * @return self For method chaining
     * @throws ZVecException
     */
    public function setHnswPrefetch(int $prefetchOffset, int $prefetchLines): self
    {
        if ($prefetchOffset < 0) {
            throw new ZVecException('prefetchOffset must be >= 0');
        }
        if ($prefetchLines < 0) {
            throw new ZVecException('prefetchLines must be >= 0');
        }
        $this->prefetchOffset = $prefetchOffset;
        $this->prefetchLines = $prefetchLines;
        self::ffi()->zvec_vector_query_set_hnsw_prefetch($this->handle, $prefetchOffset, $prefetchLines);
        return $this;
    }

    /**
     * Set DiskANN query params.
     *
     * Only valid on a DISKANN index (see {@see ZVecIndexParams::forDiskAnn()}).
     *
     * @param int $listSize Search frontier size — larger trades latency for recall
     *
     * @return self For method chaining
     * @throws ZVecException
     */
    public function setDiskAnnParams(int $listSize): self
    {
        $this->queryParamType = ZVec::QUERY_PARAM_DISKANN;
        $this->diskAnnListSize = $listSize;
        self::ffi()->zvec_vector_query_set_diskann_list_size($this->handle, $listSize);
        return $this;
    }

    /**
     * @return self For method chaining
     * @throws ZVecException
     */
    public function setHnswRabitqParams(int $ef): self
    {
        $this->queryParamType = ZVec::QUERY_PARAM_HNSW_RABITQ;
        $this->hnswEf = $ef;
        self::ffi()->zvec_vector_query_set_hnsw_rabitq_ef($this->handle, $ef);
        return $this;
    }

    /**
     * @return self For method chaining
     * @throws ZVecException
     */
    public function setIvfParams(int $nprobe): self
    {
        $this->queryParamType = ZVec::QUERY_PARAM_IVF;
        $this->ivfNprobe = $nprobe;
        self::ffi()->zvec_vector_query_set_ivf_nprobe($this->handle, $nprobe);
        return $this;
    }

    /**
     * Set IVF-RaBitQ query params.
     *
     * Only valid on an IVF_RABITQ index (see {@see ZVecIndexParams::forIvfRabitq()}).
     *
     * @param int $nprobe Number of IVF partitions to visit — larger trades
     *                    latency for recall
     *
     * @return self For method chaining
     * @throws ZVecException
     */
    public function setIvfRabitqParams(int $nprobe = 10): self
    {
        if ($nprobe <= 0) {
            throw new ZVecException("nprobe must be a positive integer, got: {$nprobe}");
        }
        $this->queryParamType = ZVec::QUERY_PARAM_IVF_RABITQ;
        $this->ivfNprobe = $nprobe;
        self::ffi()->zvec_vector_query_set_ivf_rabitq_nprobe($this->handle, $nprobe);
        return $this;
    }

    /**
     * @return self For method chaining
     * @throws ZVecException
     */
    public function setFlatParams(): self
    {
        $this->queryParamType = ZVec::QUERY_PARAM_FLAT;
        self::ffi()->zvec_vector_query_set_flat_mode($this->handle);
        return $this;
    }

    /**
     * Run a full-text search against a FTS-indexed STRING field.
     *
     * Replaces the vector clause of this query, so it must not be combined with
     * a dense query vector.
     *
     * Upstream accepts exactly one of the two sides, so pass either
     * $queryString or $matchString, not both. $defaultOperator controls how
     * adjacent bare terms combine.
     *
     * @param string $fieldName       Field carrying the FTS index
     * @param string $queryString     Lucene-style query terms
     * @param string $matchString     Alternative natural-language terms
     * @param string $defaultOperator ZVec::FTS_OPERATOR_OR (default) or FTS_OPERATOR_AND
     *
     * @return self For method chaining
     * @throws ZVecException
     */
    public function setFts(string $fieldName, string $queryString = '', string $matchString = '', string $defaultOperator = ZVec::FTS_OPERATOR_OR): self
    {
        if ($fieldName === '') {
            throw new ZVecException('fieldName must be a non-empty string');
        }
        if (($queryString === '') === ($matchString === '')) {
            throw new ZVecException('provide exactly one of queryString or matchString, not both and not neither');
        }
        $operator = strtoupper($defaultOperator);
        if (!in_array($operator, [ZVec::FTS_OPERATOR_OR, ZVec::FTS_OPERATOR_AND], true)) {
            throw new ZVecException("defaultOperator must be 'OR' or 'AND', got: {$defaultOperator}");
        }
        $this->queryParamType = ZVec::QUERY_PARAM_FTS;
        $this->ftsField = $fieldName;
        $this->ftsQueryString = $queryString;
        $this->ftsMatchString = $matchString;
        $this->ftsDefaultOperator = $operator;
        self::ffi()->zvec_vector_query_set_fts($this->handle, $fieldName, $queryString, $matchString, $operator);
        return $this;
    }

    /**
     * @return self For method chaining
     * @throws ZVecException
     */
    public function setVamanaParams(int $efSearch): self
    {
        $this->queryParamType = ZVec::QUERY_PARAM_VAMANA;
        $this->hnswEf = $efSearch;
        self::ffi()->zvec_vector_query_set_vamana_ef_search($this->handle, $efSearch);
        return $this;
    }

    /**
     * Tune Vamana search-time software prefetch.
     *
     * Only meaningful for a Vamana index. A prefetchOffset of 0 disables
     * prefetch, and prefetchLines of 0 derives the line count from the vector
     * size. The call order relative to {@see setVamanaParams()} does not matter.
     *
     * @return self For method chaining
     * @throws ZVecException
     */
    public function setVamanaPrefetch(int $prefetchOffset, int $prefetchLines): self
    {
        if ($prefetchOffset < 0) {
            throw new ZVecException('prefetchOffset must be >= 0');
        }
        if ($prefetchLines < 0) {
            throw new ZVecException('prefetchLines must be >= 0');
        }
        $this->prefetchOffset = $prefetchOffset;
        $this->prefetchLines = $prefetchLines;
        self::ffi()->zvec_vector_query_set_vamana_prefetch($this->handle, $prefetchOffset, $prefetchLines);
        return $this;
    }

    /**
     * Set the range-search radius.
     *
     * Upstream compares the radius against an internal distance, so its
     * meaning depends on the field's metric and index type. The table
     * below covers Flat and HNSW fields; other index types are not
     * described here:
     *
     * - METRIC_L2, Flat or HNSW: keep documents whose squared L2
     *   distance to the query vector is <= $radius (the getScore()
     *   value; squared, not Euclidean).
     * - METRIC_COSINE, Flat or HNSW: keep documents whose 1 - cosine
     *   distance is <= $radius (the getScore() value, range 0 to 2).
     * - METRIC_IP or METRIC_MIPSL2 on a Flat or HNSW index: keep
     *   documents whose inner product is >= $radius. The getScore()
     *   value is the raw inner product, so the rule holds for unit and
     *   non-unit vectors alike. With unit-norm query and documents, a
     *   radius of 1.0 or more keeps only vectors with inner product
     *   >= 1.0, and a radius such as 100.0 keeps no document.
     *
     * Upstream answers METRIC_MIPSL2 queries with the InnerProduct
     * metric, so MIPSL2 reports the raw inner product and handles the
     * radius exactly as METRIC_IP.
     *
     * A $radius <= 0 disables radius filtering.
     *
     * Since zvec v0.9.0 each query uses its own field's metric threshold,
     * so HNSW fields with different metrics can share one process.
     *
     * @param float $radius Radius in the metric/index space above
     *
     * @return self For method chaining
     * @throws ZVecException
     */
    public function setRadius(float $radius): self
    {
        $this->radius = $radius;
        self::ffi()->zvec_vector_query_set_radius($this->handle, $radius);
        return $this;
    }

    /**
     * @return self For method chaining
     * @throws ZVecException
     */
    public function setLinear(bool $linear): self
    {
        $this->isLinear = $linear;
        self::ffi()->zvec_vector_query_set_is_linear($this->handle, $linear ? 1 : 0);
        return $this;
    }

    /**
     * Re-check the best candidates with the original vectors.
     *
     * Only for quantized indexes: zvec 0.9 rejects the query on other fields.
     *
     * @return self For method chaining
     * @throws ZVecException
     */
    public function setUsingRefiner(bool $refiner): self
    {
        $this->isUsingRefiner = $refiner;
        self::ffi()->zvec_vector_query_set_using_refiner($this->handle, $refiner ? 1 : 0);
        return $this;
    }

    /**
     * Set how many candidates the refiner re-checks, as a multiple of top-k.
     *
     * A larger value improves recall and makes the query slower. 0 selects the
     * default of the index type. Has an effect only with setUsingRefiner(true).
     * The call order relative to set*Params() does not matter.
     *
     * Only queryVector() and multiQuery() use this value; query() and
     * queryMulti() ignore it, as they do for prefetch settings.
     *
     * @param float $scaleFactor Finite value >= 0
     * @return self For method chaining
     * @throws ZVecException On a negative or non-finite value
     */
    public function setRefinerScaleFactor(float $scaleFactor): self
    {
        if (!is_finite($scaleFactor) || $scaleFactor < 0) {
            throw new ZVecException("scaleFactor must be a finite number >= 0, got: " . var_export($scaleFactor, true));
        }
        self::ffi()->zvec_vector_query_set_refiner_scale_factor($this->handle, $scaleFactor);
        return $this;
    }

    /**
     * @return self For method chaining
     * @throws ZVecException
     */
    public function setTopk(int $topk): self
    {
        $this->topk = $topk;
        self::ffi()->zvec_vector_query_set_topk($this->handle, $topk);
        return $this;
    }

    /**
     * @return self For method chaining
     * @throws ZVecException
     */
    public function setIncludeVector(bool $include): self
    {
        $this->includeVector = $include;
        self::ffi()->zvec_vector_query_set_include_vector($this->handle, $include ? 1 : 0);
        return $this;
    }

    /**
     * @return self For method chaining
     * @throws ZVecException
     */
    public function setFilter(string $filter): self
    {
        $this->filter = $filter;
        self::ffi()->zvec_vector_query_set_filter($this->handle, $filter);
        return $this;
    }

    /**
     * @param string[] $fields

     * @return self For method chaining
     * @throws ZVecException
     */
    public function setOutputFields(array $fields): self
    {
        $ffi = self::ffi();
        $count = count($fields);
        if ($count > 0) {
            [$arr, $count, $cStrings] = ZVec::toCStringArray($ffi, $fields);
            try {
                $ffi->zvec_vector_query_set_output_fields($this->handle, $arr, $count);
            } finally {
                ZVec::freeCStringArray($cStrings);
            }
        }
        return $this;
    }

    private static function ffi(): FFI
    {
        return ZVec::ffi();
    }
}
