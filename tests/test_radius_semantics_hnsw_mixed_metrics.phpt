--TEST--
setRadius() semantics: mixed HNSW metrics in one process use each field's metric threshold (#272)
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

$base = __DIR__ . '/../test_dbs/radius_hnsw_mixed_' . uniqid();
$qv = [1.0, 0.0];
$vecs = [
    'same' => [1.0, 0.0],
    'scaled' => [2.0, 0.0],
    'diag' => [0.6, 0.8],
    'ortho' => [0.0, 1.0],
    'opposite' => [-1.0, 0.0],
];

function sortedPks(array $docs): string
{
    $pks = array_map(static fn(ZVecDoc $d): string => $d->getPk(), $docs);
    sort($pks);
    return $pks === [] ? '(none)' : implode(',', $pks);
}

$configs = [
    'L2' => [ZVecSchema::METRIC_L2, [0.25, 1.5]],
    'COSINE' => [ZVecSchema::METRIC_COSINE, [0.39, 0.41]],
    'IP' => [ZVecSchema::METRIC_IP, [0.5, 0.61]],
    'MIPSL2' => [ZVecSchema::METRIC_MIPSL2, [0.5, 0.61]],
];

$cols = [];
$paths = [];
try {
    foreach ($configs as $name => [$metric, $_]) {
        $path = $base . '_' . strtolower($name);
        $paths[] = $path;
        $schema = new ZVecSchema('radius_hnsw_mixed_' . strtolower($name));
        $schema->addVectorFp32('v', dimension: 2, metricType: $metric);
        $c = ZVec::create($path, $schema);
        $c->createIndex('v', ZVecIndexParams::forHnsw($metric, m: 16, efConstruction: 100));
        foreach ($vecs as $pk => $v) {
            $c->insert((new ZVecDoc($pk))->setVectorFp32('v', $v));
        }
        $c->flush();
        $c->optimize();
        $cols[$name] = $c;
    }

    $run = static function (string $name, ?float $radius) use ($cols, $qv): string {
        $q = (new ZVecVectorQuery('v', $qv))->setTopk(10);
        if ($radius !== null) {
            $q->setRadius($radius);
        }
        return sortedPks($cols[$name]->queryVector($q));
    };

    // Forward order: L2 -> COSINE -> IP -> MIPSL2, all in one process.
    // The expected result for every radius is computed from its own metric:
    // L2 keeps squared distance <= radius, COSINE keeps 1 - cos <= radius,
    // IP and MIPSL2 keep inner product >= radius.
    foreach ($configs as $name => [$metric, $radii]) {
        echo $name, '/HNSW baseline: ', $run($name, null), "\n";
        foreach ($radii as $radius) {
            echo $name, '/HNSW radius=', $radius, ': ', $run($name, $radius), "\n";
        }
    }

    // Reverse order exercises the other pool transition (MIPSL2 -> IP -> COSINE -> L2).
    foreach (array_reverse(array_keys($configs)) as $name) {
        $radius = $configs[$name][1][0];
        echo 'reverse ', $name, '/HNSW radius=', $radius, ': ', $run($name, $radius), "\n";
    }

    foreach ($cols as $c) {
        $c->close();
    }
    echo "PASS\n";
} finally {
    // $run captures $cols and $c still holds the last collection, so drop all three.
    unset($run, $cols, $c);
    foreach ($paths as $path) {
        exec('rm -rf ' . escapeshellarg($path));
    }
    exec('rm -rf ' . escapeshellarg($base));
}
?>
--EXPECT--
L2/HNSW baseline: diag,opposite,ortho,same,scaled
L2/HNSW radius=0.25: same
L2/HNSW radius=1.5: diag,same,scaled
COSINE/HNSW baseline: diag,opposite,ortho,same,scaled
COSINE/HNSW radius=0.39: same,scaled
COSINE/HNSW radius=0.41: diag,same,scaled
IP/HNSW baseline: diag,opposite,ortho,same,scaled
IP/HNSW radius=0.5: diag,same,scaled
IP/HNSW radius=0.61: same,scaled
MIPSL2/HNSW baseline: diag,opposite,ortho,same,scaled
MIPSL2/HNSW radius=0.5: diag,same,scaled
MIPSL2/HNSW radius=0.61: same,scaled
reverse MIPSL2/HNSW radius=0.5: diag,same,scaled
reverse IP/HNSW radius=0.5: diag,same,scaled
reverse COSINE/HNSW radius=0.39: same,scaled
reverse L2/HNSW radius=0.25: same
PASS
