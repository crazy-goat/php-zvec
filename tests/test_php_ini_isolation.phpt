--TEST--
PHP ini isolation: lint tools and the CI test runner ignore the machine's main php.ini except the copied extension_dir (#188)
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

// Active shell lines only. Guarantee: a '#' starts a comment only
// outside single and double quotes, and only at start of line or after
// whitespace or one of ;|&(). Quoted text (including ";#") never starts
// a comment here, and ${#failed[@]} stays intact because its '#' follows
// '{'. Backslash escapes the next byte inside double quotes. Commented-
// out text can therefore neither satisfy a count nor hide real code.
function activeShellLines(string $path): array
{
    $lines = [];
    foreach (file($path, FILE_IGNORE_NEW_LINES) as $line) {
        $trimmed = ltrim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '#')) {
            continue;
        }
        $inSingle = false;
        $inDouble = false;
        $cut = strlen($line);
        for ($i = 0; $i < strlen($line); $i++) {
            $ch = $line[$i];
            if ($inSingle) {
                if ($ch === "'") {
                    $inSingle = false;
                }
                continue;
            }
            if ($inDouble) {
                if ($ch === '\\') {
                    $i++;
                    continue;
                }
                if ($ch === '"') {
                    $inDouble = false;
                }
                continue;
            }
            if ($ch === "'") {
                $inSingle = true;
                continue;
            }
            if ($ch === '"') {
                $inDouble = true;
                continue;
            }
            if ($ch === '#' && ($i === 0 || $line[$i - 1] === ' ' || $line[$i - 1] === "\t" || str_contains(';|&()', $line[$i - 1]))) {
                $cut = $i;
                break;
            }
        }
        $lines[] = substr($line, 0, $cut);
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
// Both counters use the same trailing boundary (?![\w-]): a name like
// phpstanfoo is neither an isolated nor a bare call and cannot cancel
// a real call out of the bare total.
foreach ($tools as $tool => $expected) {
    preg_match_all('/php_analysis\s+vendor\/bin\/' . preg_quote($tool, '/') . '(?![\w-])/', $lintActive, $m);
    $n = count($m[0]);
    echo "$tool isolated calls: $n\n";
    if ($n !== $expected) {
        $failures++;
    }
}

$bare = 0;
foreach ($lintLines as $line) {
    foreach (array_keys($tools) as $tool) {
        preg_match_all('/vendor\/bin\/' . preg_quote($tool, '/') . '(?![\w-])/', $line, $m, PREG_OFFSET_CAPTURE);
        foreach ($m[0] as [$matched, $offset]) {
            if (preg_match('/php_analysis\s+$/', substr($line, 0, $offset)) !== 1) {
                $bare++;
            }
        }
    }
}
echo "bare PHP tool calls in bin/lint.sh: $bare\n";
if ($bare !== 0) {
    $failures++;
}

// The helper body is pinned by exact normalized content (trimmed lines,
// blanks dropped): any extra, missing, reordered or decoy line fails,
// so a decoy command cannot mask the real one. Suppression and -n are
// also forbidden by regex (||true included).
$helperOk = false;
if (preg_match('/php_analysis\(\)\s*\{(.*?)\n\}/s', $lintActive, $m) === 1) {
    $bodyLines = [];
    foreach (explode("\n", $m[1]) as $bodyLine) {
        $bodyLine = trim($bodyLine);
        if ($bodyLine !== '') {
            $bodyLines[] = $bodyLine;
        }
    }
    $expectedBody = ['env PHPRC="$ANALYSIS_INI" php "${PHP_ANALYSIS_FLAGS[@]}" "$@"'];
    $helperOk = $bodyLines === $expectedBody
        && preg_match('/\|\|\s*true/', $m[1]) !== 1
        && preg_match('/\bphp\s+-n\b/', $m[1]) !== 1
        && str_contains($lintActive, 'ANALYSIS_INI="$(mktemp');
}
echo 'php_analysis helper body is the exact PHPRC command: ' . ($helperOk ? 'yes' : 'NO') . "\n";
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

// Order is part of propagation: the FFI append must land in ARGS before
// the export snapshots it, and the invocation must run after the export.
$posDecl = strpos($runnerActive, 'ARGS=(-n)');
$posFfi = strpos($runnerActive, '-d extension=ffi');
$posExport = strpos($runnerActive, 'export TEST_PHP_ARGS="${ARGS[*]}"');
$posInvoke = strpos($runnerActive, 'php "${ARGS[@]}" run-tests.php');
$ordered = $posDecl !== false && $posFfi !== false && $posExport !== false && $posInvoke !== false
    && $posDecl < $posFfi && $posFfi < $posExport && $posExport < $posInvoke;
echo 'run-tests.sh ARGS order (-n < FFI append < export < invocation): ' . ($ordered ? 'yes' : 'NO') . "\n";
if (!$ordered) {
    $failures++;
}

echo $failures === 0 ? "PASS\n" : "FAIL ($failures)\n";
?>
--EXPECT--
php-cs-fixer isolated calls: 2
phpstan isolated calls: 1
rector isolated calls: 2
bare PHP tool calls in bin/lint.sh: 0
php_analysis helper body is the exact PHPRC command: yes
run-tests.sh disables php.ini: yes
run-tests.sh restores FFI if missing under -n: yes
run-tests.sh exports TEST_PHP_ARGS from ARGS: yes
run-tests.sh runs run-tests.php with ARGS: yes
run-tests.sh ARGS order (-n < FFI append < export < invocation): yes
PASS
