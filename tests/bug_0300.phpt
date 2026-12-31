--TEST--
#300: unknown metric and quantize values throw instead of silently building another index
--SKIPIF--
<?php
if (extension_loaded('zvec')) die('skip Native zvec extension loaded (use FFI)');
if (!extension_loaded('ffi')) die('skip FFI extension not available');
?>
--FILE--
<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/ZVec.php';
ZVec::init(logType: ZVec::LOG_CONSOLE, logLevel: ZVec::LOG_ERROR);

$metric = ZVecSchema::METRIC_L2;
// 2^32 + 1 becomes 1 when it is cut to 32 bits, so it must be rejected before the FFI call.
$badMetrics = [0, -1, 5, 99, 4294967297];
$badQuantize = [-1, 9, 99, 4294967297];

$metricForms = [
    'forHnsw' => fn(int $v) => ZVecIndexParams::forHnsw($v),
    'forHnswRabitq' => fn(int $v) => ZVecIndexParams::forHnswRabitq($v),
    'forFlat' => fn(int $v) => ZVecIndexParams::forFlat($v),
    'forIvf' => fn(int $v) => ZVecIndexParams::forIvf($v),
    'forIvfRabitq' => fn(int $v) => ZVecIndexParams::forIvfRabitq($v),
    'forVamana' => fn(int $v) => ZVecIndexParams::forVamana($v),
    'forDiskAnn' => fn(int $v) => ZVecIndexParams::forDiskAnn($v),
    'addVectorFp32' => fn(int $v) => (new ZVecSchema('s'))->addVectorFp32('v', 4, $v),
    'addVectorFp64' => fn(int $v) => (new ZVecSchema('s'))->addVectorFp64('v', 4, $v),
    'addSparseVectorFp32' => fn(int $v) => (new ZVecSchema('s'))->addSparseVectorFp32('v', $v),
    'addVectorInt8' => fn(int $v) => (new ZVecSchema('s'))->addVectorInt8('v', 4, $v),
    'addVectorFp16' => fn(int $v) => (new ZVecSchema('s'))->addVectorFp16('v', 4, $v),
    'addVectorInt4' => fn(int $v) => (new ZVecSchema('s'))->addVectorInt4('v', 4, $v),
    'addVectorInt16' => fn(int $v) => (new ZVecSchema('s'))->addVectorInt16('v', 4, $v),
    'addVectorBinary32' => fn(int $v) => (new ZVecSchema('s'))->addVectorBinary32('v', 32, $v),
    'addVectorBinary64' => fn(int $v) => (new ZVecSchema('s'))->addVectorBinary64('v', 64, $v),
    'addSparseVectorFp16' => fn(int $v) => (new ZVecSchema('s'))->addSparseVectorFp16('v', $v),
];
$quantizeForms = [
    'forHnsw' => fn(int $v) => ZVecIndexParams::forHnsw($metric, quantizeType: $v),
    'forFlat' => fn(int $v) => ZVecIndexParams::forFlat($metric, $v),
    'forIvf' => fn(int $v) => ZVecIndexParams::forIvf($metric, quantizeType: $v),
    'forVamana' => fn(int $v) => ZVecIndexParams::forVamana($metric, quantizeType: $v),
    'forDiskAnn' => fn(int $v) => ZVecIndexParams::forDiskAnn($metric, quantizeType: $v),
];

$check = static function (string $kind, array $forms, array $bad, array $good): void {
    foreach ($forms as $name => $form) {
        $problems = [];
        foreach ($bad as $value) {
            try {
                $form($value);
                $problems[] = "$value accepted";
            } catch (ZVecException $e) {
                if (!str_contains($e->getMessage(), "Unsupported $kind type: $value")) {
                    $problems[] = "$value: " . $e->getMessage();
                }
            }
        }
        foreach ($good as $value) {
            try {
                $form($value);
            } catch (ZVecException $e) {
                $problems[] = "$value rejected: " . $e->getMessage();
            }
        }
        echo "$kind $name: ", $problems === [] ? 'ok' : implode('; ', $problems), "\n";
    }
};
$check('metric', $metricForms, $badMetrics, [1, 2, 3, 4]);
$check('quantize', $quantizeForms, $badQuantize, range(0, 8));

// The C API reports the same errors to callers that skip the PHP checks.
$ffi = ZVec::ffi();
echo 'C create, metric 99: ', $ffi->zvec_index_params_create(ZVec::INDEX_TYPE_FLAT, 99) === null ? 'NULL' : 'accepted', "\n";
$params = $ffi->zvec_index_params_create(ZVec::INDEX_TYPE_FLAT, $metric);
$schema = $ffi->zvec_schema_create('s');
$codes = [
    'set_metric_type' => $ffi->zvec_index_params_set_metric_type($params, 99)->code,
    'set_quantize_type' => $ffi->zvec_index_params_set_quantize_type($params, 99)->code,
    'set_hnsw' => $ffi->zvec_index_params_set_hnsw($params, 16, 100, 99, 0)->code,
    'set_flat' => $ffi->zvec_index_params_set_flat($params, 99)->code,
    'set_ivf' => $ffi->zvec_index_params_set_ivf($params, 16, 10, 0, 99)->code,
    'set_vamana' => $ffi->zvec_index_params_set_vamana($params, 64, 100, 1.2, 0, 0, 0, 99)->code,
    'schema_add_fp32' => $ffi->zvec_schema_add_field_vector_fp32($schema, 'v', 4, 99)->code,
];
foreach ($codes as $name => $code) {
    echo "C $name: ", $code === 0 ? 'accepted' : 'error', "\n";
}
$ffi->zvec_schema_free($schema);
$ffi->zvec_index_params_free($params);
?>
--EXPECT--
metric forHnsw: ok
metric forHnswRabitq: ok
metric forFlat: ok
metric forIvf: ok
metric forIvfRabitq: ok
metric forVamana: ok
metric forDiskAnn: ok
metric addVectorFp32: ok
metric addVectorFp64: ok
metric addSparseVectorFp32: ok
metric addVectorInt8: ok
metric addVectorFp16: ok
metric addVectorInt4: ok
metric addVectorInt16: ok
metric addVectorBinary32: ok
metric addVectorBinary64: ok
metric addSparseVectorFp16: ok
quantize forHnsw: ok
quantize forFlat: ok
quantize forIvf: ok
quantize forVamana: ok
quantize forDiskAnn: ok
C create, metric 99: NULL
C set_metric_type: error
C set_quantize_type: error
C set_hnsw: error
C set_flat: error
C set_ivf: error
C set_vamana: error
C schema_add_fp32: error
