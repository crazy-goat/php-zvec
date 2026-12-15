--TEST--
setRadius() semantics: grouped HNSW/METRIC_IP radius 100.0 returns no groups for this dataset (#201, from #199/PR #263)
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

$base = __DIR__ . '/../test_dbs/radius_gb_hnsw_ip_' . uniqid();
$qv = [1.0, 0.0];

// Grouped pin for the HNSW/METRIC_IP radius semantics found in #199
// (PR #263): with setHnswParams() the radius keeps inner product
// >= radius, so 0.5 keeps only the electronics group and 100.0 keeps
// nothing (max inner product here is 1). Separate file so IP is the
// first (only) HNSW metric in this process — upstream pools the HNSW
// context per process and denormalizes with the first metric seen.
function groupSummary(array $groups): string
{
    $parts = [];
    foreach ($groups as $g) {
        $parts[] = $g['group_value'] . ':' . count($g['docs']);
    }
    sort($parts);
    return $parts === [] ? '(none)' : implode(',', $parts);
}

try {
    $s = new ZVecSchema('radius_gb_hnsw_ip');
    $s->addString('category', nullable: false, withInvertIndex: true)
        ->addVectorFp32('v', dimension: 2, metricType: ZVecSchema::METRIC_IP);
    $c = ZVec::create($base, $s);
    $c->createIndex('v', ZVecIndexParams::forHnsw(ZVecSchema::METRIC_IP, m: 16, efConstruction: 100));
    foreach ([
        ['e1', 'electronics', [1.0, 0.0]],
        ['e2', 'electronics', [0.9, 0.1]],
        ['b1', 'books', [0.0, 1.0]],
        ['b2', 'books', [0.1, 0.9]],
    ] as [$pk, $cat, $vec]) {
        $c->insert((new ZVecDoc($pk))->setString('category', $cat)->setVectorFp32('v', $vec));
    }
    $c->optimize();

    $mk = static fn(): ZVecGroupByVectorQuery => new ZVecGroupByVectorQuery(
        'v', $qv, 'category', groupCount: 2, groupTopk: 2
    );

    echo 'groupby baseline: ', groupSummary($c->groupByVectorQuery($mk())), "\n";
    echo 'groupby radius=0.5: ', groupSummary($c->groupByVectorQuery($mk()->setHnswParams(ef: 100)->setRadius(0.5))), "\n";
    echo 'groupby radius=100: ', groupSummary($c->groupByVectorQuery($mk()->setHnswParams(ef: 100)->setRadius(100.0))), "\n";
    $c->close();
    echo "PASS\n";
} finally {
    exec('rm -rf ' . escapeshellarg($base));
}
?>
--EXPECT--
groupby baseline: books:2,electronics:2
groupby radius=0.5: electronics:2
groupby radius=100: (none)
PASS