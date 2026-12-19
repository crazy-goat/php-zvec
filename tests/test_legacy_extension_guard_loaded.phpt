--TEST--
Legacy zvec extension guard: with zvec loaded FFI classes and aliases stay unloaded while Installer stays namespaced
--SKIPIF--
<?php
$ext = getenv('ZVEC_EXT');
if ($ext === false || $ext === '') {
    $ext = __DIR__ . '/../php-ext/modules/zvec.so';
}
if (!is_file($ext)) {
    die('skip zvec extension module not built');
}
$cmd = escapeshellarg(PHP_BINARY) . ' -n -d extension=' . escapeshellarg($ext)
    . ' -r ' . escapeshellarg('exit(extension_loaded("zvec") ? 0 : 1);') . ' 2>/dev/null';
exec($cmd, $out, $rc);
if ($rc !== 0) {
    die('skip zvec extension module cannot load in ' . PHP_BINARY);
}
?>
--FILE--
<?php
$ext = getenv('ZVEC_EXT');
if ($ext === false || $ext === '') {
    $ext = __DIR__ . '/../php-ext/modules/zvec.so';
}
$root = realpath(__DIR__ . '/..');
$code = '
require ' . var_export($root . '/src/ZVec.php', true) . ';
require ' . var_export($root . '/src/Installer.php', true) . ';
$zvec = new ReflectionClass("ZVec");
echo "zvec_loaded=" . (extension_loaded("zvec") ? "yes" : "no") . "\n";
echo "ZVec_internal=" . ($zvec->isInternal() ? "yes" : "no") . "\n";
echo "ZVec_extension=" . $zvec->getExtensionName() . "\n";
foreach (["ZVecIndexParams", "CrazyGoat\\ZVec\\ZVecException", "CrazyGoat\\ZVec\\ZVecIndexParams", "CrazyGoat\\ZVec\\ZVec", "CrazyGoat\\ZVec\\Installer", "Installer"] as $class) {
    echo $class . "=" . (class_exists($class, false) ? "present" : "absent") . "\n";
}
';
$cmd = escapeshellarg(PHP_BINARY) . ' -n -d extension=' . escapeshellarg($ext)
    . ' -r ' . escapeshellarg($code) . ' 2>&1';
exec($cmd, $lines, $rc);
echo implode("\n", $lines) . "\n";
echo 'exit=' . $rc . "\n";
?>
--EXPECT--
zvec_loaded=yes
ZVec_internal=yes
ZVec_extension=zvec
ZVecIndexParams=absent
CrazyGoat\ZVec\ZVecException=absent
CrazyGoat\ZVec\ZVecIndexParams=absent
CrazyGoat\ZVec\ZVec=present
CrazyGoat\ZVec\Installer=present
Installer=absent
exit=0
