--TEST--
setRadius() semantics: METRIC_L2 on HNSW keeps squared distance <= radius (#201)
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

$base = __DIR__ . '/../test_dbs/radius_hnsw_l2_' . uniqid();
$qv = [1.0, 0.0];

// Separate file on purpose: upstream pools the HNSW search context per
// process and denormalizes the radius with the first HNSW metric it sees,
// so a second distance metric in the same process can filter with the
// wrong threshold. See test_radius_semantics.phpt for IP on HNSW and
// test_radius_semantics_hnsw_mipsl2.phpt for MIPSL2 on HNSW.
function sortedPks(array $docs): string
{
    $pks = array_map(static fn(ZVecDoc $d): string => $d->getPk(), $docs);
    sort($pks);
    return $pks === [] ? '(none)' : implode(',', $pks);
}

try {
    $s = new ZVecSchema('radius_hnsw_l2');
    $s->addVectorFp32('v', dimension: 2, metricType: ZVecSchema::METRIC_L2);
    $c = ZVec::create($base, $s);
    $c->createIndex('v', ZVecIndexParams::forHnsw(ZVecSchema::METRIC_L2, m: 16, efConstruction: 100));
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

    echo 'L2/HNSW baseline: ', $run(null), "\n";
    echo 'L2/HNSW radius=0.25: ', $run(0.25), "\n";
    // Discriminating radius: squared distance keeps ortho (2) out at 1.5,
    // Euclidean distance (sqrt(2) ~= 1.414) would keep it in.
    echo 'L2/HNSW radius=1.5: ', $run(1.5), "\n";
    echo 'L2/HNSW radius=100: ', $run(100.0), "\n";
    $c->close();
    echo "PASS\n";
} finally {
    exec('rm -rf ' . escapeshellarg($base));
}
?>
--EXPECT--
L2/HNSW baseline: diag,opposite,ortho,same,scaled
L2/HNSW radius=0.25: same
L2/HNSW radius=1.5: diag,same,scaled
L2/HNSW radius=100: diag,opposite,ortho,same,scaled
PASS