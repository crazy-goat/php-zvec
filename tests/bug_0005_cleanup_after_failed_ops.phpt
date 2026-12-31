--TEST--
Bug 0005: a collection can be closed or destroyed after failed operations
--SKIPIF--
<?php if (!extension_loaded('ffi')) die('skip FFI extension not available'); ?>
--FILE--
<?php
require_once __DIR__ . '/../src/ZVec.php';
ZVec::init(logType: ZVec::LOG_CONSOLE, logLevel: ZVec::LOG_FATAL);

$path = __DIR__ . '/../test_dbs/bug_0005_' . uniqid();
mkdir($path);

$create = function (string $name) use ($path): ZVec {
    $schema = new ZVecSchema($name);
    $schema->addInt64('id', nullable: false)->addVectorFp32('v', dimension: 4);
    return ZVec::create("$path/$name", $schema);
};
$validDoc = fn(string $pk, int $id) => (new ZVecDoc($pk))
    ->setInt64('id', $id)->setVectorFp32('v', [0.1, 0.2, 0.3, 0.4]);
// The required 'id' field is missing, so the insert must fail.
$badInsert = function (ZVec $c, string $pk): string {
    try {
        $c->insert((new ZVecDoc($pk))->setVectorFp32('v', [0.1, 0.2, 0.3, 0.4]));
        return 'accepted';
    } catch (ZVecException) {
        return 'rejected';
    }
};

try {
    $c = $create('close');
    echo 'insert ', $badInsert($c, 'd1'), "\n";
    $c->close();
    echo "close ok\n";

    $c = $create('destroy');
    echo 'insert ', $badInsert($c, 'd1'), "\n";
    $c->destroy();
    echo "destroy ok\n";

    $c = $create('ddl');
    $c->insert($validDoc('d1', 1));
    echo 'insert ', $badInsert($c, 'd2'), "\n";
    $c->addColumnFloat('extra');
    echo "DDL ok\n";
    $c->close();
    echo "close ok\n";

    $collections = [];
    for ($i = 0; $i < 3; $i++) {
        $c = $create("multi_$i");
        if ($i === 1) {
            echo 'insert ', $badInsert($c, 'd1'), "\n";
        } else {
            $c->insert($validDoc('d1', $i));
        }
        $collections[] = $c;
    }
    foreach ($collections as $i => $c) {
        $c->close();
        echo "close $i ok\n";
    }
} finally {
    exec('rm -rf ' . escapeshellarg($path));
}
?>
--EXPECT--
insert rejected
close ok
insert rejected
destroy ok
insert rejected
DDL ok
close ok
insert rejected
close 0 ok
close 1 ok
close 2 ok
