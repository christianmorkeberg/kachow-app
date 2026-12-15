<?php

declare(strict_types=1);

/**
 * Runs every bin/*-test.php (or those whose name contains a filter) in its own PHP process and prints ONE line per file —
 * the file's own "N passed, M failed" summary — then the failing files' ✗ lines. Exit code 1 when any file fails.
 *
 *   php bin/run-tests.php                 # all
 *   php bin/run-tests.php routing work    # only files whose name contains "routing" or "work"
 */

$filters = array_slice($argv, 1);
$files   = glob(__DIR__ . '/*-test.php') ?: [];
sort($files);
if ($filters !== []) {
    $files = array_values(array_filter($files, static function (string $f) use ($filters): bool {
        foreach ($filters as $needle) {
            if (str_contains(basename($f), $needle)) {
                return true;
            }
        }

        return false;
    }));
}

$failed = [];
$t0     = microtime(true);
foreach ($files as $file) {
    $name = basename($file, '.php');
    $out  = [];
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' 2>&1', $out, $code);
    $last = '';
    for ($i = count($out) - 1; $i >= 0; $i--) {
        if (trim($out[$i]) !== '') {
            $last = trim($out[$i]);
            break;
        }
    }
    printf("%s %-36s %s\n", $code === 0 ? '✓' : '✗', $name, mb_substr($last, 0, 90));
    if ($code !== 0) {
        $failed[$name] = array_values(array_filter($out, static fn (string $l): bool => str_contains($l, '✗') || stripos($l, 'error') !== false));
    }
}

printf("\n%d files, %d failed (%.1fs)\n", count($files), count($failed), microtime(true) - $t0);
foreach ($failed as $name => $lines) {
    echo "\n{$name}:\n";
    foreach (array_slice($lines, 0, 8) as $l) {
        echo '  ' . trim(mb_substr($l, 0, 160)) . "\n";
    }
}
exit($failed === [] ? 0 : 1);
