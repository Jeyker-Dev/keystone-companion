<?php

declare(strict_types=1);

$markerFile = null;
$logFile = null;
$envFile = null;
$pidFile = null;
$exitCode = 0;
$outputBytes = 0;
$headMarker = '';
$tailMarker = '';
$sleepSeconds = 0;

foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--marker=')) {
        $markerFile = substr($arg, strlen('--marker='));
    } elseif (str_starts_with($arg, '--log=')) {
        $logFile = substr($arg, strlen('--log='));
    } elseif (str_starts_with($arg, '--env-file=')) {
        $envFile = substr($arg, strlen('--env-file='));
    } elseif (str_starts_with($arg, '--pid-file=')) {
        $pidFile = substr($arg, strlen('--pid-file='));
    } elseif (str_starts_with($arg, '--exit=')) {
        $exitCode = (int) substr($arg, strlen('--exit='));
    } elseif (str_starts_with($arg, '--output-bytes=')) {
        $outputBytes = (int) substr($arg, strlen('--output-bytes='));
    } elseif (str_starts_with($arg, '--head-marker=')) {
        $headMarker = substr($arg, strlen('--head-marker='));
    } elseif (str_starts_with($arg, '--tail-marker=')) {
        $tailMarker = substr($arg, strlen('--tail-marker='));
    } elseif (str_starts_with($arg, '--sleep=')) {
        $sleepSeconds = (int) substr($arg, strlen('--sleep='));
    }
}

if ($pidFile !== null && $pidFile !== '') {
    file_put_contents($pidFile, (string) getmypid());
}

if ($envFile !== null && $envFile !== '') {
    file_put_contents(
        $envFile,
        json_encode(getenv(), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
    );
}

$record = [
    'event' => 'setup',
    'pid' => getmypid(),
    'cwd' => getcwd(),
    'argv' => array_slice($argv, 1),
];

if ($markerFile !== null && $markerFile !== '') {
    file_put_contents(
        $markerFile,
        json_encode($record, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
    );
}

if ($logFile !== null && $logFile !== '') {
    file_put_contents(
        $logFile,
        json_encode($record, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n",
        FILE_APPEND | LOCK_EX,
    );
}

if ($headMarker !== '' || $outputBytes > 0 || $tailMarker !== '') {
    $fillerLength = max(0, $outputBytes - strlen($headMarker) - strlen($tailMarker));
    fwrite(STDOUT, $headMarker.str_repeat('x', $fillerLength));
    fwrite(STDERR, $tailMarker);
    fflush(STDOUT);
    fflush(STDERR);
}

if ($sleepSeconds > 0) {
    sleep($sleepSeconds);
}

exit($exitCode);
