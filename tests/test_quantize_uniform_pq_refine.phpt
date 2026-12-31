--TEST--
Uniform and PQ/OPQ quantization, refine storage and refiner scale factor (#366, #367, #368, #369)
--SKIPIF--
<?php
if (extension_loaded('zvec')) die('skip Native zvec extension loaded (use FFI)');
if (!extension_loaded('ffi')) die('skip FFI extension not available');
?>
--FILE--
<?php
require_once __DIR__ . '/../src/ZVec.php';
ZVec::init(logType: ZVec::LOG_CONSOLE, logLevel: ZVec::LOG_FATAL);

$path = __DIR__ . '/../test_dbs/quantize_uniform_pq_' . uniqid();
const DIM = 16;
const N = 1200;
$l2 = ZVecSchema::METRIC_L2;
$ip = ZVecSchema::METRIC_IP;

mt_srand(7);
$vectors = [];
for ($i = 0; $i < N; $i++) {
    $v = [];
    for ($j = 0; $j < DIM; $j++) {
        $v[] = mt_rand(0, 255);
    }
    $vectors[$i] = $v;
}

$exact = function (int $metric, array $q) use ($vectors): array {
    $s = [];
    foreach ($vectors as $i => $v) {
        $d = 0;
        foreach ($v as $j => $x) {
            $d += $metric === ZVecSchema::METRIC_L2 ? ($x - $q[$j]) ** 2 : -$x * $q[$j];
        }
        $s["d$i"] = $d;
    }
    asort($s);
    return array_slice(array_keys($s), 0, 10);
};

$build = function (string $name, int $metric, ZVecIndexParams $params) use ($path, $vectors): ZVec {
    $schema = new ZVecSchema('q');
    $schema->addInt64('id', nullable: false)->addVectorFp32('v', dimension: DIM, metricType: $metric);
    $c = ZVec::create("$path/$name", $schema);
    foreach (array_chunk($vectors, 400, true) as $chunk) {
        $docs = [];
        foreach ($chunk as $i => $v) {
            $docs[] = (new ZVecDoc("d$i"))->setInt64('id', $i)->setVectorFp32('v', $v);
        }
        $c->insert(...$docs);
    }
    $c->optimize();
    $c->createIndex('v', $params);
    $c->optimize();
    return $c;
};

// Average share of the exact top 10 found, over 10 stored vectors as queries.
$recall = function (ZVec $c, int $metric, ?callable $tune = null) use ($vectors, $exact): float {
    $hit = 0;
    for ($i = 0; $i < 10; $i++) {
        $q = (new ZVecVectorQuery('v', $vectors[$i]))->setTopk(10);
        if ($tune !== null) {
            $tune($q);
        }
        $got = array_map(fn($d) => $d->getPk(), $c->queryVector($q));
        $hit += count(array_intersect($got, $exact($metric, $vectors[$i])));
    }
    return $hit / 100;
};

$refine = fn($q) => $q->setUsingRefiner(true)->setRefinerScaleFactor(10);

mkdir($path);
try {
    $pq = ZVec::QUANTIZE_PQ;
    $cases = [
        'uint8 hnsw' => [$l2, fn() => ZVecIndexParams::forHnsw($l2, quantizeType: ZVec::QUANTIZE_UNIFORM_UINT8)],
        'uint7 hnsw' => [$l2, fn() => ZVecIndexParams::forHnsw($l2, quantizeType: ZVec::QUANTIZE_UNIFORM_UINT7)],
        'uint4 hnsw' => [$l2, fn() => ZVecIndexParams::forHnsw($l2, quantizeType: ZVec::QUANTIZE_UNIFORM_UINT4)],
        'uint8 vamana' => [$l2, fn() => ZVecIndexParams::forVamana($l2, quantizeType: ZVec::QUANTIZE_UNIFORM_UINT8)],
        'pq8 hnsw' => [$l2, fn() => ZVecIndexParams::forHnsw($l2, quantizeType: $pq)->setPqParams(8, 8)],
        'pq4 hnsw' => [$ip, fn() => ZVecIndexParams::forHnsw($ip, quantizeType: $pq)->setPqParams(16, 4)],
        'pq8 ivf' => [$l2, fn() => ZVecIndexParams::forIvf($l2, nList: 4, quantizeType: $pq)->setPqParams(8, 8)],
        'pq4 fastscan ivf' => [$l2, fn() => ZVecIndexParams::forIvf($l2, nList: 4, quantizeType: $pq)->setPqParams(16, 4, true)],
        'opq rotate first' => [$l2, fn() => ZVecIndexParams::forHnsw($l2, quantizeType: $pq)->setQuantizerEnableRotate(true)->setPqParams(16, 4)],
        'opq rotate last' => [$l2, fn() => ZVecIndexParams::forIvf($l2, nList: 4, quantizeType: $pq)->setPqParams(16, 4)->setQuantizerEnableRotate(true)],
        'refine fp16' => [$l2, fn() => ZVecIndexParams::forHnsw($l2, quantizeType: ZVec::QUANTIZE_INT8)->setRefineStorage(ZVec::TYPE_VECTOR_FP16)],
        'refine uint8' => [$l2, fn() => ZVecIndexParams::forHnsw($l2, quantizeType: ZVec::QUANTIZE_INT8)->setRefineStorage(ZVec::TYPE_VECTOR_UINT8, true)],
        'refine vamana' => [$l2, fn() => ZVecIndexParams::forVamana($l2, quantizeType: ZVec::QUANTIZE_INT8)->setRefineStorage(ZVec::TYPE_VECTOR_FP32, true)],
    ];
    foreach ($cases as $name => [$metric, $params]) {
        $dir = strtr($name, ' ', '_');
        $c = $build($dir, $metric, $params());
        $live = $recall($c, $metric, $refine);
        $c->close();
        $c = ZVec::open("$path/$dir");
        $reopened = $recall($c, $metric, $refine);
        $ok = $live >= 0.9 && $reopened >= 0.9;
        echo "$name: ", $ok ? 'ok' : "FAIL live=$live reopened=$reopened", "\n";
        if ($name === 'pq4 hnsw') {
            // The scale factor must reach zvec, whatever the setter order is.
            $low = fn($q) => $q->setUsingRefiner(true)->setRefinerScaleFactor(0.5)->setHnswParams(200);
            $high = fn($q) => $q->setHnswParams(200)->setRefinerScaleFactor(20)->setUsingRefiner(true);
            $a = $recall($c, $metric, $low);
            $b = $recall($c, $metric, $high);
            echo 'scale factor changes recall: ', $b > $a ? 'ok' : "FAIL low=$a high=$b", "\n";
        }
        $c->close();
    }

    // zvec rejects combinations it does not support.
    $schema = new ZVecSchema('bad');
    $schema->addInt64('id', nullable: false)->addVectorFp32('v', dimension: DIM, metricType: $l2);
    $c = ZVec::create("$path/bad", $schema);
    $bad = [
        'uniform flat' => fn() => ZVecIndexParams::forFlat($l2, ZVec::QUANTIZE_UNIFORM_UINT8),
        'uniform ivf' => fn() => ZVecIndexParams::forIvf($l2, quantizeType: ZVec::QUANTIZE_UNIFORM_UINT8),
        'uniform ip' => fn() => ZVecIndexParams::forHnsw($ip, quantizeType: ZVec::QUANTIZE_UNIFORM_UINT8),
        'pq vamana' => fn() => ZVecIndexParams::forVamana($l2, quantizeType: $pq),
        'pq chunks > dim' => fn() => ZVecIndexParams::forHnsw($l2, quantizeType: $pq)->setPqParams(DIM + 1),
        'fastscan hnsw' => fn() => ZVecIndexParams::forHnsw($l2, quantizeType: $pq)->setPqParams(16, 4, true),
        'pq bits' => fn() => ZVecIndexParams::forHnsw($l2, quantizeType: $pq)->setPqParams(8, 5),
        'fastscan 8 bits' => fn() => ZVecIndexParams::forIvf($l2, quantizeType: $pq)->setPqParams(8, 8, true),
        'pq chunks 0' => fn() => ZVecIndexParams::forHnsw($l2, quantizeType: $pq)->setPqParams(0),
        'pq chunks 2^32+8' => fn() => ZVecIndexParams::forHnsw($l2, quantizeType: $pq)->setPqParams(4294967304),
        'refine type' => fn() => ZVecIndexParams::forHnsw($l2)->setRefineStorage(ZVec::TYPE_VECTOR_INT8),
        'refine ivf' => fn() => ZVecIndexParams::forIvf($l2)->setRefineStorage(),
        'refine uint8 ip' => fn() => ZVecIndexParams::forHnsw($ip, quantizeType: ZVec::QUANTIZE_INT8)->setRefineStorage(ZVec::TYPE_VECTOR_UINT8),
    ];
    foreach ($bad as $name => $make) {
        try {
            $c->createIndex('v', $make());
            echo "$name: accepted\n";
        } catch (ZVecException) {
            echo "$name: rejected\n";
        }
    }
    foreach ([-1.0, NAN, INF] as $value) {
        foreach ([new ZVecVectorQuery('v', [1.0]), new ZVecGroupByVectorQuery('v', [1.0], 'id')] as $q) {
            try {
                $q->setRefinerScaleFactor($value);
                echo "scale factor $value: accepted\n";
            } catch (ZVecException) {
            }
        }
    }
    $c->close();
} finally {
    exec('rm -rf ' . escapeshellarg($path));
}
?>
--EXPECT--
uint8 hnsw: ok
uint7 hnsw: ok
uint4 hnsw: ok
uint8 vamana: ok
pq8 hnsw: ok
pq4 hnsw: ok
scale factor changes recall: ok
pq8 ivf: ok
pq4 fastscan ivf: ok
opq rotate first: ok
opq rotate last: ok
refine fp16: ok
refine uint8: ok
refine vamana: ok
uniform flat: rejected
uniform ivf: rejected
uniform ip: rejected
pq vamana: rejected
pq chunks > dim: rejected
fastscan hnsw: rejected
pq bits: rejected
fastscan 8 bits: rejected
pq chunks 0: rejected
pq chunks 2^32+8: rejected
refine type: rejected
refine ivf: rejected
refine uint8 ip: rejected
