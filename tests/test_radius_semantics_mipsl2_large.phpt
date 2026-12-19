--TEST--
setRadius() semantics: METRIC_MIPSL2 on Flat with large/non-unit vectors keeps inner product >= -radius (#275)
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

$base = __DIR__ . '/../test_dbs/radius_mipsl2_large_flat_' . uniqid();
$qv = [10.0, 0.0];

// Large/non-unit vectors: query norm 10, document norms 10 to 20.
// Raw inner products: large [20,0] = 200, diag [6,8] = 60,
// ortho [0,10] = 0, opposite [-10,0] = -100.
// Upstream answers METRIC_MIPSL2 with the InnerProduct metric, so the
// score is the raw inner product and Flat keeps score >= -radius.
$vecs = [
    'large' => [20.0, 0.0],
    'diag' => [6.0, 8.0],
    'ortho' => [0.0, 10.0],
    'opposite' => [-10.0, 0.0],
];

function makeCollection(string $path, int $metric, array $vecs): ZVec
{
    $s = new ZVecSchema('radius_mipsl2_large_flat');
    $s->addVectorFp32('v', dimension: 2, metricType: $metric);
    $c = ZVec::create($path, $s);
    $c->createIndex('v', ZVecIndexParams::forFlat($metric));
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

function scoreLine(ZVec $c, array $qv): string
{
    $byPk = [];
    foreach ($c->queryVector((new ZVecVectorQuery('v', $qv))->setTopk(10)) as $d) {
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
    $c = makeCollection($base . '_mipsl2', ZVecSchema::METRIC_MIPSL2, $vecs);
    echo 'MIPSL2/Flat scores: ', scoreLine($c, $qv), "\n";
    echo 'MIPSL2/Flat baseline: ', runRadius($c, null, $qv), "\n";
    // radius <= 0 disables filtering.
    echo 'MIPSL2/Flat radius=0: ', runRadius($c, 0.0, $qv), "\n";
    // Flat threshold is -radius: radius 0.5 keeps >= -0.5, dropping
    // opposite (-100) but keeping ortho (0).
    echo 'MIPSL2/Flat radius=0.5: ', runRadius($c, 0.5, $qv), "\n";
    // Tight boundary around opposite's -100: 99 drops it, 100 keeps it.
    echo 'MIPSL2/Flat radius=99: ', runRadius($c, 99.0, $qv), "\n";
    echo 'MIPSL2/Flat radius=100: ', runRadius($c, 100.0, $qv), "\n";
    $c->resetRadiusThreshold('v', $qv);
    $c->close();

    $c = makeCollection($base . '_ip', ZVecSchema::METRIC_IP, $vecs);
    echo 'IP/Flat scores: ', scoreLine($c, $qv), "\n";
    echo 'IP/Flat radius=0.5: ', runRadius($c, 0.5, $qv), "\n";
    echo 'IP/Flat radius=99: ', runRadius($c, 99.0, $qv), "\n";
    echo 'IP/Flat radius=100: ', runRadius($c, 100.0, $qv), "\n";
    $c->resetRadiusThreshold('v', $qv);
    $c->close();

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
MIPSL2/Flat scores: diag=60,large=200,opposite=-100,ortho=0
MIPSL2/Flat baseline: diag,large,opposite,ortho
MIPSL2/Flat radius=0: diag,large,opposite,ortho
MIPSL2/Flat radius=0.5: diag,large,ortho
MIPSL2/Flat radius=99: diag,large,ortho
MIPSL2/Flat radius=100: diag,large,opposite,ortho
IP/Flat scores: diag=60,large=200,opposite=-100,ortho=0
IP/Flat radius=0.5: diag,large,ortho
IP/Flat radius=99: diag,large,ortho
IP/Flat radius=100: diag,large,opposite,ortho
PASS
