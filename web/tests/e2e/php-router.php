<?php

declare(strict_types=1);

$publicDirectory = dirname(__DIR__, 2) . '/public';
$path = rawurldecode(
    (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH)
);
$candidate = realpath($publicDirectory . $path);

if (
    $path !== '/'
    && $candidate !== false
    && str_starts_with($candidate, realpath($publicDirectory))
    && is_file($candidate)
) {
    return false;
}

require $publicDirectory . '/index.php';
