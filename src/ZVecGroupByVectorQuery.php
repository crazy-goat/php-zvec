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
 * group top-k, radius, linear mode, and filter expressions.
 * Currently limited to single-group queries (no multi-group support).
 * Some query parameter setters (HNSW, IVF, Vamana, Flat) throw
 * ZVecException as they are not supported for group-by queries.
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
     * @throws ZVecException Always: HNSW params are not directly supported for group-by queries.
     */
    public function setHnswParams(int $ef): self
    {
        throw new ZVecException(
            'HNSW params are not directly supported for group-by queries.'
        );
    }

    /**
     * @return self For method chaining
     * @throws ZVecException Always: HNSW RaBitQ params are not directly supported for group-by queries.
     */
    public function setHnswRabitqParams(int $ef): self
    {
        throw new ZVecException(
            'HNSW RaBitQ params are not directly supported for group-by queries.'
        );
    }

    /**
     * @return self For method chaining
     * @throws ZVecException Always: IVF params are not directly supported for group-by queries.
     */
    public function setIvfParams(int $nprobe): self
    {
        throw new ZVecException(
            'IVF params are not directly supported for group-by queries.'
        );
    }

    /**
     * @return self For method chaining
     * @throws ZVecException Always: IVF-RaBitQ params are not directly supported for group-by queries.
     */
    public function setIvfRabitqParams(int $nprobe = 10): self
    {
        throw new ZVecException(
            'IVF-RaBitQ params are not directly supported for group-by queries.'
        );
    }

    /**
     * @return self For method chaining
     * @throws ZVecException Always: Flat mode is not directly supported for group-by queries.
     */
    public function setFlatParams(): self
    {
        throw new ZVecException(
            'Flat mode is not directly supported for group-by queries.'
        );
    }

    /**
     * @return self For method chaining
     * @throws ZVecException Always: Vamana params are not directly supported for group-by queries.
     */
    public function setVamanaParams(int $efSearch): self
    {
        throw new ZVecException(
            'Vamana params are not directly supported for group-by queries.'
        );
    }

    private static function ffi(): FFI
    {
        return ZVec::ffi();
    }
}
