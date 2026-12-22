<?php

namespace Illuminate\Foundation;

/**
 * Windows PHP can return a false negative for the writable-ACL preflight in
 * sandbox-created directories. Restrict the fallback to THIS app's bootstrap
 * cache and verify a real exclusive write. No ACL changes, no vendor patches,
 * no fallback for any other directory. Unix keeps the native PHP check.
 */
function is_writable(string $path): bool
{
    if (\is_writable($path)) {
        return true;
    }
    $cache = \realpath(__DIR__.'/cache');
    $resolved = \realpath($path);
    if (PHP_OS_FAMILY !== 'Windows' || $cache === false || $resolved === false || $resolved !== $cache) {
        return false;
    }
    $probe = $path.'/.write-check-'.\bin2hex(\random_bytes(12)).'.tmp';
    $handle = @\fopen($probe, 'x+b');
    if ($handle === false) {
        return false;
    }
    $success = \fwrite($handle, 'write-check') === 11;
    \fclose($handle);
    @\unlink($probe);

    return $success;
}
