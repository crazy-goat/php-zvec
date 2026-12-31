--TEST--
setRadius() semantics per metric/index: L2 squared, COSINE 1-cos, IP/MIPSL2 >= radius on Flat, HNSW and IVF (#201, #374)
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

function makeCollection(string $path, int $metric, string $index, array $vecs): ZVec
{
    $s = new ZVecSchema('radius_semantics');
    $s->addVectorFp32('v', dimension: 2, metricType: $metric);
    $c = ZVec::create($path, $s);
    $c->createIndex('v', match ($index) {
        'hnsw' => ZVecIndexParams::forHnsw($metric, m: 16, efConstruction: 100),
        'ivf' => ZVecIndexParams::forIvf($metric, nList: 1),
        'flat' => ZVecIndexParams::forFlat($metric),
    });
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
    // queries. The old Flat thread-local threshold leak (#200) no longer
    // reproduces on zvec v0.9.0; resetRadiusThreshold() stays harmless.
    $c = makeCollection($base . '_l2_flat', ZVecSchema::METRIC_L2, 'flat', $vecs);
    echo 'L2/Flat scores: ', scoreLine($c->queryVector((new ZVecVectorQuery('v', $qv))->setTopk(10))), "\n";
    echo 'L2/Flat radius=0.25: ', runRadius($c, 0.25, $qv), "\n";
    echo 'L2/Flat radius=1: ', runRadius($c, 1.0, $qv), "\n";
    // Discriminating radius: squared distance keeps ortho (2) out at 1.5,
    // Euclidean distance (sqrt(2) ~= 1.414) would keep it in.
    echo 'L2/Flat radius=1.5: ', runRadius($c, 1.5, $qv), "\n";
    echo 'L2/Flat radius=100: ', runRadius($c, 100.0, $qv), "\n";
    $c->resetRadiusThreshold('v', $qv);
    $c->close();

    $c = makeCollection($base . '_ip_flat', ZVecSchema::METRIC_IP, 'flat', $vecs);
    echo 'IP/Flat scores: ', scoreLine($c->queryVector((new ZVecVectorQuery('v', $qv))->setTopk(10))), "\n";
    // Explicit 0 and negative radii disable filtering (not just no setter).
    echo 'IP/Flat radius=0: ', runRadius($c, 0.0, $qv), "\n";
    echo 'IP/Flat radius=-0.5: ', runRadius($c, -0.5, $qv), "\n";
    echo 'IP/Flat radius=0.5: ', runRadius($c, 0.5, $qv), "\n";
    echo 'IP/Flat radius=0.99: ', runRadius($c, 0.99, $qv), "\n";
    // Inclusive boundary: opposite has inner product -1, kept at >= -1.0.
    echo 'IP/Flat radius=1: ', runRadius($c, 1.0, $qv), "\n";
    echo 'IP/Flat radius=100: ', runRadius($c, 100.0, $qv), "\n";
    $c->resetRadiusThreshold('v', $qv);
    $c->close();

    $c = makeCollection($base . '_cosine_flat', ZVecSchema::METRIC_COSINE, 'flat', $vecs);
    echo 'COSINE/Flat scores: ', scoreLine($c->queryVector((new ZVecVectorQuery('v', $qv))->setTopk(10))), "\n";
    echo 'COSINE/Flat radius=0.5: ', runRadius($c, 0.5, $qv), "\n";
    echo 'COSINE/Flat radius=100: ', runRadius($c, 100.0, $qv), "\n";
    $c->resetRadiusThreshold('v', $qv);
    $c->close();

    $c = makeCollection($base . '_mips_flat', ZVecSchema::METRIC_MIPSL2, 'flat', $vecs);
    echo 'MIPSL2/Flat baseline: ', runRadius($c, null, $qv), "\n";
    echo 'MIPSL2/Flat radius=0.5: ', runRadius($c, 0.5, $qv), "\n";
    $c->resetRadiusThreshold('v', $qv);
    $c->close();

    $c = makeCollection($base . '_ip_hnsw', ZVecSchema::METRIC_IP, 'hnsw', $vecs);
    echo 'IP/HNSW baseline: ', runRadius($c, null, $qv), "\n";
    // Explicit 0 and negative radii disable filtering (not just no setter).
    echo 'IP/HNSW radius=0: ', runRadius($c, 0.0, $qv), "\n";
    echo 'IP/HNSW radius=-0.5: ', runRadius($c, -0.5, $qv), "\n";
    echo 'IP/HNSW radius=0.5: ', runRadius($c, 0.5, $qv), "\n";
    // Tighter boundary: diag has inner product 0.6, dropped at 0.61.
    echo 'IP/HNSW radius=0.61: ', runRadius($c, 0.61, $qv), "\n";
    echo 'IP/HNSW radius=100: ', runRadius($c, 100.0, $qv), "\n";
    $c->close();

    foreach (['L2' => ZVecSchema::METRIC_L2, 'COSINE' => ZVecSchema::METRIC_COSINE, 'IP' => ZVecSchema::METRIC_IP] as $name => $metric) {
        $c = makeCollection($base . '_ivf_' . $name, $metric, 'ivf', $vecs);
        echo "$name/IVF baseline: ", runRadius($c, null, $qv), "\n";
        foreach ([0.0, 0.5, 1.0, 1.5, 100.0] as $radius) {
            echo "$name/IVF radius=$radius: ", runRadius($c, $radius, $qv), "\n";
        }
        $c->close();
    }

    // L2/HNSW, COSINE/HNSW and MIPSL2/HNSW each live in their own .phpt
    // file; the mixed-metric one-process case is pinned by
    // test_radius_semantics_hnsw_mixed_metrics.phpt.

    echo "PASS\n";
} finally {
    unset($c);
    foreach (glob($base . '_*') ?: [] as $dir) {
        exec('rm -rf ' . escapeshellarg($dir));
    }
    exec('rm -rf ' . escapeshellarg($base));
}
?>
--EXPECT--
L2/Flat scores: diag=0.8,opposite=4,ortho=2,same=0,scaled=1
L2/Flat radius=0.25: same
L2/Flat radius=1: diag,same,scaled
L2/Flat radius=1.5: diag,same,scaled
L2/Flat radius=100: diag,opposite,ortho,same,scaled
IP/Flat scores: diag=0.6,opposite=-1,ortho=0,same=1,scaled=2
IP/Flat radius=0: diag,opposite,ortho,same,scaled
IP/Flat radius=-0.5: diag,opposite,ortho,same,scaled
IP/Flat radius=0.5: diag,same,scaled
IP/Flat radius=0.99: same,scaled
IP/Flat radius=1: same,scaled
IP/Flat radius=100: (none)
COSINE/Flat scores: diag=0.4,opposite=2,ortho=1,same=0,scaled=0
COSINE/Flat radius=0.5: diag,same,scaled
COSINE/Flat radius=100: diag,opposite,ortho,same,scaled
MIPSL2/Flat baseline: diag,opposite,ortho,same,scaled
MIPSL2/Flat radius=0.5: diag,same,scaled
IP/HNSW baseline: diag,opposite,ortho,same,scaled
IP/HNSW radius=0: diag,opposite,ortho,same,scaled
IP/HNSW radius=-0.5: diag,opposite,ortho,same,scaled
IP/HNSW radius=0.5: diag,same,scaled
IP/HNSW radius=0.61: same,scaled
IP/HNSW radius=100: (none)
L2/IVF baseline: diag,opposite,ortho,same,scaled
L2/IVF radius=0: diag,opposite,ortho,same,scaled
L2/IVF radius=0.5: same
L2/IVF radius=1: diag,same,scaled
L2/IVF radius=1.5: diag,same,scaled
L2/IVF radius=100: diag,opposite,ortho,same,scaled
COSINE/IVF baseline: diag,opposite,ortho,same,scaled
COSINE/IVF radius=0: diag,opposite,ortho,same,scaled
COSINE/IVF radius=0.5: diag,same,scaled
COSINE/IVF radius=1: diag,ortho,same,scaled
COSINE/IVF radius=1.5: diag,ortho,same,scaled
COSINE/IVF radius=100: diag,opposite,ortho,same,scaled
IP/IVF baseline: diag,opposite,ortho,same,scaled
IP/IVF radius=0: diag,opposite,ortho,same,scaled
IP/IVF radius=0.5: diag,same,scaled
IP/IVF radius=1: same,scaled
IP/IVF radius=1.5: scaled
IP/IVF radius=100: (none)
PASS