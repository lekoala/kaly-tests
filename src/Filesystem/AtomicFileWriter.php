<?php

declare(strict_types=1);

namespace Kaly\Tests\Filesystem;

use RuntimeException;
use Throwable;

use function basename;
use function bin2hex;
use function chmod;
use function dirname;
use function fclose;
use function fflush;
use function fileperms;
use function fopen;
use function fwrite;
use function is_dir;
use function is_file;
use function is_resource;
use function mkdir;
use function random_bytes;
use function rename;
use function restore_error_handler;
use function set_error_handler;
use function str_ends_with;
use function strlen;
use function substr;
use function unlink;

use const PHP_OS_FAMILY;

/**
 * Shared complete-file replacement primitive.
 *
 * The temporary file is created exclusively in the destination directory,
 * flushed, then published by rename. Partial writes are removed on failure.
 *
 * @internal
 */
final class AtomicFileWriter
{
    public static function write(string $path, string $contents, string $label): void
    {
        if (str_ends_with($path, '/')) {
            throw new RuntimeException('Cannot write ' . $label . ' to a directory path: ' . $path);
        }

        if (is_dir($path)) {
            throw new RuntimeException('Cannot write ' . $label . ' to a directory: ' . $path);
        }

        $directory = dirname($path);

        if (!is_dir($directory) && !mkdir($directory, 0o777, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create the directory for ' . $label . ': ' . $directory);
        }

        $permissions = 0o600;
        $existingPermissions = is_file($path) ? fileperms($path) : false;

        if ($existingPermissions !== false) {
            $permissions = $existingPermissions & 0o777;
        }

        $temporary = $directory . '/.' . basename($path) . '.tmp-' . bin2hex(random_bytes(6));

        set_error_handler(static function (int $severity, string $message): bool {
            throw new RuntimeException($message);
        });

        try {
            $handle = fopen($temporary, 'xb');

            if (!is_resource($handle)) {
                throw new RuntimeException('Cannot create an exclusive temporary file for ' . $label . ': ' . $temporary);
            }

            if (PHP_OS_FAMILY !== 'Windows' && !chmod($temporary, $permissions)) {
                throw new RuntimeException('Cannot protect ' . $label . ' permissions: ' . $path);
            }

            try {
                $offset = 0;
                $length = strlen($contents);

                while ($offset < $length) {
                    $written = fwrite($handle, substr($contents, $offset));

                    if ($written === false || $written === 0) {
                        throw new RuntimeException('Cannot write ' . $label . ' completely: ' . $path);
                    }

                    $offset += $written;
                }

                if (!fflush($handle)) {
                    throw new RuntimeException('Cannot flush ' . $label . ': ' . $path);
                }
            } finally {
                fclose($handle);
            }

            if (!rename($temporary, $path)) {
                throw new RuntimeException('Cannot publish ' . $label . ': ' . $path);
            }
        } catch (Throwable $exception) {
            if (is_file($temporary)) {
                unlink($temporary);
            }

            throw $exception;
        } finally {
            restore_error_handler();
        }
    }
}
