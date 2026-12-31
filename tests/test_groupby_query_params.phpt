--TEST--
GroupByVectorQuery: index-specific query params (ef/nprobe/listSize/prefetch) (#199)
--SKIPIF--
<?php
if (extension_loaded('zvec')) die('skip Native zvec extension loaded (use FFI)');
if (!extension_loaded('ffi')) die('skip FFI extension not available');
?>
--FILE--
<?php
require_once __DIR__ . '/../src/ZVec.php';
// LOG_FATAL keeps upstream ERROR log lines (e.g. the group_by not-supported
// message below) out of the expected output; failures still throw.
ZVec::init(logType: ZVec::LOG_CONSOLE, logLevel: ZVec::LOG_FATAL);

$base = __DIR__ . '/../test_dbs/groupby_params_' . uniqid();
$paths = [];

function makeCollection(string $path, ZVecIndexParams $indexParams, array &$paths): ZVec
{
    $paths[] = $path;
    $schema = new ZVecSchema('gb_params_test');
    $schema->addString('category', nullable: false, withInvertIndex: true)
        ->addVectorFp32('v', dimension: 4, metricType: ZVecSchema::METRIC_IP);
    $c = ZVec::create($path, $schema);
    $c->createIndex('v', $indexParams);
    foreach ([
        ['a1', 'electronics', [1.0, 0.0, 0.0, 0.0]],
        ['a2', 'electronics', [0.9, 0.1, 0.0, 0.0]],
        ['b1', 'books', [0.0, 1.0, 0.0, 0.0]],
        ['b2', 'books', [0.1, 0.9, 0.0, 0.0]],
    ] as [$pk, $cat, $vec]) {
        $doc = new ZVecDoc($pk);
        $doc->setString('category', $cat)->setVectorFp32('v', $vec);
        $c->insert($doc);
    }
    $c->optimize();
    return $c;
}

function groupSummary(array $groups): string
{
    $parts = [];
    foreach ($groups as $g) {
        $parts[] = $g['group_value'] . ':' . count($g['docs']);
    }
    sort($parts);
    return implode(',', $parts);
}

function runGroupBy(ZVec $c, ZVecGroupByVectorQuery $q): string
{
    try {
        return groupSummary($c->groupByVectorQuery($q));
    } catch (ZVecException $e) {
        // Upstream group_by search rejects IVF/Vamana/DiskANN fields outright,
        // with or without query params (index.cc: "group_by search is not
        // supported for this index type"). Pin that distinction here.
        return str_contains($e->getMessage(), 'Failed to search vector')
            ? 'rejected-unsupported'
            : 'rejected-other: ' . $e->getMessage();
    }
}

try {
    // Setter state only: runtime RaBitQ coverage lives in
    // tests/test_groupby_query_params_rabitq.phpt.
    $q = (new ZVecGroupByVectorQuery('v', [1.0, 0.0, 0.0, 0.0], 'category'))->setHnswRabitqParams(ef: 123);
    echo "hnsw-rabitq state: type={$q->queryParamType} ef={$q->hnswEf}\n";

    $q = (new ZVecGroupByVectorQuery('v', [1.0, 0.0, 0.0, 0.0], 'category'))->setIvfRabitqParams(nprobe: 16);
    echo "ivf-rabitq state: type={$q->queryParamType} nprobe={$q->ivfNprobe}\n";

    try {
        (new ZVecGroupByVectorQuery('v', [1.0, 0.0, 0.0, 0.0], 'category'))->setIvfRabitqParams(0);
        echo "ivf-rabitq nprobe=0: NOT REJECTED\n";
    } catch (ZVecException) {
        echo "ivf-rabitq nprobe=0: rejected\n";
    }

    $q = (new ZVecGroupByVectorQuery('v', [1.0, 0.0, 0.0, 0.0], 'category'))->setHnswPrefetch(256, 4);
    echo "hnsw-prefetch state: offset={$q->prefetchOffset} lines={$q->prefetchLines}\n";

    try {
        (new ZVecGroupByVectorQuery('v', [1.0, 0.0, 0.0, 0.0], 'category'))->setVamanaPrefetch(-1, 4);
        echo "vamana-prefetch negative: NOT REJECTED\n";
    } catch (ZVecException) {
        echo "vamana-prefetch negative: rejected\n";
    }

    $mk = static fn(): ZVecGroupByVectorQuery => new ZVecGroupByVectorQuery(
        'v', [1.0, 0.0, 0.0, 0.0], 'category', groupCount: 2, groupTopk: 2
    );

    // Flat index + setFlatParams()
    $c = makeCollection($base . '_flat', ZVecIndexParams::forFlat(ZVecSchema::METRIC_IP), $paths);
    echo "flat: " . runGroupBy($c, $mk()->setFlatParams()) . "\n";

    // HNSW params on a Flat index must be rejected upstream: this proves the
    // params object actually reaches upstream instead of being dropped.
    try {
        $c->groupByVectorQuery($mk()->setHnswParams(ef: 100));
        echo "hnsw-on-flat: NOT REJECTED\n";
    } catch (ZVecException) {
        echo "hnsw-on-flat: rejected\n";
    }
    $c->close();

    // HNSW index + setHnswParams(). The radius cases pin the stored-settings
    // merge in both call orders: radius 0.5 keeps only the electronics docs
    // (distance < 0.5), so a dropped radius would show up as both groups.
    $c = makeCollection($base . '_hnsw', ZVecIndexParams::forHnsw(ZVecSchema::METRIC_IP, m: 16, efConstruction: 100), $paths);
    $q = $mk()->setHnswParams(ef: 100);
    echo "hnsw ef: " . runGroupBy($c, $q) . " type={$q->queryParamType} ef={$q->hnswEf}\n";
    echo "hnsw prefetch-first: " . runGroupBy($c, $mk()->setHnswPrefetch(256, 4)->setHnswParams(ef: 100)) . "\n";
    echo "hnsw params-first radius: " . runGroupBy($c, $mk()->setHnswParams(ef: 100)->setRadius(0.5)) . "\n";
    echo "hnsw radius-first params: " . runGroupBy($c, $mk()->setRadius(0.5)->setHnswParams(ef: 100)) . "\n";
    $c->close();

    // IVF/Vamana/DiskANN: upstream group_by search does not support these
    // index types at all, so plain and parametrised queries fail alike.
    // The setters must still accept and record the params (C API parity).
    $c = makeCollection($base . '_ivf', ZVecIndexParams::forIvf(ZVecSchema::METRIC_IP, nList: 16, nIters: 10), $paths);
    echo "ivf plain: " . runGroupBy($c, $mk()) . "\n";
    $q = $mk()->setIvfParams(nprobe: 4);
    echo "ivf nprobe: " . runGroupBy($c, $q) . " type={$q->queryParamType} nprobe={$q->ivfNprobe}\n";
    $c->close();

    $c = makeCollection($base . '_vamana', ZVecIndexParams::forVamana(ZVecSchema::METRIC_IP, maxDegree: 32, searchListSize: 50), $paths);
    echo "vamana plain: " . runGroupBy($c, $mk()) . "\n";
    $q = $mk()->setVamanaParams(efSearch: 64);
    echo "vamana ef: " . runGroupBy($c, $q) . " type={$q->queryParamType} ef={$q->hnswEf}\n";
    $c->close();

    $c = makeCollection($base . '_diskann', ZVecIndexParams::forDiskAnn(ZVecSchema::METRIC_IP, maxDegree: 32, listSize: 100, pqChunkNum: 0), $paths);
    echo "diskann plain: " . runGroupBy($c, $mk()) . "\n";
    $q = $mk()->setDiskAnnParams(listSize: 200);
    echo "diskann listSize: " . runGroupBy($c, $q) . " type={$q->queryParamType} listSize={$q->diskAnnListSize}\n";
    $c->close();

    echo "PASS\n";
} finally {
    foreach ($paths as $p) {
        exec("rm -rf " . escapeshellarg($p));
    }
}
?>
--EXPECT--
hnsw-rabitq state: type=4 ef=123
ivf-rabitq state: type=7 nprobe=16
ivf-rabitq nprobe=0: rejected
hnsw-prefetch state: offset=256 lines=4
vamana-prefetch negative: rejected
flat: books:2,electronics:2
hnsw-on-flat: rejected
hnsw ef: books:2,electronics:2 type=1 ef=100
hnsw prefetch-first: books:2,electronics:2
hnsw params-first radius: electronics:2
hnsw radius-first params: electronics:2
ivf plain: rejected-unsupported
ivf nprobe: rejected-unsupported type=2 nprobe=4
vamana plain: rejected-unsupported
vamana ef: rejected-unsupported type=5 ef=64
diskann plain: rejected-unsupported
diskann listSize: rejected-unsupported type=6 listSize=200
PASS
