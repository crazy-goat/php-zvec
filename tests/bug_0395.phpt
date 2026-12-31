--TEST--
Bug 0395: queryById() and queryFp16() ignored output fields and query parameters on FP16 fields
--SKIPIF--
<?php
if (extension_loaded('zvec')) die('skip Native zvec extension loaded (use FFI)');
if (!extension_loaded('ffi')) die('skip FFI extension not available');
?>
--FILE--
<?php
require_once __DIR__ . '/../src/ZVec.php';
ZVec::init(logType: ZVec::LOG_CONSOLE, logLevel: ZVec::LOG_FATAL);

$path = __DIR__ . '/../test_dbs/bug_0395_' . uniqid();
$show = static function (array $docs): void {
    foreach ($docs as $doc) {
        echo $doc->getPk(), ' id=', var_export($doc->getInt64('id'), true), ' title=', var_export($doc->getString('title'), true), "\n";
    }
};
try {
    $schema = new ZVecSchema('fp16_params');
    $schema->addInt64('id')->addString('title')
        ->addVectorFp16('v', dimension: 2, metricType: ZVecSchema::METRIC_L2);
    $c = ZVec::create($path, $schema);
    // Half precision: 0x3C00 = 1.0, 0x4200 = 3.0
    foreach ([[0, 0], [0x3C00, 0], [0x4200, 0]] as $i => $vector) {
        $c->insert((new ZVecDoc("d$i"))->setInt64('id', $i)->setString('title', "t$i")->setVectorFp16('v', $vector));
    }
    $c->optimize();
    $c->createIndex('v', ZVecIndexParams::forHnsw(ZVecSchema::METRIC_L2, m: 16, efConstruction: 100));

    echo "defaults:\n";
    $show($c->queryById('v', 'd0'));
    echo "output fields:\n";
    $show($c->queryById('v', 'd0', outputFields: ['id']));
    echo "radius 2.0 (squared distance):\n";
    $show($c->queryById('v', 'd0', queryParamType: ZVec::QUERY_PARAM_HNSW, radius: 2.0));
    echo "queryFp16() with the same parameters:\n";
    $show($c->queryFp16('v', [0, 0], outputFields: ['id'], queryParamType: ZVec::QUERY_PARAM_HNSW, radius: 2.0));
    try {
        $c->queryById('v', 'd0', queryParamType: ZVec::QUERY_PARAM_IVF);
        echo "FAIL: IVF parameters accepted on an HNSW index\n";
    } catch (ZVecException) {
        echo "IVF parameters rejected on an HNSW index\n";
    }
    $c->close();
} finally {
    exec('rm -rf ' . escapeshellarg($path));
}
?>
--EXPECT--
defaults:
d0 id=0 title='t0'
d1 id=1 title='t1'
d2 id=2 title='t2'
output fields:
d0 id=0 title=NULL
d1 id=1 title=NULL
d2 id=2 title=NULL
radius 2.0 (squared distance):
d0 id=0 title='t0'
d1 id=1 title='t1'
queryFp16() with the same parameters:
d0 id=0 title=NULL
d1 id=1 title=NULL
IVF parameters rejected on an HNSW index
