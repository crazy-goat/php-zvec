--TEST--
ZVec::init(): jiebaDictDir and ftsBruteForceByKeysRatio options, with getters
--SKIPIF--
<?php
if (extension_loaded('zvec')) die('skip Native zvec extension loaded (use FFI)');
if (!extension_loaded('ffi')) die('skip FFI extension not available');
if (getenv('ZVEC_JIEBA_DICT_DIR') !== false) die('skip ZVEC_JIEBA_DICT_DIR overrides the init option');
?>
--FILE--
<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/ZVec.php';

// Validation must reject bad values *before* any FFI call: upstream
// GlobalConfig::initialize() flips its "initialized" flag before validating, so a
// value it rejects would still leave the library marked initialized and every
// later init() would silently do nothing.
$rejected = [];
foreach ([
    'too high' => 1.5,
    'negative' => -0.1,
    'NaN' => NAN,
] as $label => $ratio) {
    try {
        ZVec::init(ftsBruteForceByKeysRatio: $ratio);
        echo "$label: NOT REJECTED\n";
    } catch (ZVecException $e) {
        echo "$label: rejected\n";
    }
}

foreach ([
    'empty dir' => '',
    'missing dir' => '/nonexistent/zvec/jieba',
] as $label => $dir) {
    try {
        ZVec::init(jiebaDictDir: $dir);
        echo "$label: NOT REJECTED\n";
    } catch (ZVecException $e) {
        echo "$label: rejected\n";
    }
}

// A folder that exists but lacks the dictionary files would be fatal upstream:
// cppjieba calls abort() instead of returning a Status, killing the process.
$emptyDir = __DIR__ . '/../test_dbs/jieba_empty_' . uniqid();
mkdir($emptyDir, 0777, true);
try {
    ZVec::init(jiebaDictDir: $emptyDir);
    echo "incomplete dir: NOT REJECTED\n";
} catch (ZVecException $e) {
    echo "incomplete dir: rejected\n";
} finally {
    exec('rm -rf ' . escapeshellarg($emptyDir));
}

echo 'pre-init: ' . (ZVec::isInitialized() ? '1' : '0') . "\n";

// zvec v0.9.0 embeds the default dictionary and reads ZVEC_JIEBA_DICT_DIR for
// a global override. The init option maps to that variable when it is unset.
// The files only need to pass PHP validation; no jieba query runs here.
$customDir = __DIR__ . '/../test_dbs/jieba_custom_' . uniqid();
mkdir($customDir, 0777, true);
file_put_contents($customDir . '/jieba.dict.utf8', '');
file_put_contents($customDir . '/hmm_model.utf8', '');
try {
    ZVec::init(
        logType: ZVec::LOG_CONSOLE,
        logLevel: ZVec::LOG_WARN,
        jiebaDictDir: $customDir,
        ftsBruteForceByKeysRatio: 0.2,
    );

    // The value is stored as a C float, so compare as a string, not with ===.
    echo 'ratio: ' . sprintf('%.2f', ZVec::getFtsBruteForceByKeysRatio()) . "\n";
    echo 'dir matches: ' . (ZVec::getJiebaDictDir() === $customDir ? 'yes' : 'no') . "\n";
    echo 'env dir: ' . (getenv('ZVEC_JIEBA_DICT_DIR') === $customDir ? 'set' : 'missing') . "\n";
} finally {
    exec('rm -rf ' . escapeshellarg($customDir));
}
?>
--EXPECT--
too high: rejected
negative: rejected
NaN: rejected
empty dir: rejected
missing dir: rejected
incomplete dir: rejected
pre-init: 0
ratio: 0.20
dir matches: yes
env dir: set
