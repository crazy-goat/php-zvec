--TEST--
setRadius() semantics: METRIC_MIPSL2 on HNSW keeps inner product >= radius (#201)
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

$base = __DIR__ . '/../test_dbs/radius_hnsw_mips_' . uniqid();
$qv = [1.0, 0.0];

// Separate file on purpose: upstream pools the HNSW search context per
// process and denormalizes the radius with the first HNSW metric seen,
// so MIPSL2/HNSW after another HNSW metric in the same process would
// filter with the wrong threshold. Here MIPSL2 is the first (only) HNSW
// metric, which pins the standalone behaviour. Query [1,0] inner
// products: same [1,0] = 1, scaled [2,0] = 2, diag [0.6,0.8] = 0.6,
// ortho [0,1] = 0, opposite [-1,0] = -1.
function sortedPks(array $docs): string
{
    $pks = array_map(static fn(ZVecDoc $d): string => $d->getPk(), $docs);
    sort($pks);
    return $pks === [] ? '(none)' : implode(',', $pks);
}

try {
    $s = new ZVecSchema('radius_hnsw_mips');
    $s->addVectorFp32('v', dimension: 2, metricType: ZVecSchema::METRIC_MIPSL2);
    $c = ZVec::create($base, $s);
    $c->createIndex('v', ZVecIndexParams::forHnsw(ZVecSchema::METRIC_MIPSL2, m: 16, efConstruction: 100));
    foreach ([
        'same' => [1.0, 0.0],
        'scaled' => [2.0, 0.0],
        'diag' => [0.6, 0.8],
        'ortho' => [0.0, 1.0],
        'opposite' => [-1.0, 0.0],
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

    echo 'MIPSL2/HNSW baseline: ', $run(null), "\n";
    echo 'MIPSL2/HNSW radius=0.5: ', $run(0.5), "\n";
    echo 'MIPSL2/HNSW radius=100: ', $run(100.0), "\n";
    $c->close();
    echo "PASS\n";
} finally {
    exec('rm -rf ' . escapeshellarg($base));
}
?>
--EXPECT--
MIPSL2/HNSW baseline: diag,opposite,ortho,same,scaled
MIPSL2/HNSW radius=0.5: diag,same,scaled
MIPSL2/HNSW radius=100: (none)
PASS