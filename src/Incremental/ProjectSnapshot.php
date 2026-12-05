<?php

declare(strict_types=1);

namespace Kaly\Tests\Incremental;

use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/** @internal */
final class ProjectSnapshot
{
    private const EXCLUDED = ['vendor', 'node_modules'];

    /**
     * @param list<string> $excludedRelativePaths
     * @return array<string, string>
     */
    public static function read(string $root, array $excludedRelativePaths = []): array
    {
        $snapshot = [];
        $root = rtrim(str_replace('\\', '/', $root), '/');
        $excluded = array_fill_keys($excludedRelativePaths, true);
        $iterator = new RecursiveIteratorIterator(
            new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS),
                static function ($file): bool {
                    if (!$file instanceof SplFileInfo || !$file->isDir()) {
                        return true;
                    }

                    $name = $file->getBasename();

                    // Hidden directories are local tooling state or nested worktree
                    // metadata, not validation inputs. Dependency directories are
                    // pruned before descent instead of being traversed and filtered.
                    return !str_starts_with($name, '.') && !in_array($name, self::EXCLUDED, true);
                },
            ),
        );

        foreach ($iterator as $file) {
            if (!$file instanceof SplFileInfo) {
                continue;
            }

            $path = str_replace('\\', '/', $file->getPathname());
            $relative = substr($path, strlen($root) + 1);
            $first = explode('/', $relative, 2)[0];

            if (in_array($first, self::EXCLUDED, true) || isset($excluded[$relative])) {
                continue;
            }

            if ($file->isLink()) {
                $target = readlink($path);
                if (is_string($target)) {
                    $snapshot[$relative] = 'link:' . hash('sha256', $target);
                }
            } elseif ($file->isFile()) {
                $digest = hash_file('sha256', $path);
                if (is_string($digest)) {
                    $snapshot[$relative] = 'file:' . $digest;
                }
            }
        }

        ksort($snapshot);

        return $snapshot;
    }

    /**
     * @param array<string, string> $before
     * @param array<string, string> $after
     * @return list<array{path: string, status: string}>
     */
    public static function diff(array $before, array $after): array
    {
        $changes = [];

        foreach ($after as $path => $digest) {
            if (!array_key_exists($path, $before)) {
                $changes[] = ['path' => $path, 'status' => 'added'];
            } elseif ($before[$path] !== $digest) {
                $changes[] = ['path' => $path, 'status' => 'modified'];
            }
        }

        foreach ($before as $path => $digest) {
            if (!array_key_exists($path, $after)) {
                $changes[] = ['path' => $path, 'status' => 'deleted'];
            }
        }

        return $changes;
    }
}
