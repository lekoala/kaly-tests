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
        $root = TestSource::canonicalPath(str_replace('\\', '/', $root));
        $linkPath = str_replace('\\', '/', $linkPath);
        $target = str_replace('\\', '/', $target);
        $absolute = self::normalizePathSyntax(preg_match('#^(?:[A-Za-z]:[\\\\/]|[\\\\/])#', $target) === 1
            ? $target
            : dirname($linkPath) . '/' . $target);
        $resolvedRoot = realpath($root);
        $physicalRoot = is_string($resolvedRoot) ? str_replace('\\', '/', $resolvedRoot) : $root;

        return !self::controlledTargetPath($absolute, $root, $physicalRoot, $inventory);
    }

    /**
     * Validates a filesystem path without lexically erasing symlinked parent
     * components before `..` segments.
     *
     * @param array<string, bool> $inventory
     */
    private static function controlledTargetPath(string $path, string $root, string $physicalRoot, array $inventory): bool
    {
        $path = str_replace('\\', '/', $path);
        $seen = [];

        if (!is_string(realpath($path))) {
            return false;
        }

        while (true) {
            $relative = self::workspaceRelativePath($path, $root);

            if ($relative === null) {
                return false;
            }

            $segments = explode('/', $relative);
            $current = $root;
            $rewritten = false;

            foreach ($segments as $index => $segment) {
                if ($segment === '' || $segment === '.') {
                    continue;
                }

                $current .= '/' . $segment;

                if (!is_link($current)) {
                    continue;
                }

                // No earlier component in this rewritten path is a symlink, so
                // lexical normalization is safe for the link's own identity.
                $canonicalCurrent = TestSource::canonicalPath($current);
                $linkRelative = self::workspaceRelativePath($canonicalCurrent, $root);
                $rest = array_slice($segments, $index + 1);
                $restKey = implode('/', $rest);
                $seenKey = $canonicalCurrent . "\0" . $restKey;
                $seenKey = PHP_OS_FAMILY === 'Windows' ? strtolower($seenKey) : $seenKey;

                if ($linkRelative === null || $linkRelative === '' || !isset($inventory[$linkRelative]) || isset($seen[$seenKey])) {
                    return false;
                }

                $seen[$seenKey] = true;
                $next = readlink($current);

                if (!is_string($next)) {
                    return false;
                }

                $next = str_replace('\\', '/', $next);
                $nextPath = preg_match('#^(?:[A-Za-z]:[\\\\/]|[\\\\/])#', $next) === 1
                    ? $next
                    : dirname($canonicalCurrent) . '/' . $next;
                $path = self::normalizePathSyntax($nextPath . ($rest === [] ? '' : '/' . $restKey));
                $rewritten = true;
                break;
            }

            if ($rewritten) {
                continue;
            }

            $resolved = realpath($path);

            if (!is_string($resolved)) {
                return false;
            }

            $resolved = str_replace('\\', '/', $resolved);
            $resolvedRelative = self::workspaceRelativePath($resolved, $physicalRoot);

            if ($resolvedRelative === null) {
                return false;
            }

            if (is_dir($resolved)) {
                return true;
            }

            return is_file($resolved) && isset($inventory[$resolvedRelative]);
        }
    }

    /**
     * Removes only syntax-preserving `.` and duplicate slash segments. Parent
     * segments are intentionally left for filesystem-order resolution.
     */
    private static function normalizePathSyntax(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $prefix = '';
        $rest = $path;

        if (preg_match('/^[A-Za-z]:\//', $path) === 1) {
            $prefix = substr($path, 0, 3);
            $rest = substr($path, 3);
        } elseif (str_starts_with($path, '//')) {
            $prefix = '//';
            $rest = substr($path, 2);
        } elseif (str_starts_with($path, '/')) {
            $prefix = '/';
            $rest = substr($path, 1);
        }

        $segments = [];

        foreach (explode('/', $rest) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            $segments[] = $segment;
        }

        return $prefix . implode('/', $segments);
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
