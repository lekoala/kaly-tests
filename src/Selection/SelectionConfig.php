<?php

declare(strict_types=1);

namespace Kaly\Tests\Selection;

use Kaly\Tests\Definition\TestSource;

use function array_keys;
use function array_values;
use function preg_match;
use function str_contains;
use function str_starts_with;
use function strcasecmp;
use function trim;

final class SelectionConfig
{
    /** @var list<string> */
    private array $testDirectories = [];

    /** @var list<array{source: string, target: string}> */
    private array $maps = [];

    /** @var list<string> */
    private array $invalidationPaths = [];

    /** @var array<array-key, list<string>> */
    private array $moduleDependencies = [];

    private string $moduleRoot = 'src';

    public static function create(): self
    {
        return new self();
    }

    public function tests(string ...$directories): self
    {
        foreach ($directories as $directory) {
            $directory = $this->normalize($directory);

            if ($directory === '') {
                throw new SelectionError('A test directory path cannot be empty.');
            }

            $this->testDirectories[] = $directory;
        }

        return $this;
    }

    /**
     * A change under a source selects tests under a target.
     *
     * Both sides are a path, not necessarily a directory: `src/Store` and
     * `tests/Booking` are directory prefixes, while `src/TaskRegistry.php` and
     * `tests/registry.test.php` are exact files. Matching respects the path
     * boundary, so a prefix never matches a sibling with a longer name.
     */
    public function map(string $source, string $target): self
    {
        $source = $this->normalize($source);
        $target = $this->normalize($target);

        if ($source === '' || $target === '') {
            throw new SelectionError('A selection map requires both a source and a target path.');
        }

        $this->maps[] = [
            'source' => $source,
            'target' => $target,
        ];

        return $this;
    }

    public function invalidateOn(string ...$paths): self
    {
        foreach ($paths as $path) {
            $path = $this->normalize($path);

            if ($path === '') {
                throw new SelectionError('An invalidation path cannot be empty.');
            }

            $this->invalidationPaths[] = $path;
        }

        return $this;
    }

    /**
     * Sets the conventional application module root. The default remains
     * `src`, so `src/<Module>/` keeps its current meaning.
     */
    public function moduleRoot(string $root): self
    {
        $root = $this->normalize($root);

        if ($root === '') {
            throw new SelectionError('The module root cannot be empty.');
        }

        $this->moduleRoot = $root;

        return $this;
    }

    public function module(string $module, string ...$dependsOn): self
    {
        $module = $this->moduleName($module, 'A module name');
        $storageKey = $module;

        foreach (array_keys($this->moduleDependencies) as $existingKey) {
            $existingModule = (string) $existingKey;

            if ($this->sameModuleName($existingModule, $module)) {
                $storageKey = $existingModule;
                break;
            }
        }

        $dependencies = $this->moduleDependencies[$storageKey] ?? [];

        foreach ($dependsOn as $dependency) {
            $dependency = $this->moduleName($dependency, 'A module dependency name');

            if ($this->sameModuleName($module, $dependency)) {
                throw new SelectionError('A module cannot depend on itself: ' . $module);
            }

            foreach ($dependencies as $existing) {
                if ($this->sameModuleName($existing, $dependency)) {
                    continue 2;
                }
            }

            $dependencies[] = $dependency;
        }

        $this->moduleDependencies[$storageKey] = $dependencies;

        return $this;
    }

    /**
     * @internal
     * @return list<string>
     */
    public function testDirectories(): array
    {
        return $this->testDirectories === [] ? ['tests'] : array_values($this->testDirectories);
    }

    /**
     * Directories declared by the file, without the implicit `tests` default.
     *
     * @internal
     * @return list<string>
     */
    public function declaredTestDirectories(): array
    {
        return array_values($this->testDirectories);
    }

    /**
     * @internal
     * @return list<array{source: string, target: string}>
     */
    public function maps(): array
    {
        return $this->maps;
    }

    /**
     * @internal
     * @return list<string>
     */
    public function invalidationPaths(): array
    {
        return $this->invalidationPaths;
    }

    /** @internal */
    public function moduleRootPath(): string
    {
        return $this->moduleRoot;
    }

    /**
     * @internal
     * @return array<array-key, list<string>>
     */
    public function moduleDependencies(): array
    {
        return $this->moduleDependencies;
    }

    private function moduleName(string $module, string $label): string
    {
        if ($module === '' || trim($module) !== $module) {
            throw new SelectionError($label . ' cannot be empty or padded with whitespace.');
        }

        if ($module === '.' || $module === '..' || str_contains($module, '/') || str_contains($module, '\\')) {
            throw new SelectionError($label . ' must be one workspace path segment: ' . $module);
        }

        return $module;
    }

    private function sameModuleName(string $left, string $right): bool
    {
        return PHP_OS_FAMILY === 'Windows' ? strcasecmp($left, $right) === 0 : $left === $right;
    }

    private function normalize(string $path): string
    {
        $canonical = TestSource::canonicalPath($path);

        if ($canonical === '' && trim($path) !== '') {
            return '.';
        }

        if (
            str_starts_with($canonical, '/')
            || preg_match('/^[A-Za-z]:/', $canonical) === 1
            || $canonical === '..'
            || str_starts_with($canonical, '../')
        ) {
            throw new SelectionError('Selection paths must stay inside the workspace: ' . $path);
        }

        return $canonical;
    }
}
