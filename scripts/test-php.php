<?php
// Run standalone suites in separate processes so their WordPress doubles stay isolated.
foreach (glob(__DIR__ . '/../tests/*.php') as $suite) {
    passthru(escapeshellarg(PHP_BINARY) . ' -d error_reporting=32767 ' . escapeshellarg($suite), $status);
    if ($status !== 0) exit($status);
}
