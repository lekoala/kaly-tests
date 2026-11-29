<?php

declare(strict_types=1);

namespace Kaly\Tests\Examples;

use RuntimeException;

use function bin2hex;
use function is_dir;
use function is_file;
use function mkdir;
use function random_bytes;
use function rmdir;
use function scandir;
use function sys_get_temp_dir;
use function unlink;

final class TempDirectory
{
    public readonly string $path;

    public function __construct()
    {
        $this->path = sys_get_temp_dir() . '/kaly-tests-' . bin2hex(random_bytes(6));

        if (!mkdir($this->path, 0o777, true) && !is_dir($this->path)) {
            throw new RuntimeException('Cannot create temporary directory: ' . $this->path);
        }
    }

    public function file(string $name): string
    {
        return $this->path . '/' . $name;
    }

    public function exists(): bool
    {
        return is_dir($this->path);
    }

    public function remove(): void
    {
        if (!is_dir($this->path)) {
            return;
        }

        foreach (scandir($this->path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $child = $this->path . '/' . $entry;

            if (is_file($child)) {
                unlink($child);
            }
        }

        rmdir($this->path);
    }
}
