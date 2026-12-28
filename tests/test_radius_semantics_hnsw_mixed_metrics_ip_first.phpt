--TEST--
setRadius() semantics: IP first in a fresh process still lets later HNSW L2/COSINE radius queries use their own thresholds (#272)
--SKIPIF--
<?php
if (extension_loaded('zvec')) die('skip Native zvec extension loaded (use FFI)');
if (!extension_loaded('ffi')) die('skip FFI extension not available');
?>
--FILE--
<?php
require_once __DIR__ . '/../src/ZVec.php';
ZVec::init(logType: ZVec::LOG_CONSOLE, logLevel: ZVec::LOG_FATAL);

$base = __DIR__ . '/../test_dbs/radius_hnsw_mixed_ip_first_' . uniqid();
$qv = [1.0, 0.0];
$vecs = [
    'same' => [1.0, 0.0],
    'scaled' => [2.0, 0.0],
    'diag' => [0.6, 0.8],
    'ortho' => [0.0, 1.0],
    'opposite' => [-1.0, 0.0],
];
$metrics = [
    'IP' => ZVecSchema::METRIC_IP,
    'L2' => ZVecSchema::METRIC_L2,
    'COSINE' => ZVecSchema::METRIC_COSINE,
    'MIPSL2' => ZVecSchema::METRIC_MIPSL2,
];

function sortedPks(array $docs): string
{
    $pks = array_map(static fn(ZVecDoc $d): string => $d->getPk(), $docs);
    sort($pks);
    return $pks === [] ? '(none)' : implode(',', $pks);
}

$cols = [];
$paths = [];
try {
    foreach ($metrics as $name => $metric) {
        $path = $base . '_' . strtolower($name);
        $paths[] = $path;
        $schema = new ZVecSchema('radius_hnsw_mixed_ip_first_' . strtolower($name));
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

    echo 'IP/HNSW baseline: ', $run('IP', null), "\n";
    echo 'IP/HNSW radius=0.5: ', $run('IP', 0.5), "\n";
    echo 'L2/HNSW baseline: ', $run('L2', null), "\n";
    echo 'L2/HNSW radius=0.25: ', $run('L2', 0.25), "\n";
    echo 'L2/HNSW radius=1.5: ', $run('L2', 1.5), "\n";
    echo 'COSINE/HNSW baseline: ', $run('COSINE', null), "\n";
    echo 'COSINE/HNSW radius=0.39: ', $run('COSINE', 0.39), "\n";
    echo 'COSINE/HNSW radius=0.41: ', $run('COSINE', 0.41), "\n";
    echo 'MIPSL2/HNSW baseline: ', $run('MIPSL2', null), "\n";
    echo 'MIPSL2/HNSW radius=0.5: ', $run('MIPSL2', 0.5), "\n";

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
IP/HNSW baseline: diag,opposite,ortho,same,scaled
IP/HNSW radius=0.5: diag,same,scaled
L2/HNSW baseline: diag,opposite,ortho,same,scaled
L2/HNSW radius=0.25: same
L2/HNSW radius=1.5: diag,same,scaled
COSINE/HNSW baseline: diag,opposite,ortho,same,scaled
COSINE/HNSW radius=0.39: same,scaled
COSINE/HNSW radius=0.41: diag,same,scaled
MIPSL2/HNSW baseline: diag,opposite,ortho,same,scaled
MIPSL2/HNSW radius=0.5: diag,same,scaled
PASS
