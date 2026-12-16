--TEST--
Docs consistency: no conflict markers, no duplicate API entries, new v0.6.0 API documented
--SKIPIF--
<?php
$root = __DIR__ . '/..';
foreach (['README.md', 'CHANGELOG.md', 'MIGRATION.md', 'AGENTS.md'] as $f) {
    if (!is_readable("$root/$f")) die("skip missing $f");
}
?>
--FILE--
<?php
$root = __DIR__ . '/..';
$failures = 0;

// str_pad() is locale- and version-sensitive for this repo's purposes, so pad
// explicitly: the expected output below is plain ASCII alignment.
function pad(string $s, int $n): string
{
    return $s . str_repeat(' ', max(1, $n - strlen($s)));
}

// 1. No unresolved merge conflict markers anywhere in the tracked docs.
$markers = 0;
foreach (['README.md', 'CHANGELOG.md', 'MIGRATION.md', 'AGENTS.md'] as $f) {
    $lines = file("$root/$f", FILE_IGNORE_NEW_LINES);
    foreach ($lines as $i => $line) {
        if (preg_match('/^(<<<<<<<|>>>>>>>)( |$)/', $line)) {
            echo "CONFLICT MARKER $f:" . ($i + 1) . ": $line\n";
            $markers++;
            $failures++;
        }
    }
}
// 1b. Changelog section/link self-consistency. Deliberately hermetic: an
//     earlier revision of this test shelled out to `gh` and read the GitHub
//     API, which made it pass locally (authenticated) and fail in CI (not
//     authenticated, empty result read as "no releases"). Everything below
//     needs only the file itself.
$changelog = file_get_contents("$root/CHANGELOG.md");
preg_match_all('/^## \[(\d+\.\d+\.\d+)\]/m', $changelog, $sections);
$documented = $sections[1];

preg_match_all('/^\[(\d+\.\d+\.\d+)\]: (\S+)$/m', $changelog, $l, PREG_SET_ORDER);
$linked = [];
foreach ($l as [, $ver, $url]) {
    $linked[$ver] = $url;
}

// 0.3.9 has a compare link but no section. It was tagged and never published as
// a release, predating the changelog discipline; the orphan link still resolves
// to a valid compare view, so it is not treated as a defect here.
$knownOrphans = ['0.3.9'];

$semver = array_values(array_filter(
    array_keys($linked),
    fn($v) => (bool) preg_match('/^\d+\.\d+\.\d+$/', $v)
));
$semver = array_values(array_diff($semver, $knownOrphans));
usort($semver, 'version_compare');
usort($documented, 'version_compare');
usort($documented, fn($a, $b) => version_compare($b, $a));
echo 'linked versions checked: ' . count($semver) . "\n";

// Every linked version must also have a section: a compare link pointing at a
// version nobody documented is as wrong as a section without a link.
$orphanLinks = array_values(array_diff($semver, $documented));
echo 'compare link without a section: ' . ($orphanLinks === [] ? 'none' : implode(',', $orphanLinks)) . "\n";
if ($orphanLinks !== []) {
    $failures++;
}

// The linked+documented versions must descend from the top of the file.
$linkedInFile = array_values(array_intersect($documented, $semver));
$sortedCheck = $linkedInFile;
usort($sortedCheck, 'version_compare');
$sortedCheck = array_reverse($sortedCheck);
echo 'linked sections in descending order: ' . ($linkedInFile === $sortedCheck ? 'yes' : 'NO') . "\n";
if ($linkedInFile !== $sortedCheck) {
    $failures++;
}

// [Unreleased] must compare against the newest linked version, otherwise every
// link in the file is off by one.
$newest = $sortedCheck[0] ?? '';
$hasUnreleased = $newest !== ''
    && str_contains($changelog, "[Unreleased]: https://github.com/crazy-goat/php-zvec/compare/v$newest...HEAD");
echo 'unreleased link: ' . ($hasUnreleased ? "points at v$newest" : "STALE (expected v$newest)") . "\n";
if (!$hasUnreleased) {
    $failures++;
}

// The newest section's compare link must span the version before it, not an
// unrelated one -- this is what was off before: v0.5.0's link jumped to the
// 0.4.10 that happened to be newest when it was written.
$idx = array_search($newest, $sortedCheck, true);
$prev = $sortedCheck[$idx + 1] ?? null;
$newestLink = $linked[$newest] ?? '';
echo 'newest section link spans: ' . ($prev !== null && str_contains($newestLink, "v$prev...v$newest") ? "v$prev...v$newest" : "UNEXPECTED ($newestLink)") . "\n";
if ($prev !== null && !str_contains($newestLink, "v$prev...v$newest")) {
    $failures++;
}


echo "conflict markers: " . ($markers === 0 ? "none" : "$markers found") . "\n";

// 2. Every milestone v0.6.0 public API entry is documented in README exactly once
//    in its signature block (the block that lists `->method(...)` shapes).
$readme = file_get_contents("$root/README.md");
// Count only real signature lines -- a name mentioned in a trailing comment
// (e.g. "needs setIncludeDocId(true)") is a cross-reference, not an entry.
$sigBlocks = [];
preg_match_all('/```php\n(.*?)```/s', $readme, $m);
foreach ($m[1] as $block) {
    $lines = [];
    foreach (explode("\n", $block) as $line) {
        $code = preg_replace('#//.*$#', '', $line);
        if (str_contains($code, '->set') || str_contains($code, '::for')) {
            $lines[] = $code;
        }
    }
    if ($lines !== []) {
        $sigBlocks[] = implode("\n", $lines);
    }
}
// Expected count is 2 where both query classes document the setter:
// ZVecVectorQuery and ZVecGroupByVectorQuery (#199) — exactly once each.
$api = [
    'ZVecIndexParams::forDiskAnn' => 1,
    'ZVecIndexParams::forFts' => 1,
    'setDiskAnnParams' => 2,
    'setFts' => 1,
    'setHnswPrefetch' => 2,
    'setIncludeDocId' => 1,
];
foreach ($api as $name => $expected) {
    $n = 0;
    foreach ($sigBlocks as $b) {
        $n += substr_count($b, $name);
    }
    echo pad($name, 29) . " $n\n";
    if ($n !== $expected) {
        $failures++;
    }
}

// 3. MIGRATION.md carries a v0.5.x -> v0.6.0 section that states BC status
$mig = file_get_contents("$root/MIGRATION.md");
echo "migration section: " . (str_contains($mig, 'v0.5.x → v0.6.0') ? "present" : "MISSING") . "\n";
if (!str_contains($mig, 'v0.5.x → v0.6.0')) {
    $failures++;
}
echo "states BC: " . (str_contains($mig, 'backward') ? "yes" : "NO") . "\n";
if (!str_contains($mig, 'backward')) {
    $failures++;
}

// 3b. MIGRATION.md carries a v0.6.0 -> v0.7.0 section that states the new API
// is additive, so a reader can tell whether their code breaks.
echo "v0.7.0 section: " . (str_contains($mig, 'Migration Guide: v0.6.0 → v0.7.0') ? "present" : "MISSING") . "\n";
if (!str_contains($mig, 'Migration Guide: v0.6.0 → v0.7.0')) {
    $failures++;
}
echo "v0.7.0 states additive: " . (str_contains($mig, 'additive') ? "yes" : "NO") . "\n";
if (!str_contains($mig, 'additive')) {
    $failures++;
}
// Each new public API added in v0.7.0 must appear in the migration guide, so
// the guide does not silently fall behind the README.
foreach ([
    'forIvfRabitq',
    'setIvfRabitqParams',
    'twoPassBuild',
    'setVamanaPrefetch',
    'jiebaDictDir',
    'ftsBruteForceByKeysRatio',
    'getIoBackendType',
    'indexParams',
] as $api) {
    $found = str_contains($mig, $api);
    echo str_pad($api, 26) . ' ' . ($found ? 'documented' : 'MISSING FROM MIGRATION') . "\n";
    if (!$found) {
        $failures++;
    }
}

// 4. The zvec SDK version pin is v0.7.0 everywhere it is declared.
foreach (['build_zvec.sh', 'fetch_zvec_sdk.sh', 'src/Installer.php'] as $f) {
    $c = file_get_contents("$root/$f");
    $ok = str_contains($c, 'v0.7.0');
    echo pad($f, 22) . ' ' . ($ok ? 'v0.7.0' : 'WRONG') . "\n";
    if (!$ok) {
        $failures++;
    }
}

// 5. Index type table lists every INDEX_TYPE_ constant the class defines.
$zvec = file_get_contents("$root/src/ZVec.php");
preg_match_all('/const (INDEX_TYPE_[A-Z_]+) = (\d+);/', $zvec, $consts, PREG_SET_ORDER);
foreach ($consts as [, $name, $value]) {
    $inTable = str_contains($readme, "`$name`");
    echo pad($name, 25) . " =$value " . ($inTable ? 'documented' : 'MISSING FROM README') . "\n";
    if (!$inTable) {
        $failures++;
    }
}

// 6. FFI bridge docs (#67): pin the corrected contract sentences, not
//    bare keywords. Each fragment is a specific claim that must stay
//    present verbatim; negating or rewording it must fail here.
$ffiHeader = file_get_contents("$root/ffi/zvec_ffi.h");
$ffiPhpHeader = file_get_contents("$root/ffi/zvec_ffi_php.h");
$ffiCc = file_get_contents("$root/ffi/zvec_ffi.cc");
$bridgeDoc = is_readable("$root/docs/ffi-bridge.md") ? file_get_contents("$root/docs/ffi-bridge.md") : '';
foreach ([
    ['int4 int8 sharing clause', str_contains($ffiHeader, 'zvec_doc_get_vector_int4 shares g_vector_int8_buf with')],
    ['int4 int8 sharing clause 2', str_contains($ffiHeader, 'g_vector_int8_buf buffer, and zvec_doc_get_string shares')],
    ['string sharing clause', str_contains($ffiHeader, 'g_string_buf with the zvec_doc_get_array_string() scratch buffer')],
    ['sparse fp16 clause', str_contains($ffiHeader, 'values out-pointer uses one non-rotating thread-local buffer')],
    ['holder stats name clause', str_contains($ffiHeader, 'zvec_collection_stats_get_index_name() stays valid until')],
    ['holder field-schema clause', str_contains($ffiHeader, 'stays valid until zvec_field_schema_free()')],
    ['recipe cp step', str_contains($ffiPhpHeader, 'cp ffi/zvec_ffi.h ffi/zvec_ffi_php.h')],
    ['recipe ifdef step', str_contains($ffiPhpHeader, 'remove the #ifdef __cplusplus guard')],
    ['recipe extern step', str_contains($ffiPhpHeader, 'remove the extern "C" wrapper')],
    ['recipe comments step', str_contains($ffiPhpHeader, 'remove all comments')],
    ['bridge exception clause', str_contains($bridgeDoc, 'Plain C++ exceptions are NOT contained by the bridge')],
    ['cc registry mutex clause', str_contains($ffiCc, 'Protected by g_collections_mutex')],
] as [$label, $ok]) {
    $found = $ok ? 'documented' : 'MISSING';
    echo pad($label, 36) . " $found\n";
    if (!$ok) {
        $failures++;
    }
}

// Declaration-set sync (#67): both headers must declare the same set
// of zvec_* functions (order-independent, comments stripped).
function declaredFunctions(string $path): array
{
    $code = file_get_contents($path);
    $code = preg_replace('/\/\*.*?\*\//s', '', $code);
    $code = preg_replace('/\/\/.*$/m', '', $code);
    preg_match_all('/\b(zvec_[a-z0-9_]+)\s*\(/', $code, $matches);
    $names = array_values(array_unique($matches[1]));
    sort($names);

    return $names;
}

$syncOk = declaredFunctions("$root/ffi/zvec_ffi.h") === declaredFunctions("$root/ffi/zvec_ffi_php.h");
echo pad('header declaration sync', 36) . ' ' . ($syncOk ? 'equal' : 'DIFFER') . "\n";
if (!$syncOk) {
    $failures++;
}

echo $failures === 0 ? "PASS\n" : "FAIL ($failures)\n";
?>
--EXPECT--
linked versions checked: 29
compare link without a section: none
linked sections in descending order: yes
unreleased link: points at v0.6.0
newest section link spans: v0.5.0...v0.6.0
conflict markers: none
ZVecIndexParams::forDiskAnn   1
ZVecIndexParams::forFts       1
setDiskAnnParams              2
setFts                        1
setHnswPrefetch               2
setIncludeDocId               1
migration section: present
states BC: yes
v0.7.0 section: present
v0.7.0 states additive: yes
forIvfRabitq               documented
setIvfRabitqParams         documented
twoPassBuild               documented
setVamanaPrefetch          documented
jiebaDictDir               documented
ftsBruteForceByKeysRatio   documented
getIoBackendType           documented
indexParams                documented
build_zvec.sh          v0.7.0
fetch_zvec_sdk.sh      v0.7.0
src/Installer.php      v0.7.0
INDEX_TYPE_HNSW           =1 documented
INDEX_TYPE_IVF            =2 documented
INDEX_TYPE_FLAT           =3 documented
INDEX_TYPE_HNSW_RABITQ    =4 documented
INDEX_TYPE_IVF_RABITQ     =7 documented
INDEX_TYPE_VAMANA         =5 documented
INDEX_TYPE_DISKANN        =6 documented
INDEX_TYPE_INVERT         =10 documented
INDEX_TYPE_FTS            =11 documented
int4 int8 sharing clause             documented
int4 int8 sharing clause 2           documented
string sharing clause                documented
sparse fp16 clause                   documented
holder stats name clause             documented
holder field-schema clause           documented
recipe cp step                       documented
recipe ifdef step                    documented
recipe extern step                   documented
recipe comments step                 documented
bridge exception clause              documented
cc registry mutex clause             documented
header declaration sync              equal
PASS
