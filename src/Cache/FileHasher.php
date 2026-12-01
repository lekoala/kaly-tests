<?php

declare(strict_types=1);

namespace Kaly\Tests\Cache;

use function clearstatcache;
use function file_get_contents;
use function hash;
use function is_file;
use function realpath;
use function restore_error_handler;
use function set_error_handler;
use function str_replace;
use function strlen;

/** @internal */
final class FileHasher
{
    public function hashFile(string $path): ?string
    {
        $real = realpath($path);
        $normalized = $this->normalizePath($real === false ? $path : $real);
        clearstatcache(true, $normalized);

        if (!is_file($normalized)) {
            return null;
        }

        set_error_handler(static fn (): bool => true);

        try {
            $contents = file_get_contents($normalized);
        } finally {
            restore_error_handler();
        }

        if ($contents === false) {
            return null;
        }

        return hash('sha256', $normalized . "\0" . strlen($contents) . "\0" . $contents);
    }

    public function normalizePath(string $path): string
    {
        return str_replace('\\', '/', $path);
    }
}
