<?php

declare(strict_types=1);

namespace Kaly\Tests\Incremental;

use Kaly\Tests\Definition\TestSource;
use Kaly\Tests\Selection\GitChanges;

/** @internal */
final class ProjectSnapshot
{
    /**
     * Reads the Git-owned workspace boundary and fingerprints working-tree contents.
     *
     * Git decides which tracked and non-ignored untracked files belong to the
     * project. Runner operational state is excluded regardless of Git tracking;
     * output artifacts passed by the caller are excluded by exact project path.
     *
     * @param list<string> $excludedRelativePaths
     * @return array<array-key, string>
     */
    public static function read(string $root, array $excludedRelativePaths = []): array
    {
        $snapshot = [];
        $root = rtrim(str_replace('\\', '/', $root), '/');
        $excluded = array_fill_keys($excludedRelativePaths, true);
        $seen = [];

        $files = (new GitChanges())->files($root);
        $inventory = [];

        foreach ($files as $relative) {
            if (!str_starts_with($relative, '.kaly-tests/') && !isset($excluded[$relative])) {
                $inventoryKey = PHP_OS_FAMILY === 'Windows' ? strtolower($relative) : $relative;
                $inventory[$inventoryKey] = true;
            }
        }

        foreach ($files as $relative) {
            // Git should not duplicate paths, but an untracked/cached overlap or
            // platform normalization collision must not make one shadow the other.
            if (isset($seen[$relative])) {
                continue;
            }
            $seen[$relative] = true;

            if (str_starts_with($relative, '.kaly-tests/') || isset($excluded[$relative])) {
                continue;
            }

            $path = $root . '/' . $relative;

            if (is_link($path)) {
                $target = readlink($path);
                if (is_string($target)) {
                    $kind = self::isExternalLinkTarget($root, $path, $target, $inventory) ? 'external-link' : 'link';
                    $snapshot['./' . $relative] = $kind . ':' . hash('sha256', $target);
                }
            } elseif (is_file($path)) {
                $digest = hash_file('sha256', $path);
                if (is_string($digest)) {
                    $snapshot['./' . $relative] = 'file:' . $digest;
                }
            } elseif (file_exists($path)) {
                $snapshot['./' . $relative] = 'other';
            }
            // Physically absent cached files are omitted so the snapshot diff
            // reports a real deletion instead of a modification to a marker.
        }

        ksort($snapshot);

        return $snapshot;
    }

    /**
     * @param array<array-key, string> $snapshot
     * @return list<string>
     */
    public static function externalLinks(array $snapshot): array
    {
        $links = [];

        foreach ($snapshot as $path => $digest) {
            if (is_string($digest) && str_starts_with($digest, 'external-link:')) {
                $path = (string) $path;
                $links[] = str_starts_with($path, './') ? substr($path, 2) : $path;
            }
        }

        sort($links);

        return $links;
    }

    /**
     * Incremental validation intentionally supports only direct symlinks to
     * snapshot-owned files. Anything more complex is an uncontrolled input:
     * reusable evidence is optional, while ambiguous filesystem state is not.
     *
     * @param array<string, bool> $inventory
     */
    private static function isExternalLinkTarget(string $root, string $linkPath, string $target, array $inventory): bool
    {
        $root = TestSource::canonicalPath(str_replace('\\', '/', $root));
        $linkPath = str_replace('\\', '/', $linkPath);
        $target = str_replace('\\', '/', $target);

        if (!self::simpleLinkTarget($target)) {
            return true;
        }

        $absolute = preg_match('#^(?:[A-Za-z]:[\\\\/]|[\\\\/])#', $target) === 1
            ? $target
            : dirname($linkPath) . '/' . $target;
        $relative = self::workspaceRelativePath($absolute, $root);

        if ($relative === null || $relative === '') {
            return true;
        }

        $resolved = realpath($absolute);

        if (!is_string($resolved) || is_dir($resolved) || !is_file($resolved)) {
            return true;
        }

        $resolved = str_replace('\\', '/', $resolved);
        $resolvedRoot = realpath($root);
        $physicalRoot = is_string($resolvedRoot) ? str_replace('\\', '/', $resolvedRoot) : $root;
        $resolvedRelative = self::workspaceRelativePath($resolved, $physicalRoot);

        if ($resolvedRelative === null) {
            return true;
        }

        $inventoryKey = PHP_OS_FAMILY === 'Windows' ? strtolower($resolvedRelative) : $resolvedRelative;

        if (!isset($inventory[$inventoryKey])) {
            return true;
        }

        // The target text is simple, so each lexical parent is also the
        // filesystem parent. Any additional link in that chain makes the input
        // mutable through state outside the snapshot and is refused.
        $current = $root;

        foreach (explode('/', $relative) as $segment) {
            if ($segment === '') {
                continue;
            }

            $current .= '/' . $segment;

            if (is_link($current)) {
                return true;
            }
        }

        return false;
    }

    private static function simpleLinkTarget(string $target): bool
    {
        if ($target === '') {
            return false;
        }

        foreach (explode('/', $target) as $segment) {
            if ($segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }

    private static function workspaceRelativePath(string $path, string $root): ?string
    {
        $pathForCompare = PHP_OS_FAMILY === 'Windows' ? strtolower($path) : $path;
        $rootForCompare = PHP_OS_FAMILY === 'Windows' ? strtolower($root) : $root;

        if ($pathForCompare === $rootForCompare) {
            return '';
        }

        if (!str_starts_with($pathForCompare, $rootForCompare . '/')) {
            return null;
        }

        return substr($path, strlen($root) + 1);
    }

    /**
     * @param array<array-key, string> $before
     * @param array<array-key, string> $after
     * @return list<array{path: string, status: string}>
     */
    public static function diff(array $before, array $after): array
    {
        $changes = [];

        foreach ($after as $key => $digest) {
            $key = (string) $key;
            $path = str_starts_with($key, './') ? substr($key, 2) : $key;

            if (!array_key_exists($key, $before)) {
                $changes[] = ['path' => $path, 'status' => 'added'];
            } elseif ($before[$key] !== $digest) {
                $changes[] = ['path' => $path, 'status' => 'modified'];
            }
        }

        foreach ($before as $key => $digest) {
            $key = (string) $key;
            $path = str_starts_with($key, './') ? substr($key, 2) : $key;

            if (!array_key_exists($key, $after)) {
                $changes[] = ['path' => $path, 'status' => 'deleted'];
            }
        }

        return $changes;
    }
}
