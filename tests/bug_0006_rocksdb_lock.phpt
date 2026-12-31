--TEST--
Bug 0006: no RocksDB lock stays behind after destroy, close or a failed insert
--SKIPIF--
<?php if (!extension_loaded('ffi')) die('skip FFI extension not available'); ?>
--FILE--
<?php
require_once __DIR__ . '/../src/ZVec.php';
ZVec::init(logType: ZVec::LOG_CONSOLE, logLevel: ZVec::LOG_FATAL);

$path = __DIR__ . '/../test_dbs/bug_0006_lock_' . uniqid();
mkdir($path);

$schema = function (string $name): ZVecSchema {
    $s = new ZVecSchema($name);
    $s->addInt64('id', nullable: false)->addVectorFp32('v', dimension: 4);
    return $s;
};
$doc = fn(string $pk, int $id) => (new ZVecDoc($pk))
    ->setInt64('id', $id)->setVectorFp32('v', [0.1, 0.2, 0.3, 0.4]);

try {
    // Create, destroy and create again at the same path.
    $first = $schema('test1');
    $c = ZVec::create("$path/recreate", $first);
    $c->insert($doc('d1', 1));
    $c->optimize();
    $c->destroy();
    usleep(100000); // let the OS release the locks

    $c = ZVec::create("$path/recreate", $first);
    echo "recreated\n";
    $c->insert($doc('d2', 2));
    $c->optimize();
    echo 'fetched: ', count($c->fetch('d2')), "\n";
    $c->destroy();

    // Rapid cycles. Odd cycles include a failed insert.
    for ($i = 0; $i < 5; $i++) {
        $c = ZVec::create("$path/rapid_$i", $schema("rapid_$i"));
        if ($i % 2 === 0) {
            $c->insert($doc("d$i", $i));
            echo "cycle $i: inserted";
        } else {
            try {
                // The required 'id' field is missing.
                $c->insert((new ZVecDoc("d$i"))->setVectorFp32('v', [0.1, 0.2, 0.3, 0.4]));
                echo "cycle $i: accepted";
            } catch (ZVecException) {
                echo "cycle $i: rejected";
            }
        }
        $c->destroy();
        echo ", destroyed\n";
    }

    // Close without destroy, then open again.
    $c = ZVec::create("$path/reopen", $schema('test3'));
    $c->insert($doc('d1', 1));
    $c->optimize();
    $c->close();
    usleep(100000);

    $c = ZVec::open("$path/reopen");
    echo 'reopened, fetched: ', count($c->fetch('d1')), "\n";
    $c->destroy();
} finally {
    exec('rm -rf ' . escapeshellarg($path));
}
?>
--EXPECT--
recreated
fetched: 1
cycle 0: inserted, destroyed
cycle 1: rejected, destroyed
cycle 2: inserted, destroyed
cycle 3: rejected, destroyed
cycle 4: inserted, destroyed
reopened, fetched: 1
