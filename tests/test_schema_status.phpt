--TEST--
Schema: add*() methods report FFI status failures as ZVecException
--SKIPIF--
<?php
if (extension_loaded('zvec')) die('skip Native zvec extension loaded (use FFI)');
if (!extension_loaded('ffi')) die('skip FFI extension not available');
?>
--FILE--
<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/ZVec.php';
ZVec::init(logType: ZVec::LOG_CONSOLE, logLevel: ZVec::LOG_WARN);

$adders = [
    'addInt64' => static fn(ZVecSchema $s, string $n) => $s->addInt64($n),
    'addString' => static fn(ZVecSchema $s, string $n) => $s->addString($n),
    'addFloat' => static fn(ZVecSchema $s, string $n) => $s->addFloat($n),
    'addDouble' => static fn(ZVecSchema $s, string $n) => $s->addDouble($n),
    'addBool' => static fn(ZVecSchema $s, string $n) => $s->addBool($n),
    'addInt32' => static fn(ZVecSchema $s, string $n) => $s->addInt32($n),
    'addUint32' => static fn(ZVecSchema $s, string $n) => $s->addUint32($n),
    'addUint64' => static fn(ZVecSchema $s, string $n) => $s->addUint64($n),
    'addVectorFp32' => static fn(ZVecSchema $s, string $n) => $s->addVectorFp32($n, 4),
    'addVectorFp64' => static fn(ZVecSchema $s, string $n) => $s->addVectorFp64($n, 4),
    'addSparseVectorFp32' => static fn(ZVecSchema $s, string $n) => $s->addSparseVectorFp32($n),
    'addVectorInt8' => static fn(ZVecSchema $s, string $n) => $s->addVectorInt8($n, 4),
    'addVectorFp16' => static fn(ZVecSchema $s, string $n) => $s->addVectorFp16($n, 4),
    'addVectorInt4' => static fn(ZVecSchema $s, string $n) => $s->addVectorInt4($n, 4),
    'addVectorInt16' => static fn(ZVecSchema $s, string $n) => $s->addVectorInt16($n, 4),
    'addVectorBinary32' => static fn(ZVecSchema $s, string $n) => $s->addVectorBinary32($n, 4),
    'addVectorBinary64' => static fn(ZVecSchema $s, string $n) => $s->addVectorBinary64($n, 4),
    'addSparseVectorFp16' => static fn(ZVecSchema $s, string $n) => $s->addSparseVectorFp16($n),
    'addBinary' => static fn(ZVecSchema $s, string $n) => $s->addBinary($n),
    'addArrayString' => static fn(ZVecSchema $s, string $n) => $s->addArrayString($n),
    'addArrayBool' => static fn(ZVecSchema $s, string $n) => $s->addArrayBool($n),
    'addArrayInt32' => static fn(ZVecSchema $s, string $n) => $s->addArrayInt32($n),
    'addArrayInt64' => static fn(ZVecSchema $s, string $n) => $s->addArrayInt64($n),
    'addArrayUint32' => static fn(ZVecSchema $s, string $n) => $s->addArrayUint32($n),
    'addArrayUint64' => static fn(ZVecSchema $s, string $n) => $s->addArrayUint64($n),
    'addArrayFloat' => static fn(ZVecSchema $s, string $n) => $s->addArrayFloat($n),
    'addArrayDouble' => static fn(ZVecSchema $s, string $n) => $s->addArrayDouble($n),
    'addString indexParams' => static fn(ZVecSchema $s, string $n) => $s->addString($n, indexParams: ZVecIndexParams::forFts()),
];

foreach ($adders as $label => $add) {
    $schema = new ZVecSchema('dup_' . md5($label));
    $add($schema, 'field');
    try {
        $add($schema, 'field');
        echo "$label: NOT REJECTED\n";
    } catch (ZVecException $e) {
        echo "$label: " . ($e->getCode() === 2 && str_contains($e->getMessage(), 'already exists') ? 'rejected' : 'wrong error ' . $e->getCode() . ' ' . $e->getMessage()) . "\n";
    }
}

// A duplicate name is rejected across different types too.
$cross = new ZVecSchema('dup_cross_type');
$cross->addInt64('id');
try {
    $cross->addFloat('id');
    echo "cross type: NOT REJECTED\n";
} catch (ZVecException $e) {
    echo 'cross type: ' . ($e->getCode() === 2 ? 'rejected' : 'wrong code ' . $e->getCode()) . "\n";
}

// Direct FFI contract: a NULL schema or field name returns status code 1.
$ffi = ZVec::ffi();
$status = $ffi->zvec_schema_add_field_int64(null, 'id', 0, 0);
echo "null schema code: {$status->code}\n";
$schema = new ZVecSchema('null_name');
$status = $ffi->zvec_schema_add_field_int64($schema->getHandle(), null, 0, 0);
echo "null name code: {$status->code}\n";
try {
    ZVec::checkStatus($ffi->zvec_schema_add_field_int64(null, 'id', 0, 0));
    echo "null schema check: NOT THROWN\n";
} catch (ZVecException $e) {
    echo "null schema check: {$e->getCode()} {$e->getMessage()}\n";
}

echo "PASS\n";
?>
--EXPECT--
addInt64: rejected
addString: rejected
addFloat: rejected
addDouble: rejected
addBool: rejected
addInt32: rejected
addUint32: rejected
addUint64: rejected
addVectorFp32: rejected
addVectorFp64: rejected
addSparseVectorFp32: rejected
addVectorInt8: rejected
addVectorFp16: rejected
addVectorInt4: rejected
addVectorInt16: rejected
addVectorBinary32: rejected
addVectorBinary64: rejected
addSparseVectorFp16: rejected
addBinary: rejected
addArrayString: rejected
addArrayBool: rejected
addArrayInt32: rejected
addArrayInt64: rejected
addArrayUint32: rejected
addArrayUint64: rejected
addArrayFloat: rejected
addArrayDouble: rejected
addString indexParams: rejected
cross type: rejected
null schema code: 1
null name code: 1
null schema check: 1 null schema or field name
PASS
