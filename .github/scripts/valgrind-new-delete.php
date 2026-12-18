<?php
declare(strict_types=1);
require_once __DIR__ . '/../../src/ZVec.php';

ZVec::init(logType: ZVec::LOG_CONSOLE, logLevel: ZVec::LOG_ERROR);

$path = sys_get_temp_dir() . '/zvec_mm_' . uniqid();
try {
    $schema = new ZVecSchema('mm1');
    $schema->addInt64('id', nullable: false)
        ->addVectorFp32('v', dimension: 4, metricType: ZVecSchema::METRIC_IP);
    $collection = ZVec::create($path, $schema);
    $collection->insert((new ZVecDoc('a'))->setInt64('id', 1)->setVectorFp32('v', [1.0, 0, 0, 0]));
    $collection->flush();
    $collection->close();
} finally {
    exec('rm -rf ' . escapeshellarg($path));
}