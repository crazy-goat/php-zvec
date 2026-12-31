--TEST--
#383: a collection opens again after createIndex() adds quantization to a field with data
--SKIPIF--
<?php
if (extension_loaded('zvec')) die('skip Native zvec extension loaded (use FFI)');
if (!extension_loaded('ffi')) die('skip FFI extension not available');
?>
--FILE--
<?php
require_once __DIR__ . '/../src/ZVec.php';
ZVec::init(logType: ZVec::LOG_CONSOLE, logLevel: ZVec::LOG_FATAL);

$path = __DIR__ . '/../test_dbs/bug_0383_' . uniqid();
mkdir($path);
$ip = ZVecSchema::METRIC_IP;
$int8 = ZVec::QUANTIZE_INT8;

mt_srand(1);
$vectors = [];
for ($i = 0; $i < 300; $i++) {
    for ($j = 0; $j < 16; $j++) {
        $vectors[$i][] = mt_rand(0, 255);
    }
    // Unit length, so the inner product of a vector with itself is the highest.
    $norm = sqrt(array_sum(array_map(fn($x) => $x * $x, $vectors[$i])));
    $vectors[$i] = array_map(fn($x) => $x / $norm, $vectors[$i]);
}

// The vector itself must come first, with and without the refiner.
$search = function (ZVec $c) use ($vectors): string {
    foreach ([false, true] as $refiner) {
        $q = (new ZVecVectorQuery('v', $vectors[5]))->setTopk(3)->setUsingRefiner($refiner);
        $pk = $c->queryVector($q)[0]->getPk();
        if ($pk !== 'd5') {
            return "wrong result $pk";
        }
    }
    return 'ok';
};

$fill = function (string $name, ?ZVecIndexParams $first) use ($path, $vectors, $ip): ZVec {
    $schema = new ZVecSchema('bug383');
    $schema->addInt64('id', nullable: false)->addVectorFp32('v', dimension: 16, metricType: $ip);
    $c = ZVec::create("$path/$name", $schema);
    if ($first !== null) {
        $c->createIndex('v', $first);
    }
    foreach ($vectors as $i => $v) {
        $c->insert((new ZVecDoc("d$i"))->setInt64('id', $i)->setVectorFp32('v', $v));
    }
    $c->optimize();
    return $c;
};

try {
    $cases = [
        'default to hnsw int8' => [null, ZVecIndexParams::forHnsw($ip, quantizeType: $int8)],
        'default to hnsw fp16' => [null, ZVecIndexParams::forHnsw($ip, quantizeType: ZVec::QUANTIZE_FP16)],
        'default to ivf int8' => [null, ZVecIndexParams::forIvf($ip, nList: 4, quantizeType: $int8)],
        'default to flat int8' => [null, ZVecIndexParams::forFlat($ip, $int8)],
        'ivf to hnsw int8' => [ZVecIndexParams::forIvf($ip, nList: 4), ZVecIndexParams::forHnsw($ip, quantizeType: $int8)],
        'vamana to vamana int8' => [ZVecIndexParams::forVamana($ip), ZVecIndexParams::forVamana($ip, quantizeType: $int8)],
        'flat to hnsw int8' => [ZVecIndexParams::forFlat($ip), ZVecIndexParams::forHnsw($ip, quantizeType: $int8)],
    ];
    foreach ($cases as $name => [$first, $second]) {
        $dir = strtr($name, ' ', '_');
        $c = $fill($dir, $first);
        $c->createIndex('v', $second);
        $live = $search($c);
        $c->close();
        $c = ZVec::open("$path/$dir");
        echo "$name: $live, reopened ", $search($c), "\n";
        $c->close();
    }

    // A rejected request must not touch the current index.
    $c = $fill('rejected', null);
    $before = $c->schema();
    try {
        // RaBitQ quantization needs at least 64 dimensions.
        $c->createIndex('v', ZVecIndexParams::forHnswRabitq($ip));
        echo "accepted\n";
    } catch (ZVecException) {
        echo 'rejected, index ', $c->schema() === $before ? 'unchanged' : 'changed', "\n";
    }
    $c->close();
} finally {
    exec('rm -rf ' . escapeshellarg($path));
}
?>
--EXPECT--
default to hnsw int8: ok, reopened ok
default to hnsw fp16: ok, reopened ok
default to ivf int8: ok, reopened ok
default to flat int8: ok, reopened ok
ivf to hnsw int8: ok, reopened ok
vamana to vamana int8: ok, reopened ok
flat to hnsw int8: ok, reopened ok
rejected, index unchanged
