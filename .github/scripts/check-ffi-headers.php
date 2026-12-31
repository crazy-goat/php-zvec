#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Compare the normalized declaration signatures of the canonical C++ FFI header
 * and the runtime header loaded by FFI::cdef(). bin/lint.sh calls this check.
 *
 * Usage:
 *   php .github/scripts/check-ffi-headers.php [--self-test] [canonical-header php-header]
 */

/**
 * Remove one extern "C" { ... } wrapper and return its contents in place.
 *
 * @return array{0: string, 1: bool}
 */
function stripExternC(string $source): array
{
    if (!preg_match('/extern\s+"C"\s*\{/', $source, $match, PREG_OFFSET_CAPTURE)) {
        return [$source, false];
    }

    $start = $match[0][1];
    $open = $start + strlen($match[0][0]) - 1;
    $depth = 0;
    $length = strlen($source);
    for ($i = $open; $i < $length; $i++) {
        if ($source[$i] === '{') {
            $depth++;
        } elseif ($source[$i] === '}') {
            $depth--;
            if ($depth === 0) {
                $inner = substr($source, $open + 1, $i - $open - 1);
                return [substr($source, 0, $start) . $inner . substr($source, $i + 1), true];
            }
        }
    }

    return [$source, false];
}

/**
 * Strip C/C++ block and line comments without truncating string or char literals
 * that contain "//" or "/*".
 */
function stripComments(string $source): string
{
    $out = '';
    $length = strlen($source);
    $quote = null;

    for ($i = 0; $i < $length; $i++) {
        $char = $source[$i];
        $next = $i + 1 < $length ? $source[$i + 1] : '';

        if ($quote !== null) {
            $out .= $char;
            if ($char === '\\' && $next !== '') {
                $out .= $next;
                $i++;
            } elseif ($char === $quote) {
                $quote = null;
            }
            continue;
        }

        if ($char === '"' || $char === "'") {
            $quote = $char;
            $out .= $char;
            continue;
        }

        if ($char === '/' && $next === '*') {
            $i += 2;
            while ($i < $length) {
                if ($source[$i] === "\n") {
                    $out .= "\n";
                }
                if ($source[$i] === '*' && $i + 1 < $length && $source[$i + 1] === '/') {
                    $i++;
                    break;
                }
                $i++;
            }
            continue;
        }

        if ($char === '/' && $next === '/') {
            while ($i < $length && $source[$i] !== "\n") {
                $i++;
            }
            if ($i < $length) {
                $out .= "\n";
            }
            continue;
        }

        $out .= $char;
    }

    return $out;
}

function normalizeSource(string $source): string
{
    $source = str_replace(["\r\n", "\r"], "\n", $source);
    $source = stripComments($source);

    $kept = [];
    $inDirective = false;
    foreach (explode("\n", $source) as $line) {
        if ($inDirective) {
            $inDirective = str_ends_with(rtrim($line), '\\');
            continue;
        }
        if (preg_match('/^\s*#/', $line)) {
            $inDirective = str_ends_with(rtrim($line), '\\');
            continue;
        }
        $kept[] = $line;
    }
    $source = implode("\n", $kept);
    [$source] = stripExternC($source);

    return $source;
}

/**
 * @return list<array{normalized: string, name: ?string, isFunction: bool}>
 */
function parseDeclarations(string $source): array
{
    $source = normalizeSource($source);
    $declarations = [];
    $buffer = '';
    $braceDepth = 0;
    $length = strlen($source);

    for ($i = 0; $i < $length; $i++) {
        $char = $source[$i];
        if ($char === '{') {
            $braceDepth++;
        } elseif ($char === '}') {
            $braceDepth--;
            if ($braceDepth < 0) {
                throw new RuntimeException('unbalanced closing brace in header');
            }
        }
        $buffer .= $char;
        if ($char === ';' && $braceDepth === 0) {
            $declaration = trim($buffer);
            $buffer = '';
            if ($declaration === '' || $declaration === ';') {
                continue;
            }
            $declarations[] = describeDeclaration($declaration);
        }
    }

    if ($braceDepth !== 0) {
        throw new RuntimeException('unbalanced braces in header');
    }
    if (trim($buffer) !== '') {
        throw new RuntimeException('trailing tokens without semicolon: ' . trim($buffer));
    }

    return $declarations;
}

/**
 * @return array{normalized: string, name: ?string, isFunction: bool}
 */
function describeDeclaration(string $declaration): array
{
    $tokens = tokenize($declaration);
    $normalized = implode(' ', $tokens);
    $name = null;
    $isFunction = false;

    if (preg_match('/\b([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $normalized, $match)) {
        $name = $match[1];
        $isFunction = true;
    }

    return ['normalized' => $normalized, 'name' => $name, 'isFunction' => $isFunction];
}

/**
 * @return list<string>
 */
function tokenize(string $source): array
{
    if (!preg_match_all('/[A-Za-z_][A-Za-z0-9_]*|0[xX][0-9A-Fa-f]+|\d+|\S/', $source, $matches)) {
        return [];
    }

    return $matches[0];
}

/**
 * @param list<array{normalized: string, name: ?string, isFunction: bool}> $declarations
 * @return list<string>
 */
function duplicateErrors(array $declarations, string $label): array
{
    $errors = [];
    $counts = [];
    $names = [];
    foreach ($declarations as $declaration) {
        $counts[$declaration['normalized']] = ($counts[$declaration['normalized']] ?? 0) + 1;
        if ($declaration['isFunction'] && $declaration['name'] !== null) {
            $names[$declaration['name']][] = $declaration['normalized'];
        }
    }
    foreach ($counts as $normalized => $count) {
        if ($count > 1) {
            $errors[] = sprintf('duplicate declaration in %s (%d times): %s', $label, $count, $normalized);
        }
    }
    foreach ($names as $name => $signatures) {
        if (count(array_unique($signatures)) > 1) {
            $errors[] = sprintf('duplicate function name in %s: %s', $label, $name);
        }
    }

    return $errors;
}

/**
 * @return list<string>
 */
function checkHeaders(string $canonicalSource, string $phpSource): array
{
    try {
        $canonical = parseDeclarations($canonicalSource);
        $php = parseDeclarations($phpSource);
    } catch (RuntimeException $exception) {
        return ['cannot parse headers: ' . $exception->getMessage()];
    }

    if ($canonical === [] || $php === []) {
        return ['one of the headers contains no declarations'];
    }

    $errors = array_merge(
        duplicateErrors($canonical, 'canonical header'),
        duplicateErrors($php, 'PHP header'),
    );

    $functions = ['canonical' => [], 'php' => []];
    $others = ['canonical' => [], 'php' => []];
    foreach (['canonical' => $canonical, 'php' => $php] as $side => $declarations) {
        foreach ($declarations as $declaration) {
            if ($declaration['isFunction'] && $declaration['name'] !== null) {
                $functions[$side][$declaration['name']][] = $declaration['normalized'];
            } else {
                $others[$side][$declaration['normalized']] = ($others[$side][$declaration['normalized']] ?? 0) + 1;
            }
        }
    }

    $functionNames = array_unique(array_merge(array_keys($functions['canonical']), array_keys($functions['php'])));
    sort($functionNames);
    foreach ($functionNames as $name) {
        $canonicalSignatures = $functions['canonical'][$name] ?? [];
        $phpSignatures = $functions['php'][$name] ?? [];
        sort($canonicalSignatures);
        sort($phpSignatures);
        if ($canonicalSignatures === $phpSignatures) {
            continue;
        }
        if ($canonicalSignatures === []) {
            $errors[] = sprintf('extra function in PHP header (not in canonical header): %s', implode(' ; ', $phpSignatures));
        } elseif ($phpSignatures === []) {
            $errors[] = sprintf('missing function in PHP header: %s', implode(' ; ', $canonicalSignatures));
        } else {
            $errors[] = sprintf(
                "signature mismatch for %s\n  canonical: %s\n  php:       %s",
                $name,
                implode(' ; ', $canonicalSignatures),
                implode(' ; ', $phpSignatures),
            );
        }
    }

    $otherKeys = array_unique(array_merge(array_keys($others['canonical']), array_keys($others['php'])));
    sort($otherKeys);
    foreach ($otherKeys as $normalized) {
        $canonicalCount = $others['canonical'][$normalized] ?? 0;
        $phpCount = $others['php'][$normalized] ?? 0;
        if ($canonicalCount === $phpCount) {
            continue;
        }
        if ($canonicalCount > $phpCount) {
            $errors[] = sprintf('missing typedef/struct in PHP header: %s', $normalized);
        } else {
            $errors[] = sprintf('extra typedef/struct in PHP header: %s', $normalized);
        }
    }

    return $errors;
}

function mutate(string $source, string $search, string $replace): string
{
    if (!str_contains($source, $search)) {
        throw new RuntimeException('self-test mutation target not found: ' . $search);
    }

    return str_replace($search, $replace, $source);
}

function selfTest(): int
{
    $canonical = <<<'C'
#ifndef TEST_H
#define TEST_H

#include <stdint.h>

#ifdef __cplusplus
extern "C" {
#endif

#define TEST_ONLY_MACRO 1

typedef struct {
    int code;
    char message[512];
} test_status_t;

typedef void *test_handle_t;

// canonical comment
test_status_t test_init(int level, const char *name, uint32_t flags);
const char *test_name(test_handle_t handle);
void test_free(test_handle_t handle);

#ifdef __cplusplus
}
#endif

#endif
C;
    $php = <<<'C'
#ifndef TEST_PHP_H
#define TEST_PHP_H

/* PHP comment and a different recipe comment */
#include <stdint.h>

typedef struct {
    int code;
    char message[512];
} test_status_t;
typedef void *test_handle_t;

test_status_t test_init(int level, const char *name,
                        uint32_t flags);
const char *test_name(test_handle_t handle);
void test_free(test_handle_t handle);

#endif
C;

    $failures = [];
    $cases = 0;
    $assert = function (string $name, string $canonicalSource, string $phpSource, int $expectedCount, ?string $needle = null) use (&$failures, &$cases): void {
        $cases++;
        $errors = checkHeaders($canonicalSource, $phpSource);
        if (count($errors) !== $expectedCount) {
            $failures[] = sprintf('%s: expected %d error(s), got %d: %s', $name, $expectedCount, count($errors), implode(' | ', $errors));
            return;
        }
        if ($needle !== null && !str_contains(implode("\n", $errors), $needle)) {
            $failures[] = sprintf('%s: expected error containing "%s", got: %s', $name, $needle, implode(' | ', $errors));
        }
    };

    $assert('matching headers pass', $canonical, $php, 0);
    $assert(
        'declaration order may differ',
        $canonical,
        mutate(
            mutate($php, "const char *test_name(test_handle_t handle);\nvoid test_free(test_handle_t handle);", "void test_free(test_handle_t handle);\nconst char *test_name(test_handle_t handle);"),
            '/* PHP comment and a different recipe comment */',
            "/* PHP comment and a different recipe comment */\n/* const char *commented_out(void); */\n// int line_comment(void);",
        ),
        0,
    );
    $assert(
        'parameter type drift is caught',
        $canonical,
        mutate($php, 'uint32_t flags', 'uint64_t flags'),
        1,
        'signature mismatch for test_init',
    );
    $assert(
        'parameter name drift is caught',
        $canonical,
        mutate($php, 'const char *name', 'const char *label'),
        1,
        'signature mismatch for test_init',
    );
    $assert(
        'argument count mismatch is caught',
        $canonical,
        mutate($php, ",\n                        uint32_t flags", ''),
        1,
        'signature mismatch for test_init',
    );
    $assert(
        'misordered parameters are caught',
        $canonical,
        mutate($php, 'int level, const char *name,', 'const char *name, int level,'),
        1,
        'signature mismatch for test_init',
    );
    $assert(
        'return type drift is caught',
        $canonical,
        mutate($php, 'const char *test_name', 'char *test_name'),
        1,
        'signature mismatch for test_name',
    );
    $assert(
        'missing function in PHP header is caught',
        mutate($canonical, 'void test_free(test_handle_t handle);', "void test_free(test_handle_t handle);\nint test_extra(void);"),
        $php,
        1,
        'missing function in PHP header: int test_extra ( void )',
    );
    $assert(
        'extra function in PHP header is caught',
        $canonical,
        mutate($php, 'void test_free(test_handle_t handle);', "void test_free(test_handle_t handle);\nint test_extra(void);"),
        1,
        'extra function in PHP header',
    );
    $assert(
        'duplicate declaration in PHP header is caught',
        $canonical,
        mutate($php, 'void test_free(test_handle_t handle);', "void test_free(test_handle_t handle);\nvoid test_free(test_handle_t handle);"),
        2,
        'duplicate declaration in PHP header',
    );
    $assert(
        'duplicate declaration in both headers is still caught',
        mutate($canonical, 'void test_free(test_handle_t handle);', "void test_free(test_handle_t handle);\nvoid test_free(test_handle_t handle);"),
        mutate($php, 'void test_free(test_handle_t handle);', "void test_free(test_handle_t handle);\nvoid test_free(test_handle_t handle);"),
        2,
        'duplicate declaration in canonical header',
    );
    $assert(
        'struct field drift is caught',
        $canonical,
        mutate($php, 'char message[512]', 'char message[256]'),
        2,
        'missing typedef/struct in PHP header',
    );
    $assert(
        'macro-only canonical declaration is ignored',
        $canonical,
        mutate($php, 'typedef void *test_handle_t;', "typedef void *test_handle_t;\n#define TEST_ONLY_MACRO 1"),
        0,
    );
    $assert(
        'comment markers inside string literals are preserved',
        mutate($canonical, 'void test_free(test_handle_t handle);', "void test_free(test_handle_t handle);\nstatic const char *TEST_URL = \"https://example.com/*ok*/\";"),
        mutate($php, 'void test_free(test_handle_t handle);', "void test_free(test_handle_t handle);\nstatic const char *TEST_URL = \"https://other.example/*ok*/\";"),
        2,
        'TEST_URL',
    );

    if ($failures !== []) {
        fwrite(STDERR, "self-test failed:\n - " . implode("\n - ", $failures) . "\n");
        return 1;
    }
    echo sprintf("self-test passed (%d cases)\n", $cases);
    return 0;
}

$args = array_slice($argv, 1);
if (in_array('--self-test', $args, true)) {
    exit(selfTest());
}
$paths = array_values(array_filter($args, static fn (string $arg): bool => $arg !== '--self-test'));
if ($paths === []) {
    $root = dirname(__DIR__, 2);
    $paths = [$root . '/ffi/zvec_ffi.h', $root . '/ffi/zvec_ffi_php.h'];
} elseif (count($paths) !== 2) {
    fwrite(STDERR, "usage: php .github/scripts/check-ffi-headers.php [--self-test] [canonical-header php-header]\n");
    exit(2);
}

[$canonicalPath, $phpPath] = $paths;
$canonicalSource = @file_get_contents($canonicalPath);
$phpSource = @file_get_contents($phpPath);
if ($canonicalSource === false || $phpSource === false) {
    fwrite(STDERR, sprintf("cannot read headers: %s, %s\n", $canonicalPath, $phpPath));
    exit(2);
}

$errors = checkHeaders($canonicalSource, $phpSource);
if ($errors !== []) {
    fwrite(STDERR, "FFI header declarations differ:\n - " . implode("\n - ", $errors) . "\n");
    fwrite(STDERR, "Keep ffi/zvec_ffi_php.h in sync with ffi/zvec_ffi.h (see the recipe at the top of ffi/zvec_ffi_php.h).\n");
    exit(1);
}

$canonicalCount = count(parseDeclarations($canonicalSource));
$phpCount = count(parseDeclarations($phpSource));
echo sprintf("FFI header declarations match (%d canonical, %d PHP)\n", $canonicalCount, $phpCount);
exit(0);
