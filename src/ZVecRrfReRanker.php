<?php

declare(strict_types=1);

namespace CrazyGoat\ZVec;

if (extension_loaded('zvec')) {
    return;
}

require_once __DIR__ . '/ZVecReRanker.php';
require_once __DIR__ . '/ZVecRerankedDoc.php';

/**
 * Reciprocal Rank Fusion (RRF) reranker.
 *
 * Combines results from multiple vector field queries using the RRF
 * scoring formula: score = sum(1 / (rankConstant + rank)) for each
 * document across all fields. Supports a configurable rank constant
 * (default: 60) and top-N results limit.
 *
 * @see ZVecWeightedReRanker For weighted fusion
 * @see ZVecReRanker Interface
 */
class ZVecRrfReRanker implements ZVecReRanker
{
    private int $topn;
    private int $rankConstant;

    public function __construct(int $topn = 10, int $rankConstant = 60)
    {
        $this->topn = $topn;
        $this->rankConstant = $rankConstant;
    }

    public function getTopn(): int
    {
        return $this->topn;
    }

    /**
     * @return self For method chaining
     */
    public function setTopn(int $topn): self
    {
        $this->topn = $topn;
        return $this;
    }

    public function getRankConstant(): int
    {
        return $this->rankConstant;
    }

    /**
     * @return self For method chaining
     */
    public function setRankConstant(int $rankConstant): self
    {
        $this->rankConstant = $rankConstant;
        return $this;
    }

    /**
     * @param array<string, ZVecDoc[]> $queryResults Results per vector field
     *        query, ordered by relevance
     * @return ZVecRerankedDoc[] Reranked results sorted by combined score
     * @throws ZVecException On FFI error
     */
    public function rerank(array $queryResults): array
    {
        if (empty($queryResults)) {
            return [];
        }

        $docScores = [];

        foreach ($queryResults as $fieldName => $docs) {
            if (!is_array($docs)) {
                continue;
            }

            foreach ($docs as $rank => $doc) {
                if (!($doc instanceof ZVecDoc)) {
                    continue;
                }

                $pk = $doc->getPk();
                $rank = $rank + 1;

                $docScores[$pk] ??= [
                    'ranks' => [],
                    'scores' => [],
                    'doc' => $doc,
                ];

                $docScores[$pk]['ranks'][$fieldName] = $rank;
                $docScores[$pk]['scores'][$fieldName] = $doc->getScore();
            }
        }

        $reranked = [];
        foreach ($docScores as $data) {
            $rrfScore = 0.0;
            foreach ($data['ranks'] as $rank) {
                $rrfScore += 1.0 / ($this->rankConstant + $rank);
            }

            $reranked[] = new ZVecRerankedDoc(
                $data['doc'],
                $rrfScore,
                $data['ranks'],
                $data['scores']
            );
        }

        usort($reranked, fn (ZVecRerankedDoc $a, ZVecRerankedDoc $b) => $b->getCombinedScore() <=> $a->getCombinedScore());

        return array_slice($reranked, 0, $this->topn);
    }
}
