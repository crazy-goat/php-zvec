--TEST--
Runner artifacts: every file run-tests.php can leave in tests/ is git-ignored, hand-written tests/*.php is not (#194)
--SKIPIF--
<?php if (!is_readable(__DIR__ . '/../.gitignore')) die('skip .gitignore not readable'); ?>
--FILE--
<?php
$patterns = [];
foreach (file(__DIR__ . '/../.gitignore', FILE_IGNORE_NEW_LINES) as $line) {
    $line = trim($line);
    if ($line !== '' && !str_starts_with($line, '#')) {
        $patterns[] = $line;
    }
}
$isIgnored = static function (string $path) use ($patterns): bool {
    foreach ($patterns as $pattern) {
        if (fnmatch($pattern, $path)) {
            return true;
        }
    }
    return false;
};

// Every suffix run-tests.php writes next to a .phpt (run-tests.php:1943-1965
// and the .phps copy at run-tests.php:1968). A failed or expected-fail test
// keeps these files for debugging; a passing test removes most of them.
$suffixes = [
    'diff',
    'exp',
    'log',
    'out',
    'sh',
    'stdin',
    'post',
    'mem',
    'php.tmp-extract',
    'skip.php',
    'clean.php',
    'preload.php',
    'phpt.phps',
];
$failures = 0;
foreach ($suffixes as $suffix) {
    $ignored = $isIgnored('tests/example.' . $suffix);
    echo $suffix . ': ' . ($ignored ? 'ignored' : 'NOT IGNORED') . "\n";
    if (!$ignored) {
        $failures++;
    }
}
// Hand-written legacy tests are tracked .php files (run-tests.php never
// writes that name since #187), so they must stay visible to git.
foreach (['php', 'phpt'] as $suffix) {
    $ignored = $isIgnored('tests/example.' . $suffix);
    echo $suffix . ': ' . ($ignored ? 'IGNORED' : 'not ignored') . "\n";
    if ($ignored) {
        $failures++;
    }
}
echo $failures === 0 ? "PASS\n" : "FAIL ($failures)\n";
?>
--EXPECT--
diff: ignored
exp: ignored
log: ignored
out: ignored
sh: ignored
stdin: ignored
post: ignored
mem: ignored
php.tmp-extract: ignored
skip.php: ignored
clean.php: ignored
preload.php: ignored
phpt.phps: ignored
php: not ignored
phpt: not ignored
PASS
