--TEST--
setRadius() semantics per metric/index: L2 squared, COSINE 1-cos, IP/MIPSL2 Flat >= -radius vs HNSW >= radius (#201)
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

$base = __DIR__ . '/../test_dbs/radius_semantics_' . uniqid();
$qv = [1.0, 0.0];

// Query [1,0] against: same [1,0], scaled [2,0], diag [0.6,0.8],
// ortho [0,1], opposite [-1,0]. Scores per metric:
//   L2:        squared distance 0 / 1 / 0.8 / 2 / 4
//   IP/MIPSL2: inner product   1 / 2 / 0.6 / 0 / -1
//   COSINE:    1 - cosine      0 / 0 / 0.4 / 1 / 2
$vecs = [
    'same' => [1.0, 0.0],
    'scaled' => [2.0, 0.0],
    'diag' => [0.6, 0.8],
    'ortho' => [0.0, 1.0],
    'opposite' => [-1.0, 0.0],
];

function makeCollection(string $path, int $metric, bool $hnsw, array $vecs): ZVec
{
    $s = new ZVecSchema('radius_semantics');
    $s->addVectorFp32('v', dimension: 2, metricType: $metric);
    $c = ZVec::create($path, $s);
    $c->createIndex('v', $hnsw
        ? ZVecIndexParams::forHnsw($metric, m: 16, efConstruction: 100)
        : ZVecIndexParams::forFlat($metric));
    foreach ($vecs as $pk => $v) {
        $c->insert((new ZVecDoc($pk))->setVectorFp32('v', $v));
    }
    $c->flush();
    $c->optimize();
    return $c;
}

function sortedPks(array $docs): string
{
    $pks = array_map(static fn(ZVecDoc $d): string => $d->getPk(), $docs);
    sort($pks);
    return $pks === [] ? '(none)' : implode(',', $pks);
}

function scoreLine(array $docs): string
{
    $byPk = [];
    foreach ($docs as $d) {
        $byPk[$d->getPk()] = (string)round($d->getScore(), 4);
    }
    ksort($byPk);
    $parts = [];
    foreach ($byPk as $pk => $score) {
        $parts[] = $pk . '=' . $score;
    }
    return implode(',', $parts);
}

function runRadius(ZVec $c, ?float $radius, array $qv): string
{
    $q = (new ZVecVectorQuery('v', $qv))->setTopk(10);
    if ($radius !== null) {
        $q->setRadius($radius);
    }
    return sortedPks($c->queryVector($q));
}

try {
    // Flat first: every baseline runs before that collection's radius
    // queries, and resetRadiusThreshold() purges the Flat thread-local
    // threshold (#200) before the next Flat baseline. HNSW does not leak
    // (verified by probe), but baselines still run first there too.
    $c = makeCollection($base . '_l2_flat', ZVecSchema::METRIC_L2, false, $vecs);
    echo 'L2/Flat scores: ', scoreLine($c->queryVector((new ZVecVectorQuery('v', $qv))->setTopk(10))), "\n";
    echo 'L2/Flat radius=0.25: ', runRadius($c, 0.25, $qv), "\n";
    echo 'L2/Flat radius=1: ', runRadius($c, 1.0, $qv), "\n";
    echo 'L2/Flat radius=100: ', runRadius($c, 100.0, $qv), "\n";
    $c->resetRadiusThreshold('v', $qv);
    $c->close();

    $c = makeCollection($base . '_ip_flat', ZVecSchema::METRIC_IP, false, $vecs);
    echo 'IP/Flat scores: ', scoreLine($c->queryVector((new ZVecVectorQuery('v', $qv))->setTopk(10))), "\n";
    echo 'IP/Flat radius=0.5: ', runRadius($c, 0.5, $qv), "\n";
    echo 'IP/Flat radius=100: ', runRadius($c, 100.0, $qv), "\n";
    $c->resetRadiusThreshold('v', $qv);
    $c->close();

    $c = makeCollection($base . '_cosine_flat', ZVecSchema::METRIC_COSINE, false, $vecs);
    echo 'COSINE/Flat scores: ', scoreLine($c->queryVector((new ZVecVectorQuery('v', $qv))->setTopk(10))), "\n";
    echo 'COSINE/Flat radius=0.5: ', runRadius($c, 0.5, $qv), "\n";
    echo 'COSINE/Flat radius=100: ', runRadius($c, 100.0, $qv), "\n";
    $c->resetRadiusThreshold('v', $qv);
    $c->close();

    $c = makeCollection($base . '_mips_flat', ZVecSchema::METRIC_MIPSL2, false, $vecs);
    echo 'MIPSL2/Flat baseline: ', runRadius($c, null, $qv), "\n";
    echo 'MIPSL2/Flat radius=0.5: ', runRadius($c, 0.5, $qv), "\n";
    $c->resetRadiusThreshold('v', $qv);
    $c->close();

    $c = makeCollection($base . '_ip_hnsw', ZVecSchema::METRIC_IP, true, $vecs);
    echo 'IP/HNSW baseline: ', runRadius($c, null, $qv), "\n";
    echo 'IP/HNSW radius=0.5: ', runRadius($c, 0.5, $qv), "\n";
    echo 'IP/HNSW radius=100: ', runRadius($c, 100.0, $qv), "\n";
    $c->close();

    // L2/HNSW and COSINE/HNSW live in their own .phpt files: upstream pools
    // the HNSW context per process and denormalizes the radius with the
    // first HNSW metric seen, so a second distance metric here would
    // filter with the wrong threshold. IP/MIPSL2 share the sign-flip
    // denormalization, so MIPSL2/HNSW after IP/HNSW is safe in-process.
    $c = makeCollection($base . '_mips_hnsw', ZVecSchema::METRIC_MIPSL2, true, $vecs);
    echo 'MIPSL2/HNSW baseline: ', runRadius($c, null, $qv), "\n";
    echo 'MIPSL2/HNSW radius=0.5: ', runRadius($c, 0.5, $qv), "\n";
    echo 'MIPSL2/HNSW radius=100: ', runRadius($c, 100.0, $qv), "\n";
    $c->close();

    echo "PASS\n";
} finally {
    exec('rm -rf ' . escapeshellarg($base));
}
?>
--EXPECT--
L2/Flat scores: diag=0.8,opposite=4,ortho=2,same=0,scaled=1
L2/Flat radius=0.25: same
L2/Flat radius=1: diag,same,scaled
L2/Flat radius=100: diag,opposite,ortho,same,scaled
IP/Flat scores: diag=0.6,opposite=-1,ortho=0,same=1,scaled=2
IP/Flat radius=0.5: diag,ortho,same,scaled
IP/Flat radius=100: diag,opposite,ortho,same,scaled
COSINE/Flat scores: diag=0.4,opposite=2,ortho=1,same=0,scaled=0
COSINE/Flat radius=0.5: diag,same,scaled
COSINE/Flat radius=100: diag,opposite,ortho,same,scaled
MIPSL2/Flat baseline: diag,opposite,ortho,same,scaled
MIPSL2/Flat radius=0.5: diag,ortho,same,scaled
IP/HNSW baseline: diag,opposite,ortho,same,scaled
IP/HNSW radius=0.5: diag,same,scaled
IP/HNSW radius=100: (none)
MIPSL2/HNSW baseline: diag,opposite,ortho,same,scaled
MIPSL2/HNSW radius=0.5: diag,same,scaled
MIPSL2/HNSW radius=100: (none)
PASS