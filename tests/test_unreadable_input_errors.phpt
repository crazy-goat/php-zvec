--TEST--
Unreadable or unencodable input gives a clear exception, not a TypeError (#249)
--SKIPIF--
<?php
if (extension_loaded('zvec')) die('skip Native zvec extension loaded (use FFI)');
if (!extension_loaded('ffi')) die('skip FFI extension not available');
?>
--FILE--
<?php
require_once __DIR__ . '/../src/ZVec.php';
require_once __DIR__ . '/../src/Installer.php';
require_once __DIR__ . '/../src/embeddings/OpenAIDenseEmbedding.php';

try {
    @CrazyGoat\ZVec\Installer::verifyChecksum(__DIR__ . '/does_not_exist.tar.gz', str_repeat('a', 64));
} catch (Throwable $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}

// Invalid UTF-8 cannot be encoded as JSON. The request must stop before it is sent.
$embedding = new CrazyGoat\ZVec\OpenAIDenseEmbedding(apiKey: 'test', baseUrl: 'http://127.0.0.1:9');
try {
    $embedding->embed("\xB1\x31");
} catch (Throwable $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}
?>
--EXPECT--
RuntimeException: Cannot read file for checksum: does_not_exist.tar.gz
CrazyGoat\ZVec\ZVecException: Cannot encode request as JSON: Malformed UTF-8 characters, possibly incorrectly encoded
