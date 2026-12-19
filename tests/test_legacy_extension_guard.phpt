--TEST--
Legacy zvec extension guard: without zvec the FFI classes and global aliases load
--SKIPIF--
<?php
if (!extension_loaded('FFI')) die('skip FFI extension not available');
if (extension_loaded('zvec')) die('skip legacy zvec extension is loaded');
?>
--FILE--
<?php
require_once __DIR__ . '/../src/ZVec.php';
require_once __DIR__ . '/../src/Installer.php';

$classes = [
    'CrazyGoat\\ZVec\\ZVec',
    'CrazyGoat\\ZVec\\ZVecIndexParams',
    'CrazyGoat\\ZVec\\ZVecGroupByVectorQuery',
    'CrazyGoat\\ZVec\\ZVecCollectionStats',
    'CrazyGoat\\ZVec\\ZVecFieldSchema',
    'CrazyGoat\\ZVec\\ZVecDocIterator',
    'CrazyGoat\\ZVec\\Installer',
    'ZVec',
    'ZVecIndexParams',
    'ZVecGroupByVectorQuery',
    'ZVecCollectionStats',
    'ZVecFieldSchema',
    'ZVecDocIterator',
];
$missing = [];
foreach ($classes as $class) {
    if (!class_exists($class, false)) {
        $missing[] = $class;
    }
}
echo 'missing=' . ($missing === [] ? 'none' : implode(',', $missing)) . "\n";
echo 'zvec_loaded=' . (extension_loaded('zvec') ? 'yes' : 'no') . "\n";
echo 'ZVec_alias=' . ((new ReflectionClass('ZVec'))->getName() === 'CrazyGoat\\ZVec\\ZVec' ? 'yes' : 'no') . "\n";
echo 'ZVecIndexParams_alias=' . ((new ReflectionClass('ZVecIndexParams'))->getName() === 'CrazyGoat\\ZVec\\ZVecIndexParams' ? 'yes' : 'no') . "\n";
echo 'global_Installer=' . (class_exists('Installer', false) ? 'present' : 'absent') . "\n";
?>
--EXPECT--
missing=none
zvec_loaded=no
ZVec_alias=yes
ZVecIndexParams_alias=yes
global_Installer=absent
