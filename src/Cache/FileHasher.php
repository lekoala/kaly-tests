<?php

declare(strict_types=1);

namespace Kaly\Tests\Cache;

use function clearstatcache;
use function fclose;
use function filesize;
use function fopen;
use function hash_final;
use function hash_init;
use function hash_update;
use function hash_update_stream;
use function is_file;
use function realpath;
use function restore_error_handler;
use function set_error_handler;
use function str_replace;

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
            $size = filesize($normalized);

            if ($size === false) {
                return null;
            }

            $handle = fopen($normalized, 'rb');

            if ($handle === false) {
                return null;
            }

            try {
                $context = hash_init('sha256');
                hash_update($context, $normalized . "\0" . $size . "\0");
                $bytes = hash_update_stream($context, $handle);

                if ($bytes === false) {
                    return null;
                }

                return hash_final($context);
            } finally {
                fclose($handle);
            }
        } finally {
            restore_error_handler();
        }
    }

    public function normalizePath(string $path): string
    {
        return str_replace('\\', '/', $path);
    }
}
