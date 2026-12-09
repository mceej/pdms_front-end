<?php

/**
 * Checks whether the Firebase database can be reached. It only reads.
 *
 * Run it from the project root:  php scripts/check-database.php
 */

const ATTEMPTS = 10;

$config = require __DIR__ . '/../config.php';

$addresses = [
    'Internet' => 'https://www.google.com',
    'Database' => $config['firebase']['databaseUrl'] . '/.json?shallow=true',
];

/**
 * Return the HTTP status, or 0 when nothing answered.
 */
function statusOf(string $address): int
{
    $handle = curl_init($address);

    curl_setopt($handle, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($handle, CURLOPT_TIMEOUT, 5);
    curl_exec($handle);

    return (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
}

/**
 * Say in words what a status means.
 */
function meaningOf(int $status): string
{
    return match ($status) {
        0 => 'no answer: network problem',
        200 => 'working',
        401 => 'working: the database exists and is locked to strangers',
        404 => 'not found: the database is missing or the URL is wrong',
        423 => 'the database is disabled',
        default => 'unexpected answer',
    };
}

foreach ($addresses as $name => $address) {
    $statuses = [];

    for ($attempt = 1; $attempt <= ATTEMPTS; $attempt++) {
        $statuses[] = statusOf($address);
    }

    echo $name . PHP_EOL;

    foreach (array_count_values($statuses) as $status => $times) {
        printf("  %d of %d: %d (%s)\n", $times, ATTEMPTS, $status, meaningOf($status));
    }
}
