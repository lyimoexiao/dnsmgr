<?php

/**
 * 运行 tests 目录下所有 *-test.php。
 *
 * 每个测试在独立 PHP 进程中执行，避免测试之间共享函数、常量和全局状态。
 * 新增回归测试只需按 *-test.php 命名，不需要修改 CI。
 */

$files = glob(__DIR__ . '/*-test.php') ?: [];
sort($files);

if (!$files) {
    fwrite(STDERR, "No test files found\n");
    exit(1);
}

$failed = [];
foreach ($files as $file) {
    echo "\n== " . basename($file) . "\n";
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file);
    passthru($command, $code);
    if ($code !== 0) {
        $failed[] = basename($file);
    }
}

echo "\n";
if ($failed) {
    fwrite(STDERR, count($failed) . " test file(s) failed: " . implode(', ', $failed) . "\n");
    exit(1);
}

echo count($files) . " test file(s) passed\n";
