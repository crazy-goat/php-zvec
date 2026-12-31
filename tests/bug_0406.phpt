--TEST--
Bug 0406: zvec-install picked the musl build on glibc systems that also have musl
--SKIPIF--
<?php if (PHP_OS_FAMILY !== 'Linux') die('skip Linux only'); ?>
--FILE--
<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/Installer.php';

$isMusl = new ReflectionMethod(CrazyGoat\ZVec\Installer::class, 'isMusl');
$cases = [
    'glibc' => "7f00-7f01 r-xp 00000000 08:01 1    /usr/lib/x86_64-linux-gnu/libc.so.6\n",
    'old glibc' => "7f00-7f01 r-xp 00000000 08:01 1    /lib64/libc-2.28.so\n",
    'musl' => "7f00-7f01 r-xp 00000000 08:01 1    /lib/ld-musl-x86_64.so.1\n",
    'glibc, other libc* libraries' => "7f00-7f01 r--p 00000000 08:01 1    /usr/lib/libcurl.so.4\n7f02-7f03 r-xp 00000000 08:01 2    /usr/lib/libc.so.6\n",
];
foreach ($cases as $name => $maps) {
    echo "$name: ", $isMusl->invoke(null, $maps) ? 'musl' : 'glibc', "\n";
}

// Without a known libc in the map the installer falls back to the loader file.
$loaderExists = glob('/lib/ld-musl-*.so.1') !== [];
echo 'fallback: ', $isMusl->invoke(null, '') === $loaderExists ? 'ok' : 'FAIL', "\n";

// The running PHP must get the build for its own libc.
$maps = (string) @file_get_contents('/proc/self/maps');
if ($maps !== '') {
    $expected = str_contains($maps, '/ld-musl-') ? 'musl' : 'glibc';
    echo 'this process: ', str_contains(CrazyGoat\ZVec\Installer::platformLabel(), "($expected)") ? 'ok' : 'FAIL', "\n";
} else {
    echo "this process: ok\n";
}
?>
--EXPECT--
glibc: glibc
old glibc: glibc
musl: musl
glibc, other libc* libraries: glibc
fallback: ok
this process: ok
