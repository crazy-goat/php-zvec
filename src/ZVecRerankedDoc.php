<?php

declare(strict_types=1);

namespace CrazyGoat\ZVec;

if (extension_loaded('zvec')) {
    return;
}

/**
 * Reranked document wrapper with combined score.
 *
 * Returned by reranker implementations (ZVecRrfReRanker,
 * ZVecWeightedReRanker). Wraps the original ZVecDoc and adds
 * combinedScore, sourceRanks (per-field rank), and sourceScores
 * (per-field original score) from multi-vector queries.
 *
 * @see ZVecReRanker
 * @see ZVecRrfReRanker
 * @see ZVecWeightedReRanker
 */
class ZVecRerankedDoc
{
    private ZVecDoc $doc;
    private float $combinedScore;
    /** @var array<string, int> */
    private array $sourceRanks;
    /** @var array<string, float> */
    private array $sourceScores;

    /**
     * @param array<string, int> $sourceRanks Per-field rank of the document
     * @param array<string, float> $sourceScores Per-field original score of
     *        the document
     */
    public function __construct(
        ZVecDoc $doc,
        float $combinedScore,
        array $sourceRanks = [],
        array $sourceScores = []
    ) {
        $this->doc = $doc;
        $this->combinedScore = $combinedScore;
        $this->sourceRanks = $sourceRanks;
        $this->sourceScores = $sourceScores;
    }

    /**
     * @throws ZVecException On FFI error
     */
    public function getPk(): string
    {
        return $this->doc->getPk();
    }

    /**
     * @throws ZVecException On FFI error
     */
    public function getOriginalScore(): float
    {
        return $this->doc->getScore();
    }

    public function getDoc(): ZVecDoc
    {
        return $this->doc;
    }

    public function getCombinedScore(): float
    {
        return $this->combinedScore;
    }

    /**
     * @return array<string, int> Per-field rank of the document
     */
    public function getSourceRanks(): array
    {
        return $this->sourceRanks;
    }

    /**
     * @return array<string, float> Per-field original score of the document
     */
    public function getSourceScores(): array
    {
        return $this->sourceScores;
    }
}
