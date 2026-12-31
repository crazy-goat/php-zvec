--TEST--
FTS: the "code" token filter finds parts of identifiers (#373)
--SKIPIF--
<?php
if (extension_loaded('zvec')) die('skip Native zvec extension loaded (use FFI)');
if (!extension_loaded('ffi')) die('skip FFI extension not available');
?>
--FILE--
<?php
require_once __DIR__ . '/../src/ZVec.php';
ZVec::init(logType: ZVec::LOG_CONSOLE, logLevel: ZVec::LOG_FATAL);

$path = __DIR__ . '/../test_dbs/fts_code_' . uniqid();
try {
    $schema = new ZVecSchema('fts_code');
    $schema->addString('body', indexParams: ZVecIndexParams::forFts('standard', ['code', 'lowercase']))
        ->addString('plain', indexParams: ZVecIndexParams::forFts('standard', ['lowercase']))
        ->addVectorFp32('v', dimension: 2, metricType: ZVecSchema::METRIC_IP);
    $c = ZVec::create($path, $schema);
    foreach (['d1' => 'call getHTTP_response now', 'd2' => 'parseJsonBody', 'd3' => 'unrelated text'] as $pk => $text) {
        $c->insert((new ZVecDoc($pk))->setString('body', $text)->setString('plain', $text)->setVectorFp32('v', [1.0, 0.0]));
    }
    $c->flush();

    $search = function (string $field, string $query = '', string $match = '') use ($c): string {
        $q = (new ZVecVectorQuery($field, []))->setTopk(10)->setFts($field, $query, $match);
        $pks = array_map(static fn(ZVecDoc $d): string => $d->getPk(), $c->queryVector($q));
        return $pks === [] ? '(none)' : implode(',', $pks);
    };
    foreach (['http', 'response', 'getHTTP_response', 'json'] as $term) {
        echo "$term: ", $search('body', $term), "\n";
    }
    echo 'http without the filter: ', $search('plain', 'http'), "\n";
    echo 'match "http response": ', $search('body', match: 'http response'), "\n";
    try {
        $result = $search('body', '"http response"');
        echo "phrase: $result\n";
    } catch (ZVecException $e) {
        echo 'phrase: ', $e->getMessage(), "\n";
    }
    $c->close();
} finally {
    exec('rm -rf ' . escapeshellarg($path));
}
?>
--EXPECT--
http: d1
response: d1
getHTTP_response: d1
json: d2
http without the filter: (none)
match "http response": d1
phrase: Phrase queries are not supported on field 'body' with the 'code' token filter.
