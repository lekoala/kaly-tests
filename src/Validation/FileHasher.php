<?php

declare(strict_types=1);

namespace Kaly\Tests\Validation;

use function clearstatcache;
use function fclose;
use function filesize;
use function fopen;
use function hash;
use function hash_final;
use function hash_init;
use function hash_update;
use function hash_update_stream;
use function is_file;
use function realpath;
use function restore_error_handler;
use function set_error_handler;
use function str_replace;
use function strlen;

/** @internal */
final class FileHasher
{
    public function hashFile(string $path, ?string $identity = null): ?string
    {
        $real = realpath($path);
        $normalized = $this->normalizePath($real === false ? $path : $real);
        $contentsHash = $this->hashContents($normalized);

        if ($contentsHash === null) {
            return null;
        }

        $identity ??= $normalized;

        return hash('sha256', 'file:' . strlen($identity) . ':' . $identity . ';' . $contentsHash);
    }

    public function hashContents(string $path): ?string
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
                hash_update($context, 'contents:' . $size . ':');
                $bytes = hash_update_stream($context, $handle);

                if ($bytes !== $size) {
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

    public function hashWithIdentity(string $contentsHash, string $identity): string
    {
        return hash('sha256', 'file:' . strlen($identity) . ':' . $identity . ';' . $contentsHash);
    }

    public function normalizePath(string $path): string
    {
        return str_replace('\\', '/', $path);
    }
}
