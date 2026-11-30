<?php

declare(strict_types=1);

namespace Kaly\Tests\Execution\Parallel;

use RuntimeException;

use function clearstatcache;
use function explode;
use function fclose;
use function fflush;
use function filesize;
use function fopen;
use function fread;
use function fseek;
use function fwrite;
use function is_file;
use function json_encode;
use function rtrim;
use function strlen;
use function strrpos;
use function substr;

use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

/**
 * Append-only NDJSON channel backed by a single file.
 *
 * Each channel has exactly one writer and one reader. The reader tracks a byte
 * offset and only advances past complete newline-terminated records, avoiding
 * pipe buffer deadlocks and non-blocking pipe quirks on Windows.
 *
 * @internal
 */
final class NdjsonChannel
{
    /** @param array<string, mixed> $message */
    public static function append(string $path, array $message): void
    {
        $line = json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
        $handle = fopen($path, 'ab');

        if ($handle === false) {
            throw new RuntimeException('Cannot open IPC channel for writing: ' . $path);
        }

        try {
            $length = strlen($line);
            $written = 0;

            while ($written < $length) {
                $chunk = fwrite($handle, substr($line, $written));

                if ($chunk === false || $chunk === 0) {
                    throw new RuntimeException('Cannot write to IPC channel: ' . $path);
                }

                $written += $chunk;
            }

            if (!fflush($handle)) {
                throw new RuntimeException('Cannot flush IPC channel: ' . $path);
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Reads all complete lines appended after $offset and advances $offset.
     *
     * @return list<string>
     */
    public static function readLines(string $path, int &$offset): array
    {
        clearstatcache(true, $path);

        if (!is_file($path)) {
            return [];
        }

        $size = filesize($path);

        if ($size === false || $size <= $offset) {
            return [];
        }

        $handle = fopen($path, 'rb');

        if ($handle === false) {
            return [];
        }

        try {
            if (fseek($handle, $offset) !== 0) {
                return [];
            }

            $length = $size - $offset;

            if ($length <= 0) {
                return [];
            }

            $chunk = fread($handle, $length);
        } finally {
            fclose($handle);
        }

        if ($chunk === false || $chunk === '') {
            return [];
        }

        $lastNewline = strrpos($chunk, "\n");

        if ($lastNewline === false) {
            return [];
        }

        $offset += $lastNewline + 1;
        $complete = substr($chunk, 0, $lastNewline);
        $lines = [];

        foreach (explode("\n", $complete) as $line) {
            $trimmed = rtrim($line, "\r");

            if ($trimmed !== '') {
                $lines[] = $trimmed;
            }
        }

        return $lines;
    }
}
