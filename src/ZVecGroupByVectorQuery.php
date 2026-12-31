<?php

declare(strict_types=1);

namespace CrazyGoat\ZVec;

use FFI;

if (extension_loaded('zvec')) {
    return;
}

/**
 * Group-by query builder for vector search.
 *
 * Groups results by a field value. Supports setting group count,
 * group top-k, radius, linear mode, filter expressions, and the
 * index-specific query parameters (HNSW ef, IVF nprobe, Flat,
 * Vamana, DiskANN, the RaBitQ variants, and search-time prefetch)
 * with the same semantics as ZVecVectorQuery.
 *
 * @see ZVecVectorQuery
 * @see ZVec::groupByQuery()
 */
class ZVecGroupByVectorQuery implements ZVecQueryInterface
{
    private FFI\CData $handle;
    private bool $closed = false;

    public string $fieldName;

    /**
     * @var float[]|int[]
     */
    public array $vector;

    public int $queryParamType;
    public int $hnswEf;
    public int $ivfNprobe;
    public float $radius;
    public bool $isLinear;
    public bool $isUsingRefiner;
    public ?int $prefetchOffset = null;
    public ?int $prefetchLines = null;
    public ?int $diskAnnListSize = null;
    public ?int $topk = null;
    public ?bool $includeVector = null;
    public ?string $filter = null;

    /**
     * @param float[] $vector

     * @throws ZVecException
     */
    public function __construct(string $fieldName, array $vector, string $groupByField, int $groupCount = 2, int $groupTopk = 3)
    {
        if ($fieldName === '') {
            throw new ZVecException('Field name must not be empty');
        }
        if ($groupByField === '') {
            throw new ZVecException('Group by field must not be empty');
        }
        if ($groupCount <= 0) {
            throw new ZVecException("groupCount must be a positive integer, got: {$groupCount}");
        }
        if ($groupTopk <= 0) {
            throw new ZVecException("groupTopk must be a positive integer, got: {$groupTopk}");
        }
        $ffi = self::ffi();
        $this->handle = $ffi->zvec_group_by_vector_query_create();
        $this->fieldName = $fieldName;
        $this->vector = $vector;
        $this->queryParamType = ZVec::QUERY_PARAM_NONE;
        $this->hnswEf = 200;
        $this->ivfNprobe = 10;
        $this->radius = 0.0;
        $this->isLinear = false;
        $this->isUsingRefiner = false;

        $ffi->zvec_group_by_vector_query_set_field_name($this->handle, $fieldName);
        $ffi->zvec_group_by_vector_query_set_group_by_field($this->handle, $groupByField);
        $ffi->zvec_group_by_vector_query_set_group_count($this->handle, $groupCount);
        $ffi->zvec_group_by_vector_query_set_group_topk($this->handle, $groupTopk);

        $dim = count($vector);
        if ($dim > 0) {
            $data = $ffi->new("float[$dim]");
            foreach ($vector as $i => $v) {
                $data[$i] = (float)$v;
            }
            $ffi->zvec_group_by_vector_query_set_vector_fp32($this->handle, $data, $dim);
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

    /** @throws ZVecException */
    public function free(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        try {
            self::ffi()->zvec_group_by_vector_query_free($this->handle);
        } catch (\Throwable) {
        }
    }

    /**
     * @return self For method chaining
     * @throws ZVecException
     */
    public function setGroupByField(string $field): self
    {
        self::ffi()->zvec_group_by_vector_query_set_group_by_field($this->handle, $field);
        return $this;
    }

    /**
     * @return self For method chaining
     * @throws ZVecException
     */
    public function setGroupCount(int $count): self
    {
        self::ffi()->zvec_group_by_vector_query_set_group_count($this->handle, $count);
        return $this;
    }

    /**
     * @return self For method chaining
     * @throws ZVecException
     */
    public function setGroupTopk(int $topk): self
    {
        self::ffi()->zvec_group_by_vector_query_set_group_topk($this->handle, $topk);
        return $this;
    }

    /**
     * GroupByVectorQuery does not support general topk; use setGroupTopk() instead.

     * @return self For method chaining
     * @throws ZVecException
     */
    public function setTopk(int $topk): self
    {
        throw new ZVecException(
            'topk is not supported for group-by queries. Use setGroupTopk() to control results per group.'
        );
    }

    /**
     * Set the range-search radius.
     *
     * Same semantics as {@see ZVecVectorQuery::setRadius()}: upstream
     * compares the radius against an internal distance, so its meaning
     * depends on the field's metric and index type (Flat and HNSW
     * fields). Group-by supports Flat, HNSW, HNSW-RaBitQ and IVF-RaBitQ
     * fields. On a METRIC_IP or
     * METRIC_MIPSL2 field a radius of 100.0 keeps only documents with
     * inner product >= 100.0 — for a unit-norm query vector and
     * unit-norm documents no document qualifies, so no groups are
     * returned. This is the case found in
     * #199 / PR #263, where the grouped HNSW/IP probe with
     * setRadius(100.0) returned zero documents.
     *
     * A $radius <= 0 disables radius filtering.
     *
     * @param float $radius Radius in the metric/index space of
     *                      ZVecVectorQuery::setRadius()
     *
     * @return self For method chaining
     * @throws ZVecException
     */
    public function setRadius(float $radius): self
    {
        $this->radius = $radius;
        self::ffi()->zvec_group_by_vector_query_set_radius($this->handle, $radius);
        return $this;
    }

    /**
     * @return self For method chaining
     * @throws ZVecException
     */
    public function setLinear(bool $linear): self
    {
        $this->isLinear = $linear;
        self::ffi()->zvec_group_by_vector_query_set_is_linear($this->handle, $linear ? 1 : 0);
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
        self::ffi()->zvec_group_by_vector_query_set_using_refiner($this->handle, $refiner ? 1 : 0);
        return $this;
    }

    /**
     * Set how many candidates the refiner re-checks, as a multiple of top-k.
     *
     * A larger value improves recall and makes the query slower. 0 selects the
     * default of the index type. Has an effect only with setUsingRefiner(true).
     * The call order relative to set*Params() does not matter.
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
        self::ffi()->zvec_group_by_vector_query_set_refiner_scale_factor($this->handle, $scaleFactor);
        return $this;
    }

    /**
     * @return self For method chaining
     * @throws ZVecException
     */
    public function setIncludeVector(bool $include): self
    {
        self::ffi()->zvec_group_by_vector_query_set_include_vector($this->handle, $include ? 1 : 0);
        return $this;
    }

    /**
     * @return self For method chaining
     * @throws ZVecException
     */
    public function setFilter(string $filter): self
    {
        self::ffi()->zvec_group_by_vector_query_set_filter($this->handle, $filter);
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
                $ffi->zvec_group_by_vector_query_set_output_fields($this->handle, $arr, $count);
            } finally {
                ZVec::freeCStringArray($cStrings);
            }
        }
        return $this;
    }

    /**
     * @return self For method chaining
     * @throws ZVecException
     */
    public function setHnswParams(int $ef): self
    {
        $this->queryParamType = ZVec::QUERY_PARAM_HNSW;
        $this->hnswEf = $ef;
        self::ffi()->zvec_group_by_vector_query_set_hnsw_ef($this->handle, $ef);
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
        self::ffi()->zvec_group_by_vector_query_set_hnsw_prefetch($this->handle, $prefetchOffset, $prefetchLines);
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
        self::ffi()->zvec_group_by_vector_query_set_hnsw_rabitq_ef($this->handle, $ef);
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
        self::ffi()->zvec_group_by_vector_query_set_ivf_nprobe($this->handle, $nprobe);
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
        self::ffi()->zvec_group_by_vector_query_set_ivf_rabitq_nprobe($this->handle, $nprobe);
        return $this;
    }

    /**
     * @return self For method chaining
     * @throws ZVecException
     */
    public function setFlatParams(): self
    {
        $this->queryParamType = ZVec::QUERY_PARAM_FLAT;
        self::ffi()->zvec_group_by_vector_query_set_flat_mode($this->handle);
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
        self::ffi()->zvec_group_by_vector_query_set_vamana_ef_search($this->handle, $efSearch);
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
        self::ffi()->zvec_group_by_vector_query_set_vamana_prefetch($this->handle, $prefetchOffset, $prefetchLines);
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
        self::ffi()->zvec_group_by_vector_query_set_diskann_list_size($this->handle, $listSize);
        return $this;
    }

    private static function ffi(): FFI
    {
        return ZVec::ffi();
    }
}
