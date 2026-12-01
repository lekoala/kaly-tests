<?php

declare(strict_types=1);

namespace Kaly\Tests\Cache;

use Throwable;

use function bin2hex;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function gmdate;
use function is_array;
use function is_dir;
use function is_file;
use function json_decode;
use function json_encode;
use function mkdir;
use function random_bytes;
use function rename;
use function restore_error_handler;
use function set_error_handler;
use function substr;
use function unlink;

use const JSON_THROW_ON_ERROR;

/**
 * Local immutable success entries.
 *
 * Entries are content-addressed by cache key and written through a temporary
 * file plus rename. A missing, unreadable or malformed entry is a cache miss;
 * the cache must never make a test run fail.
 *
 * @internal
 */
final class SuccessCacheStore
{
    public const int SCHEMA_VERSION = 1;

    public function __construct(private readonly string $directory) {}

    public function read(string $key, string $caseId): CacheLookup
    {
        $path = $this->pathFor($key);

        if (!is_file($path)) {
            return new CacheLookup(null);
        }

        set_error_handler(static fn (): bool => true);

        try {
            $contents = file_get_contents($path);
        } finally {
            restore_error_handler();
        }

        if ($contents === false) {
            return new CacheLookup(null, true);
        }

        try {
            $payload = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return new CacheLookup(null, true);
        }

        if (!is_array($payload)
            || ($payload['version'] ?? null) !== self::SCHEMA_VERSION
            || ($payload['key'] ?? null) !== $key
            || ($payload['caseId'] ?? null) !== $caseId
        ) {
            return new CacheLookup(null, true);
        }

        $success = $payload['success'] ?? null;

        if (!is_array($success)) {
            return new CacheLookup(null, true);
        }

        $cached = CachedSuccess::fromArray($success);

        return new CacheLookup($cached, $cached === null);
    }

    public function write(string $key, string $caseId, CachedSuccess $success): bool
    {
        $path = $this->pathFor($key);
        $directory = dirname($path);

        set_error_handler(static fn (): bool => true);

        try {
            if (!is_dir($directory) && !mkdir($directory, 0o777, true) && !is_dir($directory)) {
                return false;
            }

            $temporary = $directory . '/tmp-' . bin2hex(random_bytes(6));
            $payload = [
                'version' => self::SCHEMA_VERSION,
                'key' => $key,
                'caseId' => $caseId,
                'createdAt' => gmdate('c'),
                'success' => $success->toArray(),
            ];
            $contents = json_encode($payload, JSON_THROW_ON_ERROR);

            if (file_put_contents($temporary, $contents) === false) {
                return false;
            }

            if (!rename($temporary, $path)) {
                if (is_file($temporary)) {
                    unlink($temporary);
                }

                // A concurrent writer may have installed an equivalent entry.
                return is_file($path);
            }

            return true;
        } catch (Throwable) {
            return false;
        } finally {
            restore_error_handler();
        }
    }

    private function pathFor(string $key): string
    {
        return $this->directory . '/' . substr($key, 0, 2) . '/' . $key . '.json';
    }
}
