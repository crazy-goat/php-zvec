--TEST--
SEC-004: Null pointer checks — collection functions handle null without segfault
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

$ffi = ZVec::getFFI();

echo "PASS: Starting null handle tests for collection\n";

// 1. zvec_collection_free(null) — should be no-op, not segfault
$ffi->zvec_collection_free(null);
echo "PASS: zvec_collection_free(null) is no-op\n";

// 2. zvec_collection_flush(null) — should return error, not segfault
$status = $ffi->zvec_collection_flush(null);
echo "PASS: zvec_collection_flush(null) returned code={$status->code}\n";

// 3. zvec_collection_optimize(null, 0) — should return error
$status = $ffi->zvec_collection_optimize(null, 0);
echo "PASS: zvec_collection_optimize(null, 0) returned code={$status->code}\n";

// 4. zvec_collection_close(null) — should return error, not segfault
$status = $ffi->zvec_collection_close(null);
echo "PASS: zvec_collection_close(null) returned code={$status->code}\n";

// 5. zvec_collection_destroy(null) — should return error
$status = $ffi->zvec_collection_destroy(null);
echo "PASS: zvec_collection_destroy(null) returned code={$status->code}\n";

// 6. zvec_collection_schema(null, ..., ...) — should return error
$buf = $ffi->new("char[256]");
$status = $ffi->zvec_collection_schema(null, $buf, 256);
echo "PASS: zvec_collection_schema(null) returned code={$status->code}\n";

// 7. zvec_collection_path(null, ..., ...) — should return error
$status = $ffi->zvec_collection_path(null, $buf, 256);
echo "PASS: zvec_collection_path(null) returned code={$status->code}\n";

// 8. zvec_collection_stats(null, ..., ...) — should return error
$status = $ffi->zvec_collection_stats(null, $buf, 256);
echo "PASS: zvec_collection_stats(null) returned code={$status->code}\n";

// 9. zvec_collection_query_vector(null, null, null) — should return error
$result = $ffi->new('zvec_query_result_t');
$ffi->zvec_query_result_free(\FFI::addr($result)); // ensure clean
$status = $ffi->zvec_collection_query_vector(null, null, \FFI::addr($result));
echo "PASS: zvec_collection_query_vector(null) returned code={$status->code}\n";

// 10. zvec_collection_create_iterator(null, ...) — should return error
$it = $ffi->new('zvec_doc_iterator_t');
$status = $ffi->zvec_collection_create_iterator(null, 0, null, 0, 1, \FFI::addr($it));
echo "PASS: zvec_collection_create_iterator(null) returned code={$status->code}\n";

// 11. zvec_doc_iterator_next(null, ...) — should return error
$doc = $ffi->new('zvec_doc_t');
$status = $ffi->zvec_doc_iterator_next(null, \FFI::addr($doc));
echo "PASS: zvec_doc_iterator_next(null) returned code={$status->code}\n";

// 12. zvec_doc_iterator_free(null) — no-op
$ffi->zvec_doc_iterator_free(null);
echo "PASS: zvec_doc_iterator_free(null) is no-op\n";

echo "PASS\n";
?>
--EXPECTF--
PASS: Starting null handle tests for collection
PASS: zvec_collection_free(null) is no-op
PASS: zvec_collection_flush(null) returned code=%d
PASS: zvec_collection_optimize(null, 0) returned code=%d
PASS: zvec_collection_close(null) returned code=%d
PASS: zvec_collection_destroy(null) returned code=%d
PASS: zvec_collection_schema(null) returned code=%d
PASS: zvec_collection_path(null) returned code=%d
PASS: zvec_collection_stats(null) returned code=%d
PASS: zvec_collection_query_vector(null) returned code=%d
PASS: zvec_collection_create_iterator(null) returned code=%d
PASS: zvec_doc_iterator_next(null) returned code=%d
PASS: zvec_doc_iterator_free(null) is no-op
PASS
