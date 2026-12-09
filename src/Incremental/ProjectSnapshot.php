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
                $inventory[$relative] = true;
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

    /** @param array<string, bool> $inventory */
    private static function isExternalLinkTarget(string $root, string $linkPath, string $target, array $inventory): bool
    {
        $root = TestSource::canonicalPath($root);
        $rootForCompare = PHP_OS_FAMILY === 'Windows' ? strtolower($root) : $root;
        $resolvedRoot = realpath($root);
        $physicalRoot = is_string($resolvedRoot) ? TestSource::canonicalPath($resolvedRoot) : $root;
        $physicalRootForCompare = PHP_OS_FAMILY === 'Windows' ? strtolower($physicalRoot) : $physicalRoot;
        $absolute = preg_match('#^(?:[A-Za-z]:[\\\\/]|[\\\\/])#', $target) === 1
            ? $target
            : dirname($linkPath) . '/' . $target;
        $absolute = TestSource::canonicalPath($absolute);
        $seen = [];

        while (true) {
            $absoluteForCompare = PHP_OS_FAMILY === 'Windows' ? strtolower($absolute) : $absolute;

            if ($absoluteForCompare !== $rootForCompare && !str_starts_with($absoluteForCompare, $rootForCompare . '/')) {
                return true;
            }

            $resolvedTarget = realpath($absolute);

            if (is_string($resolvedTarget)) {
                $resolvedTarget = TestSource::canonicalPath($resolvedTarget);
                $resolvedForCompare = PHP_OS_FAMILY === 'Windows' ? strtolower($resolvedTarget) : $resolvedTarget;

                if ($resolvedForCompare !== $physicalRootForCompare && !str_starts_with($resolvedForCompare, $physicalRootForCompare . '/')) {
                    return true;
                }
            }

            $relative = str_starts_with($absolute, $root . '/') ? substr($absolute, strlen($root) + 1) : '';

            // A target chain may only traverse Git-owned files. An ignored or
            // otherwise unowned intermediate can change without changing the
            // outer link fingerprint. Directories are not Git files; their
            // owned children remain fingerprinted at their real paths.
            if ($relative !== '' && !isset($inventory[$relative]) && !is_dir($absolute)) {
                return true;
            }

            if (!is_link($absolute)) {
                return false;
            }

            if (isset($seen[$absolute])) {
                return true;
            }

            $seen[$absolute] = true;
            $next = readlink($absolute);

            if (!is_string($next)) {
                return true;
            }

            $absolute = preg_match('#^(?:[A-Za-z]:[\\\\/]|[\\\\/])#', $next) === 1
                ? $next
                : dirname($absolute) . '/' . $next;
            $absolute = TestSource::canonicalPath($absolute);
        }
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
