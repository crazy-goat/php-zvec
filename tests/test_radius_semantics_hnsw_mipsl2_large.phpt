--TEST--
setRadius() semantics: METRIC_MIPSL2 on HNSW with large/non-unit vectors keeps inner product >= radius (#275)
--SKIPIF--
<?php
if (extension_loaded('zvec')) die('skip Native zvec extension loaded (use FFI)');
if (!extension_loaded('ffi')) die('skip FFI extension not available');
?>
--FILE--
<?php
require_once __DIR__ . '/../src/ZVec.php';
// LOG_FATAL keeps upstream ERROR lines out of the expected output.
ZVec::init(logType: ZVec::LOG_CONSOLE, logLevel: ZVec::LOG_FATAL);

$base = __DIR__ . '/../test_dbs/radius_mipsl2_large_hnsw_' . uniqid();
$qv = [10.0, 0.0];

// Separate file on purpose: upstream pools the HNSW search context per
// process and denormalizes the radius with the first HNSW metric seen,
// so MIPSL2/HNSW after another HNSW metric in the same process can
// filter with the wrong threshold. Here MIPSL2 is the first (only) HNSW
// metric, which pins the standalone behaviour. Large/non-unit vectors:
// query norm 10, document norms 10 to 20. Raw inner products:
// large [20,0] = 200, diag [6,8] = 60, ortho [0,10] = 0,
// opposite [-10,0] = -100. Upstream answers METRIC_MIPSL2 with the
// InnerProduct metric, so the score is the raw inner product and HNSW
// keeps score >= radius.
function sortedPks(array $docs): string
{
    $pks = array_map(static fn(ZVecDoc $d): string => $d->getPk(), $docs);
    sort($pks);
    return $pks === [] ? '(none)' : implode(',', $pks);
}

try {
    $s = new ZVecSchema('radius_mipsl2_large_hnsw');
    $s->addVectorFp32('v', dimension: 2, metricType: ZVecSchema::METRIC_MIPSL2);
    $c = ZVec::create($base, $s);
    $c->createIndex('v', ZVecIndexParams::forHnsw(ZVecSchema::METRIC_MIPSL2, m: 16, efConstruction: 100));
    foreach ([
        'large' => [20.0, 0.0],
        'diag' => [6.0, 8.0],
        'ortho' => [0.0, 10.0],
        'opposite' => [-10.0, 0.0],
    ] as $pk => $v) {
        $c->insert((new ZVecDoc($pk))->setVectorFp32('v', $v));
    }
    $c->flush();
    $c->optimize();

    $run = static function (?float $radius) use ($c, $qv): string {
        $q = (new ZVecVectorQuery('v', $qv))->setTopk(10);
        if ($radius !== null) {
            $q->setRadius($radius);
        }
        return sortedPks($c->queryVector($q));
    };

    $byPk = [];
    foreach ($c->queryVector((new ZVecVectorQuery('v', $qv))->setTopk(10)) as $d) {
        $byPk[$d->getPk()] = (string)round($d->getScore(), 4);
    }
    ksort($byPk);
    $parts = [];
    foreach ($byPk as $pk => $score) {
        $parts[] = $pk . '=' . $score;
    }
    echo 'MIPSL2/HNSW scores: ', implode(',', $parts), "\n";
    echo 'MIPSL2/HNSW baseline: ', $run(null), "\n";
    // radius <= 0 disables filtering.
    echo 'MIPSL2/HNSW radius=0: ', $run(0.0), "\n";
    // HNSW threshold is radius: 0.5 drops ortho (0) and opposite (-100).
    echo 'MIPSL2/HNSW radius=0.5: ', $run(0.5), "\n";
    // Tight boundary around diag's 60: 60 keeps it, 61 drops it.
    echo 'MIPSL2/HNSW radius=60: ', $run(60.0), "\n";
    echo 'MIPSL2/HNSW radius=61: ', $run(61.0), "\n";
    // Tight boundary around large's 200: 200 keeps it, 201 keeps none.
    echo 'MIPSL2/HNSW radius=200: ', $run(200.0), "\n";
    echo 'MIPSL2/HNSW radius=201: ', $run(201.0), "\n";
    echo 'MIPSL2/HNSW radius=1000: ', $run(1000.0), "\n";
    $c->close();
    echo "PASS\n";
} finally {
    exec('rm -rf ' . escapeshellarg($base));
}
?>
--EXPECT--
MIPSL2/HNSW scores: diag=60,large=200,opposite=-100,ortho=0
MIPSL2/HNSW baseline: diag,large,opposite,ortho
MIPSL2/HNSW radius=0: diag,large,opposite,ortho
MIPSL2/HNSW radius=0.5: diag,large
MIPSL2/HNSW radius=60: diag,large
MIPSL2/HNSW radius=61: large
MIPSL2/HNSW radius=200: large
MIPSL2/HNSW radius=201: (none)
MIPSL2/HNSW radius=1000: (none)
PASS
