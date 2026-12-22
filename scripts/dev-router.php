<?php

// PHP's built-in server uses this router for every request. Let it serve
// existing public assets directly; Laravel handles application/API routes.
$public = realpath(__DIR__.'/../public');
$requested = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$candidate = realpath($public.'/'.ltrim(rawurldecode($requested), '/'));

if ($candidate !== false && str_starts_with($candidate, $public.DIRECTORY_SEPARATOR) && is_file($candidate)
    && ! str_ends_with(strtolower($candidate), '.php')) {
    return false;
}

require $public.'/index.php';
