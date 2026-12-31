--TEST--
IndexParams: factories guard null handles and every FFI setter reports status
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

$ffi = ZVec::ffi();

// An unknown index type yields a NULL handle instead of a staged holder.
$handle = $ffi->zvec_index_params_create(999, ZVecSchema::METRIC_IP);
echo 'unknown type: ' . ($handle === null ? 'null' : 'NOT NULL') . "\n";

$factories = [
    'forHnsw' => static fn() => ZVecIndexParams::forHnsw(ZVecSchema::METRIC_IP),
    'forHnswRabitq' => static fn() => ZVecIndexParams::forHnswRabitq(ZVecSchema::METRIC_IP),
    'forFlat' => static fn() => ZVecIndexParams::forFlat(ZVecSchema::METRIC_IP),
    'forIvf' => static fn() => ZVecIndexParams::forIvf(ZVecSchema::METRIC_IP),
    'forIvfRabitq' => static fn() => ZVecIndexParams::forIvfRabitq(ZVecSchema::METRIC_IP),
    'forVamana' => static fn() => ZVecIndexParams::forVamana(ZVecSchema::METRIC_IP, twoPassBuild: true),
    'forDiskAnn' => static fn() => ZVecIndexParams::forDiskAnn(ZVecSchema::METRIC_IP, quantizeType: ZVec::QUANTIZE_INT8),
    'forFts' => static fn() => ZVecIndexParams::forFts(),
    'forInvert' => static fn() => ZVecIndexParams::forInvert(),
];
foreach ($factories as $name => $factory) {
    try {
        $params = $factory();
        echo $name . ': ' . ($params->getHandle() !== null ? 'ok' : 'NULL HANDLE') . "\n";
    } catch (Throwable $e) {
        echo $name . ': ' . get_class($e) . ': ' . $e->getMessage() . "\n";
    }
}

$rotated = ZVecIndexParams::forHnsw(ZVecSchema::METRIC_IP)->setQuantizerEnableRotate(true);
echo 'rotate: ' . ($rotated->getHandle() !== null ? 'ok' : 'FAILED') . "\n";

$setters = [
    'set_hnsw' => static fn($ffi, $h) => $ffi->zvec_index_params_set_hnsw($h, 16, 100, 0, 0),
    'set_hnsw_rabitq' => static fn($ffi, $h) => $ffi->zvec_index_params_set_hnsw_rabitq($h, 7, 16, 16, 100, 0),
    'set_flat' => static fn($ffi, $h) => $ffi->zvec_index_params_set_flat($h, 0),
    'set_ivf' => static fn($ffi, $h) => $ffi->zvec_index_params_set_ivf($h, 64, 5, 0, 0),
    'set_ivf_rabitq' => static fn($ffi, $h) => $ffi->zvec_index_params_set_ivf_rabitq($h, 64, 7, 0),
    'set_vamana' => static fn($ffi, $h) => $ffi->zvec_index_params_set_vamana($h, 32, 50, 1.0, 0, 0, 0, 0),
    'set_vamana_two_pass_build' => static fn($ffi, $h) => $ffi->zvec_index_params_set_vamana_two_pass_build($h, 1),
    'set_diskann' => static fn($ffi, $h) => $ffi->zvec_index_params_set_diskann($h, 32, 50, 0),
    'set_fts' => static fn($ffi, $h) => $ffi->zvec_index_params_set_fts($h, 'standard', null, 0, ''),
    'set_invert' => static fn($ffi, $h) => $ffi->zvec_index_params_set_invert($h, 1, 0),
    'set_quantize_type' => static fn($ffi, $h) => $ffi->zvec_index_params_set_quantize_type($h, 2),
    'set_quantizer_enable_rotate' => static fn($ffi, $h) => $ffi->zvec_index_params_set_quantizer_enable_rotate($h, 1),
    'set_metric_type' => static fn($ffi, $h) => $ffi->zvec_index_params_set_metric_type($h, 2),
];
foreach ($setters as $name => $call) {
    $status = $call($ffi, null);
    $rejected = false;
    try {
        ZVec::checkStatus($status);
    } catch (ZVecException $e) {
        $rejected = $e->getCode() === 1;
    }
    echo $name . ': ' . ($status->code === 1 && $rejected ? 'rejected' : 'FAIL code=' . $status->code) . "\n";
}

echo "PASS\n";
?>
--EXPECT--
unknown type: null
forHnsw: ok
forHnswRabitq: ok
forFlat: ok
forIvf: ok
forIvfRabitq: ok
forVamana: ok
forDiskAnn: ok
forFts: ok
forInvert: ok
rotate: ok
set_hnsw: rejected
set_hnsw_rabitq: rejected
set_flat: rejected
set_ivf: rejected
set_ivf_rabitq: rejected
set_vamana: rejected
set_vamana_two_pass_build: rejected
set_diskann: rejected
set_fts: rejected
set_invert: rejected
set_quantize_type: rejected
set_quantizer_enable_rotate: rejected
set_metric_type: rejected
PASS
