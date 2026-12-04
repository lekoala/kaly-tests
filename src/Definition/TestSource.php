<?php

declare(strict_types=1);

namespace Kaly\Tests\Definition;

use ReflectionFunction;

use function array_pop;
use function count;
use function explode;
use function implode;
use function is_int;
use function is_string;
use function preg_match;
use function realpath;
use function rtrim;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;

use const PHP_OS_FAMILY;

/**
 * Source navigation metadata for a test definition.
 *
 * Locations are metadata only: they never participate in logical test
 * identity, selection identity, failure history or validation fingerprints.
 *
 * @internal
 */
final class TestSource
{
    private function __construct(
        public readonly ?string $declarationFile,
        public readonly ?int $declarationLine,
        public readonly ?string $callbackFile,
        public readonly ?int $callbackStartLine,
        public readonly ?int $callbackEndLine,
    ) {}

    public static function fromDefinition(TestDefinition $definition, ?string $root): self
    {
        $reflection = new ReflectionFunction($definition->callback());
        $callbackFile = $reflection->getFileName();
        $callbackStartLine = $reflection->getStartLine();
        $callbackEndLine = $reflection->getEndLine();

        return new self(
            self::relativizeFile($definition->declarationFile(), $root),
            $definition->declarationLine(),
            self::relativizeFile(is_string($callbackFile) ? $callbackFile : null, $root),
            is_int($callbackStartLine) ? $callbackStartLine : null,
            is_int($callbackEndLine) ? $callbackEndLine : null,
        );
    }

    /** @return array{file: ?string, line: ?int} */
    public function declaration(): array
    {
        return [
            'file' => $this->declarationFile,
            'line' => $this->declarationLine,
        ];
    }

    /** @return array{file: ?string, startLine: ?int, endLine: ?int} */
    public function callback(): array
    {
        return [
            'file' => $this->callbackFile,
            'startLine' => $this->callbackStartLine,
            'endLine' => $this->callbackEndLine,
        ];
    }

    /**
     * Uses project-relative paths for project files and keeps all other paths
     * explicit instead of manufacturing a portable location.
     */
    public static function relativizeFile(?string $file, ?string $root): ?string
    {
        if ($file === null || $file === '') {
            return null;
        }

        $file = str_replace('\\', '/', $file);

        if ($root === null || $root === '') {
            return $file;
        }

        $root = rtrim(str_replace('\\', '/', realpath($root) ?: $root), '/');
        $realFile = realpath($file);
        $candidate = str_replace('\\', '/', $realFile === false ? $file : $realFile);
        $samePath = PHP_OS_FAMILY === 'Windows'
            ? strtolower($candidate) === strtolower($root)
            : $candidate === $root;

        if ($samePath) {
            return '';
        }

        $prefix = PHP_OS_FAMILY === 'Windows' ? strtolower($root) . '/' : $root . '/';
        $path = PHP_OS_FAMILY === 'Windows' ? strtolower($candidate) : $candidate;

        if (str_starts_with($path, $prefix)) {
            return substr($candidate, strlen($root) + 1);
        }

        return $candidate;
    }

    /**
     * Lexically canonicalizes a path without requiring it to exist.
     */
    public static function canonicalPath(string $path): string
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

        /** @var list<string> $segments */
        $segments = [];

        foreach (explode('/', $rest) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                $lastIndex = count($segments) - 1;

                if ($lastIndex >= 0 && $segments[$lastIndex] !== '..') {
                    array_pop($segments);
                } elseif ($prefix === '') {
                    $segments[] = '..';
                }

                continue;
            }

            $segments[] = $segment;
        }

        return $prefix . implode('/', $segments);
    }
}
