--TEST--
GroupByVectorQuery: RaBitQ indexes support plain and parametrised group-by (#265)
--CAPTURE_STDIO--
STDOUT
--DESCRIPTION--
Building a RaBitQ index makes the bundled rabitqlib print "FhtKacRotator is
selected" on stderr from a C++ static initialiser. CAPTURE_STDIO STDOUT keeps
that chatter out of the compared output; it cannot be silenced from PHP.
--SKIPIF--
<?php
if (PHP_OS_FAMILY !== 'Linux' || php_uname('m') !== 'x86_64') {
    die('skip RaBitQ is supported on Linux x86_64 only');
}
if (!extension_loaded('ffi') && !extension_loaded('FFI')) die('skip FFI extension not available');
?>
--FILE--
<?php
require_once __DIR__ . '/../src/ZVec.php';
ZVec::init(logType: ZVec::LOG_CONSOLE, logLevel: ZVec::LOG_FATAL);

$base = __DIR__ . '/../test_dbs/groupby_rabitq_' . uniqid();
$paths = [];

function makeRabitqCollection(string $path, ZVecIndexParams $indexParams, array &$paths): ZVec
{
    $paths[] = $path;
    $schema = new ZVecSchema('gb_rabitq_test');
    $schema->addString('category', nullable: false, withInvertIndex: true)
        ->addVectorFp32('v', dimension: 64, metricType: ZVecSchema::METRIC_IP);
    $c = ZVec::create($path, $schema);
    $c->createIndex('v', $indexParams);
    for ($i = 0; $i < 16; $i++) {
        $vec = array_fill(0, 64, 0.0);
        $vec[$i] = 1.0;
        $doc = new ZVecDoc('d' . $i);
        $doc->setString('category', $i < 8 ? 'electronics' : 'books')
            ->setVectorFp32('v', $vec);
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
        return 'rejected: ' . $e->getMessage();
    }
}

try {
    $queryVector = array_fill(0, 64, 0.0);
    $queryVector[0] = 1.0;
    $mk = static fn(): ZVecGroupByVectorQuery => new ZVecGroupByVectorQuery(
        'v', $queryVector, 'category', groupCount: 2, groupTopk: 2
    );

    // HNSW-RaBitQ: group-by works plain and with HNSW-RaBitQ params, unlike
    // IVF/Vamana/DiskANN fields which upstream rejects outright.
    $c = makeRabitqCollection(
        $base . '_hnsw',
        ZVecIndexParams::forHnswRabitq(metricType: ZVecSchema::METRIC_IP, m: 50, efConstruction: 500),
        $paths
    );
    echo 'hnsw-rabitq plain: ' . runGroupBy($c, $mk()) . "\n";
    $q = $mk()->setHnswRabitqParams(ef: 100);
    echo 'hnsw-rabitq ef: ' . runGroupBy($c, $q) . " type={$q->queryParamType} ef={$q->hnswEf}\n";
    try {
        $c->groupByVectorQuery($mk()->setHnswParams(ef: 100));
        echo "hnsw-rabitq wrong-params: NOT REJECTED\n";
    } catch (ZVecException) {
        echo "hnsw-rabitq wrong-params: rejected\n";
    }
    $c->close();

    // IVF-RaBitQ: upstream accepts group-by here even though plain IVF is
    // rejected, so pin the actual runtime behaviour.
    $c = makeRabitqCollection(
        $base . '_ivf',
        ZVecIndexParams::forIvfRabitq(metricType: ZVecSchema::METRIC_IP, nList: 4),
        $paths
    );
    echo 'ivf-rabitq plain: ' . runGroupBy($c, $mk()) . "\n";
    $q = $mk()->setIvfRabitqParams(nprobe: 4);
    echo 'ivf-rabitq nprobe: ' . runGroupBy($c, $q) . " type={$q->queryParamType} nprobe={$q->ivfNprobe}\n";
    try {
        $c->groupByVectorQuery($mk()->setIvfParams(nprobe: 4));
        echo "ivf-rabitq wrong-params: NOT REJECTED\n";
    } catch (ZVecException) {
        echo "ivf-rabitq wrong-params: rejected\n";
    }
    $c->close();

    echo "PASS\n";
} finally {
    foreach ($paths as $p) {
        exec('rm -rf ' . escapeshellarg($p));
    }
}
?>
--EXPECT--
hnsw-rabitq plain: books:2,electronics:2
hnsw-rabitq ef: books:2,electronics:2 type=4 ef=100
hnsw-rabitq wrong-params: rejected
ivf-rabitq plain: books:2,electronics:2
ivf-rabitq nprobe: books:2,electronics:2 type=7 nprobe=4
ivf-rabitq wrong-params: rejected
PASS
