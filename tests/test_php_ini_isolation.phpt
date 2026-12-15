--TEST--
PHP ini isolation: lint tools and the CI test runner ignore the machine php.ini (#188)
--SKIPIF--
<?php
$root = __DIR__ . '/..';
if (!is_readable("$root/bin/lint.sh") || !is_readable("$root/.github/scripts/run-tests.sh")) {
    die('skip lint/test entry point scripts not readable');
}
?>
--FILE--
<?php
$root = __DIR__ . '/..';
$failures = 0;

$lint = file_get_contents("$root/bin/lint.sh");

// Every PHP tool in bin/lint.sh must run through php_analysis(), which
// replaces the machine php.ini with the generated PHPRC ini. A bare
// vendor/bin/<tool> call inherits whatever php.ini has enabled (for
// example a pre-installed legacy zvec extension, #188) and makes the
// lint result machine-dependent.
foreach (['php-cs-fixer' => 2, 'phpstan' => 1, 'rector' => 2] as $tool => $expected) {
    $n = substr_count($lint, "php_analysis vendor/bin/$tool");
    echo "$tool isolated calls: $n\n";
    if ($n !== $expected) {
        $failures++;
    }
}

$bare = 0;
foreach (file("$root/bin/lint.sh", FILE_IGNORE_NEW_LINES) as $line) {
    $trimmed = ltrim($line);
    if ($trimmed === '' || str_starts_with($trimmed, '#')) {
        continue;
    }
    if (preg_match('/vendor\/bin\/(php-cs-fixer|phpstan|rector)\b/', $line)
        && !str_contains($line, 'php_analysis vendor/bin/')) {
        $bare++;
    }
}
echo "bare PHP tool calls in bin/lint.sh: $bare\n";
if ($bare !== 0) {
    $failures++;
}

// The CI test runner must disable the machine php.ini (-n) so a legacy
// zvec extension cannot shadow the FFI classes, and must restore FFI
// when -n would otherwise drop it (shared ffi.so from conf.d).
$runner = file_get_contents("$root/.github/scripts/run-tests.sh");
$noIni = str_contains($runner, 'ARGS=(-n)');
$ffiFallback = str_contains($runner, '-d extension=ffi');
echo 'run-tests.sh disables php.ini: ' . ($noIni ? 'yes' : 'NO') . "\n";
echo 'run-tests.sh restores FFI if missing under -n: ' . ($ffiFallback ? 'yes' : 'NO') . "\n";
if (!$noIni || !$ffiFallback) {
    $failures++;
}

echo $failures === 0 ? "PASS\n" : "FAIL ($failures)\n";
?>
--EXPECT--
php-cs-fixer isolated calls: 2
phpstan isolated calls: 1
rector isolated calls: 2
bare PHP tool calls in bin/lint.sh: 0
run-tests.sh disables php.ini: yes
run-tests.sh restores FFI if missing under -n: yes
PASS
