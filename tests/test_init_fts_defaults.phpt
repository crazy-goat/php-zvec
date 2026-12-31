--TEST--
ZVec::init(): upstream defaults for jiebaDictDir and ftsBruteForceByKeysRatio
--SKIPIF--
<?php
if (extension_loaded('zvec')) die('skip Native zvec extension loaded (use FFI)');
if (!extension_loaded('ffi')) die('skip FFI extension not available');
?>
--FILE--
<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/ZVec.php';

// No new options: the getters must report the upstream defaults, and the
// embedded jieba dictionary must still be picked up automatically.
ZVec::init(logType: ZVec::LOG_CONSOLE, logLevel: ZVec::LOG_WARN);

echo 'ratio: ' . sprintf('%.2f', ZVec::getFtsBruteForceByKeysRatio()) . "\n";

echo 'jieba dict: ' . (ZVec::getJiebaDictDir() === 'embedded' ? 'embedded' : 'other') . "\n";
echo 'is initialized: ' . (ZVec::isInitialized() ? 'yes' : 'no') . "\n";
?>
--EXPECT--
ratio: 0.05
jieba dict: embedded
is initialized: yes
