--TEST--
PHP ini isolation: lint tools and the CI test runner ignore the machine's main php.ini (#188)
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

// Active shell lines only: full-line comments are dropped and a trailing
// comment is cut at a '#' following a space, tab, or one of ;|&(), so
// commented-out text can neither satisfy a count nor break one.
function activeShellLines(string $path): array
{
    $lines = [];
    foreach (file($path, FILE_IGNORE_NEW_LINES) as $line) {
        $trimmed = ltrim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '#')) {
            continue;
        }
        if (preg_match('/[ \t;|&()]#/', $line, $m, PREG_OFFSET_CAPTURE) === 1) {
            $line = substr($line, 0, $m[0][1]);
        }
        $lines[] = $line;
    }
    return $lines;
}

$tools = ['php-cs-fixer' => 2, 'phpstan' => 1, 'rector' => 2];
$lintLines = activeShellLines("$root/bin/lint.sh");
$lintActive = implode("\n", $lintLines);

// Every PHP tool in bin/lint.sh must run through php_analysis(), which
// replaces the machine's main php.ini with the generated PHPRC ini. A bare
// vendor/bin/<tool> call inherits whatever the main php.ini has enabled
// (for example a pre-installed legacy zvec extension, #188). Count
// occurrences, not lines: a prefixed command on a line must not exempt a
// second, bare command on the same line.
foreach ($tools as $tool => $expected) {
    $n = substr_count($lintActive, "php_analysis vendor/bin/$tool");
    echo "$tool isolated calls: $n\n";
    if ($n !== $expected) {
        $failures++;
    }
}

$bare = 0;
foreach ($lintLines as $line) {
    preg_match_all('/vendor\/bin\/(?:php-cs-fixer|phpstan|rector)\b/', $line, $m);
    $isolated = 0;
    foreach (array_keys($tools) as $tool) {
        $isolated += substr_count($line, "php_analysis vendor/bin/$tool");
    }
    $bare += count($m[0]) - $isolated;
}
echo "bare PHP tool calls in bin/lint.sh: $bare\n";
if ($bare !== 0) {
    $failures++;
}

// The helper itself must execute the given command under the generated
// PHPRC ini; a no-op body would pass the call counts above.
$helperOk = false;
if (preg_match('/php_analysis\(\)\s*\{(.*?)\n\}/s', $lintActive, $m) === 1) {
    $helperOk = str_contains($m[1], 'PHPRC="$ANALYSIS_INI"')
        && str_contains($m[1], 'php ')
        && str_contains($m[1], '"$@"')
        && !str_contains($m[1], '|| true')
        && !str_contains($m[1], 'php -n')
        && str_contains($lintActive, 'ANALYSIS_INI="$(mktemp');
}
echo 'php_analysis helper runs command under PHPRC ini: ' . ($helperOk ? 'yes' : 'NO') . "\n";
if (!$helperOk) {
    $failures++;
}

// The CI test runner must disable the machine php.ini (-n) so a legacy
// zvec extension cannot shadow the FFI classes, and must restore FFI
// when -n would otherwise drop it (shared ffi.so from conf.d). Check
// active lines only, so commented text cannot satisfy these.
$runnerActive = implode("\n", activeShellLines("$root/.github/scripts/run-tests.sh"));
$noIni = str_contains($runnerActive, 'ARGS=(-n)');
$ffiFallback = str_contains($runnerActive, '-d extension=ffi');
echo 'run-tests.sh disables php.ini: ' . ($noIni ? 'yes' : 'NO') . "\n";
echo 'run-tests.sh restores FFI if missing under -n: ' . ($ffiFallback ? 'yes' : 'NO') . "\n";
if (!$noIni || !$ffiFallback) {
    $failures++;
}

// Presence alone is not propagation: ARGS must be exported to
// TEST_PHP_ARGS for run-tests.php child processes, and the runner must
// actually invoke run-tests.php with ARGS. Deleting either must fail.
$exportsArgs = str_contains($runnerActive, 'export TEST_PHP_ARGS="${ARGS[*]}"');
$invokesRunner = str_contains($runnerActive, 'php "${ARGS[@]}" run-tests.php');
echo 'run-tests.sh exports TEST_PHP_ARGS from ARGS: ' . ($exportsArgs ? 'yes' : 'NO') . "\n";
echo 'run-tests.sh runs run-tests.php with ARGS: ' . ($invokesRunner ? 'yes' : 'NO') . "\n";
if (!$exportsArgs || !$invokesRunner) {
    $failures++;
}

echo $failures === 0 ? "PASS\n" : "FAIL ($failures)\n";
?>
--EXPECT--
php-cs-fixer isolated calls: 2
phpstan isolated calls: 1
rector isolated calls: 2
bare PHP tool calls in bin/lint.sh: 0
php_analysis helper runs command under PHPRC ini: yes
run-tests.sh disables php.ini: yes
run-tests.sh restores FFI if missing under -n: yes
run-tests.sh exports TEST_PHP_ARGS from ARGS: yes
run-tests.sh runs run-tests.php with ARGS: yes
PASS
