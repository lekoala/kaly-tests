<?php

declare(strict_types=1);

namespace Kaly\Tests\Selection;

use Kaly\Tests\Definition\TestFile;
use Kaly\Tests\Definition\TestSource;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

use function array_keys;
use function array_merge;
use function array_shift;
use function array_unique;
use function array_values;
use function explode;
use function implode;
use function in_array;
use function is_dir;
use function is_file;
use function preg_match;
use function rtrim;
use function scandir;
use function sort;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * Selects candidate test files from workspace changes before discovery.
 *
 * The selector scans file paths and, only for the ambiguous `*Test.php`
 * suffix outside the inventory, file tokens. It never requires a test file.
 * Unknown paths widen to a full run rather than being silently dropped.
 *
 * @internal
 */
final class ChangedSelector
{
    /** @var list<string> */
    private readonly array $conventions;

    /**
     * @param list<string>|null $testDirectories Inventory restriction. Null uses
     *        the directories declared by the selection configuration.
     */
    public function __construct(
        private readonly SelectionConfig $config,
        private readonly ?array $testDirectories = null,
    ) {
        $declared = $config->declaredTestDirectories();
        $this->conventions = $declared !== [] ? $declared : $config->testDirectories();
    }

    /**
     * @param list<Change> $changes
     */
    public function select(array $changes, string $root): Selection
    {
        $root = rtrim(str_replace('\\', '/', $root), '/');
        $this->assertDeclaredModulesExist($changes, $root);
        $testDirectories = $this->inventoryDirectories();
        $conventions = $this->conventions;
        /** @var list<string> $inventory */
        $inventory = $this->inventory($testDirectories, $root);

        if ($inventory === [] && !$this->hasTestDirectory($testDirectories, $root)) {
            throw new SelectionError('No test directory found for selection: ' . implode(', ', $testDirectories));
        }

        /** @var list<string> $invalidation */
        $invalidation = $this->invalidationPaths($conventions);
        $maps = $this->config->maps();
        $dependencies = $this->config->moduleDependencies();

        /** @var array<string, list<string>> $selected */
        $selected = [];
        /** @var list<string> $fullReasons */
        $fullReasons = [];
        /** @var list<string> $warnings */
        $warnings = [];
        /** @var list<string> $unclassified */
        $unclassified = [];

        $selectFile = static function (string $file, string $reason) use (&$selected): void {
            $selected[$file][] = $reason;
        };

        $selectPrefix = static function (string $prefix, string $reason) use ($inventory, &$selected): bool {
            $found = false;
            $base = rtrim($prefix, '/');
            foreach ($inventory as $file) {
                // A target is a directory prefix or an exact test file; `.`
                // is the explicit workspace-root prefix.
                if ($base !== '.' && $file !== $base && !str_starts_with($file, $base . '/')) {
                    continue;
                }

                $selected[$file][] = $reason;
                $found = true;
            }

            return $found;
        };

        $markFull = static function (string $reason) use (&$fullReasons): void {
            $fullReasons[] = $reason;
        };

        $isUnderTest = function (string $candidate) use ($testDirectories, $conventions): bool {
            return $this->isUnderTestDirectory($candidate, $testDirectories)
                || $this->isUnderTestDirectory($candidate, $conventions);
        };

        $selectNonTestImpact = function (string $path) use (
            $maps,
            $dependencies,
            $selectPrefix,
            $markFull,
            $isUnderTest,
            &$unclassified,
        ): void {
            $mapped = $this->selectMappedPath($path, $maps, $selectPrefix);

            if ($mapped['missing'] !== []) {
                $markFull('mapped target has no tests: ' . implode(', ', $mapped['missing']) . ' (' . $path . ')');
            }

            $selectedImpact = $mapped['selected'];

            // Documentation is inert unless an explicit map makes it relevant.
            // Module conventions do not reclassify documentation as behavioral
            // source; an explicit map or invalidation path remains the way to
            // declare that a Markdown asset participates in behavior.
            if (!$mapped['matched'] && $this->isDocumentation($path)) {
                return;
            }

            if (($module = $this->moduleOfSourcePath($path)) !== null) {
                $missingModuleTargets = [];

                foreach ($this->impactTargetsForModule($module, $maps, $path) as $entry) {
                    $found = $selectPrefix(
                        $entry['prefix'],
                        'module ' . $module . ' (' . $path . ')',
                    );
                    $selectedImpact = $found || $selectedImpact;

                    if (!$found && $entry['explicit']) {
                        $missingModuleTargets[] = $entry['prefix'];
                    }
                }

                if ($missingModuleTargets !== []) {
                    $markFull('mapped target has no tests: ' . implode(', ', array_unique($missingModuleTargets)));
                }

                $selectedConsumers = $this->selectConsumers($module, $dependencies, $maps, $selectPrefix, $markFull);
                $selectedImpact = $selectedConsumers || $selectedImpact;

                if (!$selectedImpact && $mapped['missing'] === []) {
                    $markFull('source module has no tests or consumers: ' . $module);
                    $unclassified[] = $path;
                }

                return;
            }

            // A support file has no declared impact boundary. Any non-test
            // change below the test inventory therefore remains conservatively
            // global unless an explicit map already gave it a narrower impact.
            // This fallback runs after module classification: when the test
            // inventory is the workspace root, module source still contributes
            // its conventional and dependency impact in addition to any map.
            if ($isUnderTest($path)) {
                if (!$mapped['matched']) {
                    $markFull('test support file changed: ' . $path);
                }

                return;
            }

            if ($selectedImpact || $mapped['missing'] !== []) {
                return;
            }

            if (str_starts_with($path, $this->moduleRootPrefix())) {
                $markFull('source path outside a module: ' . $path);
                $unclassified[] = $path;

                return;
            }

            $markFull('unclassified change: ' . $path);
            $unclassified[] = $path;
        };

        foreach ($changes as $change) {
            $path = $change->path;
            $oldPath = $change->oldPath;
            $isTestFile = TestFile::isTest($path);
            $oldIsTestFile = $oldPath !== null && TestFile::isTest($oldPath);

            // Runner-local state lives in .kaly-tests/. An untracked artifact
            // must not turn the next --changed run into a full run.
            if ($this->isLocalState($path) && ($oldPath === null || $this->isLocalState($oldPath))) {
                continue;
            }

            // Explicit invalidation paths win over every narrower impact rule.
            // Both paths of a rename are checked: entering or leaving an
            // invalidation path is a full-run change.
            $invalidated = $this->matchesInvalidation($path, $invalidation)
                ? $path
                : ($oldPath !== null && $this->matchesInvalidation($oldPath, $invalidation) ? $oldPath : null);

            if ($invalidated !== null) {
                $markFull('invalidated by ' . $invalidated);
                continue;
            }

            if ($isTestFile || $oldIsTestFile) {
                $this->selectTestFileChange($change, $selectFile, $selectPrefix, $warnings, $inventory, $root);

                // A rename between a test and a non-test has two impacts: the
                // test-side move handled above, plus the ordinary impact of
                // the non-test path. This is the same union rule as every
                // other rename, not a source-specific full-run exception.
                foreach ($this->changeEndpoints($oldPath, $path) as $impactPath) {
                    if (!TestFile::isTest($impactPath)) {
                        if ($change->status === Change::RENAMED) {
                            $selectNonTestImpact($impactPath);
                        }

                        continue;
                    }

                    // A test file path outside the test inventory is not a
                    // runnable definition for this runner. The functional
                    // `.test.php` suffix is unambiguous enough to keep the
                    // historical ignore rule. The class-based `*Test.php`
                    // suffix is not: an ordinary source or support class with
                    // that name keeps its normal impact unless the file
                    // lexically declares a concrete test case. An explicit
                    // map always wins over that distinction.
                    if (
                        !$isUnderTest($impactPath)
                        && (
                            $this->matchesAnyMap($impactPath, $maps)
                            || !$this->isIgnoredExternalTest($impactPath, $root)
                        )
                    ) {
                        $selectNonTestImpact($impactPath);
                    }
                }

                continue;
            }

            // Addition and modification use the current path. Deletion uses
            // the old path because Git reports it as the change path. A rename
            // is the union of both impacts. If neither path has a known
            // impact, the shared fallback above widens to a full run.
            $impactPaths = $change->status === Change::RENAMED && $oldPath !== null
                ? array_unique([$oldPath, $path])
                : [$path];

            foreach ($impactPaths as $impactPath) {
                $selectNonTestImpact($impactPath);
            }
        }

        if ($fullReasons !== []) {
            if ($inventory === []) {
                throw new SelectionError('A full run is required but no test files were found.');
            }

            $reasons = [];

            foreach ($inventory as $file) {
                $reasons[$file] = array_values(array_unique(array_merge(
                    $fullReasons,
                    $selected[$file] ?? [],
                )));
            }

            return new Selection(
                $inventory,
                $changes,
                $reasons,
                true,
                array_values(array_unique($fullReasons)),
                $warnings,
                array_values(array_unique($unclassified)),
            );
        }

        $files = array_keys($selected);
        sort($files);
        $reasons = [];

        foreach ($files as $file) {
            if (!is_file($root . '/' . $file)) {
                $warnings[] = 'Selected test file does not exist: ' . $file;
                unset($selected[$file]);

                continue;
            }

            $reasons[$file] = array_values(array_unique($selected[$file]));
        }

        return new Selection(
            array_keys($reasons),
            $changes,
            $reasons,
            false,
            [],
            $warnings,
            [],
        );
    }

    /**
     * @param callable(string, string): void $selectFile
     * @param callable(string, string): bool $selectPrefix
     * @param list<string> $warnings
     * @param list<string> $inventory
     */
    private function selectTestFileChange(
        Change $change,
        callable $selectFile,
        callable $selectPrefix,
        array &$warnings,
        array $inventory,
        string $root,
    ): void {
        $oldPath = $change->oldPath;

        if ($change->status === Change::DELETED) {
            $module = $this->moduleOfPath($oldPath ?? $change->path);

            if ($module !== null) {
                foreach ($this->impactTargetsForModule($module, $this->config->maps()) as $entry) {
                    $selectPrefix($entry['prefix'], 'test file deleted: ' . $change->path);
                }
            }

            return;
        }

        if ($change->status === Change::RENAMED) {
            $invalidRename = null;

            if (!TestFile::isTest($change->path)) {
                $invalidRename = 'Test file renamed to a non-test file: ';
            } elseif (!in_array($change->path, $inventory, true)) {
                $invalidRename = 'Test file renamed outside the configured test directories: ';
            }

            if ($invalidRename !== null) {
                $warnings[] = $invalidRename . ($oldPath ?? '?') . ' -> ' . $change->path;
                $this->selectTestFileChange(
                    new Change($change->path, Change::DELETED, $oldPath),
                    $selectFile,
                    $selectPrefix,
                    $warnings,
                    $inventory,
                    $root,
                );

                return;
            }

            if (is_file($root . '/' . $change->path)) {
                $selectFile($change->path, 'test file renamed: ' . ($oldPath ?? '?') . ' -> ' . $change->path);
            } else {
                $warnings[] = 'Renamed test file not found: ' . $change->path;
            }

            return;
        }

        if (!in_array($change->path, $inventory, true)) {
            if ($this->isIgnoredExternalTest($change->path, $root)) {
                $warnings[] = 'Test file outside the configured test directories: ' . $change->path;
            }

            return;
        }

        if (is_file($root . '/' . $change->path)) {
            $selectFile($change->path, 'test file changed: ' . $change->path);
        } else {
            $warnings[] = 'Changed test file not found: ' . $change->path;
        }
    }

    /**
     * Every map whose source matches contributes its target. Declaring two
     * maps for the same source must not silently discard the first target.
     * A target without tests cannot prove the impact of its source, so the
     * caller widens the selection instead of accepting an empty target.
     *
     * @param list<array{source: string, target: string}> $maps
     * @param callable(string, string): bool $selectPrefix
     * @return array{matched: bool, selected: bool, missing: list<string>}
     */
    private function selectMappedPath(string $path, array $maps, callable $selectPrefix): array
    {
        $matched = false;
        $selected = false;
        $missing = [];

        foreach ($maps as $map) {
            if (!$this->matchesPath($path, $map['source'])) {
                continue;
            }

            $matched = true;

            if ($selectPrefix($map['target'], 'mapped from ' . $map['source'] . ' (' . $path . ')')) {
                $selected = true;
            } else {
                $missing[] = $map['target'];
            }
        }

        return [
            'matched' => $matched,
            'selected' => $selected,
            'missing' => array_values(array_unique($missing)),
        ];
    }

    /**
     * Module conventions and explicit maps are additive impact edges. An
     * explicit missing target widens selection; an absent conventional target
     * does not because module conventions are generated rather than declared.
     *
     * @param list<array{source: string, target: string}> $maps
     * @return list<array{prefix: string, explicit: bool}>
     */
    private function impactTargetsForModule(string $module, array $maps, ?string $impactPath = null): array
    {
        $entries = [];

        foreach ($this->defaultTestPrefixesForModule($module) as $prefix) {
            $entries[$prefix] = ['prefix' => $prefix, 'explicit' => false];
        }

        foreach ($this->explicitTestTargetsForModule($module, $maps, $impactPath) as $prefix) {
            $entries[$prefix] = ['prefix' => $prefix, 'explicit' => true];
        }

        return array_values($entries);
    }

    /**
     * Module dependencies are semantic declarations. A reference to a module
     * absent from the workspace cannot participate in impact propagation; it
     * is therefore a configuration error rather than a silently narrower
     * selection. Comparison is exact because Git paths are case-sensitive.
     */
    /**
     * @param list<Change> $changes
     */
    private function assertDeclaredModulesExist(array $changes, string $root): void
    {
        $dependencies = $this->config->moduleDependencies();

        if ($dependencies === []) {
            return;
        }

        $moduleRoot = rtrim($this->config->moduleRootPath(), '/');
        $relativeRoot = $moduleRoot === '.' ? '' : $moduleRoot;
        $absoluteRoot = $root . ($relativeRoot === '' ? '' : '/' . $relativeRoot);
        $displayRoot = $relativeRoot === '' ? '.' : $relativeRoot;

        $modules = [];

        if (is_dir($absoluteRoot)) {
            $entries = scandir($absoluteRoot);

            if ($entries === false) {
                throw new SelectionError('Module root required by module declarations cannot be read: ' . $displayRoot);
            }

            foreach ($entries as $entry) {
                if ($entry !== '.' && $entry !== '..' && is_dir($absoluteRoot . '/' . $entry)) {
                    $modules[] = $entry;
                }
            }
        }

        $references = [];

        foreach ($dependencies as $module => $moduleDependencies) {
            $references[] = (string) $module;

            foreach ($moduleDependencies as $dependency) {
                $references[] = $dependency;
            }
        }

        foreach (array_unique($references) as $reference) {
            if (!in_array($reference, $modules, true) && !$this->moduleReferenceChanged($reference, $relativeRoot, $changes)) {
                throw new SelectionError('Unknown module reference in selection configuration: ' . $reference);
            }
        }
    }

    /** @return list<string> */
    private function changeEndpoints(?string $oldPath, string $path): array
    {
        if ($oldPath === null || $oldPath === $path) {
            return [$path];
        }

        return [$oldPath, $path];
    }

    /**
     * A module being deleted is absent from the working tree but still has a
     * logical impact boundary through the deleted paths reported by Git.
     *
     * @param list<Change> $changes
     */
    private function moduleReferenceChanged(string $reference, string $moduleRoot, array $changes): bool
    {
        $prefix = ($moduleRoot === '' ? '' : $moduleRoot . '/') . $reference . '/';

        foreach ($changes as $change) {
            foreach ($this->changeEndpoints($change->oldPath, $change->path) as $path) {
                if (str_starts_with($path, $prefix)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param list<array{source: string, target: string}> $maps
     * @return list<string>
     */
    private function explicitTestTargetsForModule(string $module, array $maps, ?string $impactPath = null): array
    {
        $source = $this->moduleRootPrefix() . $module . '/';
        $targets = [];

        foreach ($maps as $map) {
            $mapSource = rtrim($map['source'], '/');
            $insideModule = $mapSource === rtrim($source, '/')
                || str_starts_with($mapSource, $source);

            $matchesImpact = $impactPath === null || $this->matchesPath($impactPath, $mapSource);

            if ($insideModule && $matchesImpact && !in_array($map['target'], $targets, true)) {
                $targets[] = $map['target'];
            }
        }

        return $targets;
    }

    /** @return list<string> */
    private function defaultTestPrefixesForModule(string $module): array
    {
        $prefixes = [];

        foreach ($this->conventions as $directory) {
            $prefixes[] = $this->pathPrefix($directory) . $module . '/';
        }

        return array_values(array_unique($prefixes));
    }

    /**
     * @param array<array-key, list<string>> $dependencies
     * @param list<array{source: string, target: string}> $maps
     * @param callable(string, string): bool $selectPrefix
     * @param callable(string): void $markFull
     */
    private function selectConsumers(string $module, array $dependencies, array $maps, callable $selectPrefix, callable $markFull): bool
    {
        $selected = false;
        $missingTargets = [];

        foreach ($this->modulesDependingOn($module, $dependencies) as $consumer) {
            foreach ($this->impactTargetsForModule($consumer, $maps) as $entry) {
                $found = $selectPrefix(
                    $entry['prefix'],
                    'module dependency ' . $consumer . ' -> ' . $module,
                );
                $selected = $found || $selected;

                if (!$found && $entry['explicit']) {
                    $missingTargets[] = $entry['prefix'];
                }
            }
        }

        if ($missingTargets !== []) {
            $markFull('consumer module target has no tests: ' . implode(', ', array_unique($missingTargets)));
        }

        return $selected;
    }

    /** @param list<string> $testDirectories */
    private function isUnderTestDirectory(string $path, array $testDirectories): bool
    {
        $path = TestSource::canonicalPath($path);

        foreach ($testDirectories as $directory) {
            $directory = TestSource::canonicalPath($directory);

            if ($directory === '') {
                return true;
            }

            if ($path === $directory || str_starts_with($path, $directory . '/')) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $invalidation */
    private function matchesInvalidation(string $path, array $invalidation): bool
    {
        foreach ($invalidation as $prefix) {
            $prefix = rtrim($prefix, '/');

            if ($prefix === '.' || $path === $prefix || str_starts_with($path, $prefix . '/')) {
                return true;
            }
        }

        return false;
    }

    private function isDocumentation(string $path): bool
    {
        return str_ends_with($path, '.md') || str_starts_with($path, 'docs/');
    }

    private function isLocalState(string $path): bool
    {
        return $path === '.kaly-tests' || str_starts_with($path, '.kaly-tests/');
    }

    private function isIgnoredExternalTest(string $path, string $root): bool
    {
        if (TestFile::isFunctional($path)) {
            return true;
        }

        return TestFile::isClassBased($path)
            && TestFile::looksLikeRunnableTestCase($root . '/' . $path);
    }

    /** @param list<array{source: string, target: string}> $maps */
    private function matchesAnyMap(string $path, array $maps): bool
    {
        foreach ($maps as $map) {
            if ($this->matchesPath($path, $map['source'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * A configured path matches itself or anything below it, never a sibling
     * whose name merely starts with the same characters.
     */
    private function matchesPath(string $path, string $configured): bool
    {
        $configured = rtrim($configured, '/');

        return $configured === '.' || $path === $configured || str_starts_with($path, $configured . '/');
    }

    private function moduleOfSourcePath(string $path): ?string
    {
        $prefix = $this->moduleRootPrefix();

        if (!str_starts_with($path, $prefix)) {
            return null;
        }

        $parts = explode('/', substr($path, strlen($prefix)), 2);

        return isset($parts[1]) && $parts[0] !== '' ? $parts[0] : null;
    }

    private function moduleRootPrefix(): string
    {
        return $this->pathPrefix($this->config->moduleRootPath());
    }

    private function pathPrefix(string $path): string
    {
        return $path === '.' ? '' : rtrim($path, '/') . '/';
    }

    private function moduleOfPath(string $path): ?string
    {
        $sourceModule = $this->moduleOfSourcePath($path);

        if ($sourceModule !== null) {
            return $sourceModule;
        }

        foreach ($this->conventions as $directory) {
            $prefix = $this->pathPrefix($directory);

            if (!str_starts_with($path, $prefix)) {
                continue;
            }

            $parts = explode('/', substr($path, strlen($prefix)), 2);

            if (isset($parts[1]) && $parts[0] !== '') {
                return $parts[0];
            }
        }

        return null;
    }

    /**
     * @param array<array-key, list<string>> $dependencies
     * @return list<string>
     */
    private function modulesDependingOn(string $module, array $dependencies): array
    {
        $result = [];
        $queue = [$module];
        $seen = [$module => true];

        while ($queue !== []) {
            $current = array_shift($queue);

            foreach ($dependencies as $consumerKey => $declared) {
                $consumer = (string) $consumerKey;
                $dependsOnCurrent = false;

                foreach ($declared as $dependency) {
                    if ($dependency === $current) {
                        $dependsOnCurrent = true;
                        break;
                    }
                }

                if ($dependsOnCurrent && !isset($seen[$consumer])) {
                    $seen[$consumer] = true;
                    $result[] = $consumer;
                    $queue[] = $consumer;
                }
            }
        }

        return $result;
    }

    /** @return list<string> */
    private function inventoryDirectories(): array
    {
        $directories = $this->testDirectories ?? $this->config->testDirectories();
        $normalized = [];

        foreach ($directories as $directory) {
            $normalized[] = TestSource::canonicalPath($directory);
        }

        return array_values(array_unique($normalized));
    }

    /** @param list<string> $testDirectories @return list<string> */
    private function inventory(array $testDirectories, string $root): array
    {
        $files = [];

        foreach ($testDirectories as $directory) {
            $absolute = $root . '/' . $directory;

            if (!is_dir($absolute)) {
                continue;
            }

            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($absolute, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY,
            );

            foreach ($iterator as $file) {
                if (!$file instanceof SplFileInfo) {
                    continue;
                }

                if (!$file->isFile() || !TestFile::isTest($file->getFilename())) {
                    continue;
                }

                $path = str_replace('\\', '/', $file->getPathname());

                if (str_starts_with($path, $root . '/')) {
                    $path = substr($path, strlen($root) + 1);
                }

                $files[TestSource::canonicalPath($path)] = true;
            }
        }

        $files = array_keys($files);
        sort($files);

        return $files;
    }

    /** @param list<string> $testDirectories */
    private function hasTestDirectory(array $testDirectories, string $root): bool
    {
        foreach ($testDirectories as $directory) {
            if (is_dir($root . '/' . $directory)) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $testDirectories @return list<string> */
    private function invalidationPaths(array $testDirectories): array
    {
        $paths = [
            'composer.json',
            'composer.lock',
            'phpunit.xml',
            'phpunit.xml.dist',
            'mago.toml',
            'phpstan.neon',
            '.github/',
            '.onedev/',
        ];

        foreach ($testDirectories as $directory) {
            $paths[] = $this->pathPrefix($directory) . 'resources.php';
            $paths[] = $this->pathPrefix($directory) . 'selection.php';
        }

        return array_values(array_unique(array_merge($paths, $this->config->invalidationPaths())));
    }
}
