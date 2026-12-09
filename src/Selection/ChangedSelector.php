<?php

declare(strict_types=1);

namespace Kaly\Tests\Selection;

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
use function sort;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strcasecmp;
use function strlen;
use function strtolower;
use function substr;

/**
 * Selects candidate test files from workspace changes before discovery.
 *
 * The selector only scans file paths. It never requires a test file. Unknown
 * paths widen to a full run rather than being silently dropped.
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
     * @param list<string> $previousFailures
     */
    public function select(array $changes, array $previousFailures, string $root): Selection
    {
        $root = rtrim(str_replace('\\', '/', $root), '/');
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
            $caseInsensitive = PHP_OS_FAMILY === 'Windows';
            $baseKey = $caseInsensitive ? strtolower($base) : $base;

            foreach ($inventory as $file) {
                // A target is a directory prefix or an exact test file; `.`
                // is the explicit workspace-root prefix.
                $fileKey = $caseInsensitive ? strtolower($file) : $file;

                if ($base !== '.' && $fileKey !== $baseKey && !str_starts_with($fileKey, $baseKey . '/')) {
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

        foreach ($changes as $change) {
            $path = $change->path;
            $oldPath = $change->oldPath;
            $isTestFile = str_ends_with($path, '.test.php');
            $oldIsTestFile = $oldPath !== null && str_ends_with($oldPath, '.test.php');

            // The failure history and other local state live in .kaly-tests/.
            // An untracked cache file must not turn the next --changed run into
            // a full run.
            if ($this->isLocalState($path) && ($oldPath === null || $this->isLocalState($oldPath))) {
                continue;
            }

            // Explicit invalidation paths win over the documentation
            // exclusion: a changed config or template is not inert just
            // because its file name ends in .md. Both paths of a rename are
            // checked: leaving an invalidation path is a full-run change.
            $invalidated = $this->matchesInvalidation($path, $invalidation)
                ? $path
                : ($oldPath !== null && $this->matchesInvalidation($oldPath, $invalidation) ? $oldPath : null);

            if ($invalidated !== null) {
                $markFull('invalidated by ' . $invalidated);
                continue;
            }

            // Both paths of a rename are inspected before the documentation
            // exclusion: a file may leave a mapped source for an ignored path,
            // and a deleted Markdown template is still a structural source
            // change. This also wins over the test-file branch: renaming a
            // source to *.test.php still removes that source. Only a
            // modification or an addition is inert documentation.
            if (($change->status === Change::DELETED || $change->status === Change::RENAMED)
                && ($this->isSourcePath($path, $maps) || ($oldPath !== null && $this->isSourcePath($oldPath, $maps)))
            ) {
                $markFull('source deletion or rename requires a full run: ' . $change->describe());
                continue;
            }

            if ($isTestFile || $oldIsTestFile) {
                $this->selectTestFileChange($change, $selectFile, $selectPrefix, $warnings, $inventory, $root);
                continue;
            }

            if ($this->isDocumentation($path) && ($oldPath === null || $this->isDocumentation($oldPath))) {
                // A mapped source may contain documentation-like assets, such
                // as Markdown mail templates. The map is explicit, so it wins
                // over the generic documentation exclusion.
                if ($change->status === Change::MODIFIED || $change->status === Change::ADDED) {
                    $mapped = $this->selectMappedPath($path, $maps, $selectPrefix);

                    if ($mapped['matched']) {
                        if ($mapped['missing'] !== []) {
                            $markFull('mapped target has no tests: ' . implode(', ', $mapped['missing']) . ' (' . $path . ')');
                        } elseif (($module = $this->moduleOfSourcePath($path)) !== null) {
                            $this->selectConsumers($module, $dependencies, $maps, $selectPrefix, $markFull);
                        }
                    }
                }

                continue;
            }

            // A support file moved out of the test directory is a deletion of
            // that support file: check the old path too.
            if ($isUnderTest($path) || ($oldPath !== null && $isUnderTest($oldPath))) {
                $markFull('test support file changed: ' . $change->describe());
                continue;
            }

            $mapped = $this->selectMappedPath($path, $maps, $selectPrefix);

            if ($mapped['missing'] !== []) {
                $markFull('mapped target has no tests: ' . implode(', ', $mapped['missing']) . ' (' . $path . ')');
                continue;
            }

            if ($mapped['selected']) {
                if (($module = $this->moduleOfSourcePath($path)) !== null) {
                    $this->selectConsumers($module, $dependencies, $maps, $selectPrefix, $markFull);
                }

                continue;
            }

            if (($module = $this->moduleOfSourcePath($path)) !== null) {
                $selectedModule = false;

                $missingModuleTargets = [];

                foreach ($this->testPrefixEntriesForModule($module, $maps) as $entry) {
                    $found = $selectPrefix(
                        $entry['prefix'],
                        'module ' . $module . ' (' . $path . ')',
                    );
                    $selectedModule = $found || $selectedModule;

                    if (!$found && $entry['explicit']) {
                        $missingModuleTargets[] = $entry['prefix'];
                    }
                }

                if ($missingModuleTargets !== []) {
                    $markFull('mapped target has no tests: ' . implode(', ', array_unique($missingModuleTargets)));
                }

                $selectedConsumers = $this->selectConsumers($module, $dependencies, $maps, $selectPrefix, $markFull);

                if (!$selectedModule && !$selectedConsumers) {
                    $markFull('source module has no tests or consumers: ' . $module);
                    $unclassified[] = $path;
                }

                continue;
            }

            if (str_starts_with($path, $this->moduleRootPrefix())) {
                $markFull('source path outside a module: ' . $path);
                $unclassified[] = $path;
                continue;
            }

            if ($this->isDocumentation($path)) {
                continue;
            }

            $markFull('unclassified change: ' . $path);
            $unclassified[] = $path;
        }

        foreach ($previousFailures as $testId) {
            $file = TestSource::canonicalPath(explode('::', $testId, 2)[0]);

            if (!$this->isUnderTestDirectory($file, $testDirectories)) {
                continue;
            }

            if (!is_file($root . '/' . $file)) {
                $warnings[] = 'Previous failure no longer exists: ' . $testId;

                continue;
            }

            $selectFile($file, 'previous failure');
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
     * Selects the whole inventory, used when the previous run was incomplete.
     *
     * @param list<Change> $changes
     */
    public function fullSelection(array $changes, string $reason, string $root): Selection
    {
        $root = rtrim(str_replace('\\', '/', $root), '/');
        /** @var list<string> $inventory */
        $inventory = $this->inventory($this->inventoryDirectories(), $root);

        if ($inventory === []) {
            throw new SelectionError('A full run is required but no test files were found.');
        }

        /** @var array<string, list<string>> $reasons */
        $reasons = [];

        foreach ($inventory as $file) {
            $reasons[$file] = [$reason];
        }

        return new Selection($inventory, $changes, $reasons, true, [$reason], [], []);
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
                foreach ($this->deletionTestPrefixesForModule($module, $this->config->maps()) as $prefix) {
                    $selectPrefix($prefix, 'test file deleted: ' . $change->path);
                }
            }

            return;
        }

        if ($change->status === Change::RENAMED) {
            if (!str_ends_with($change->path, '.test.php')) {
                $warnings[] = 'Test file renamed to a non-test file: ' . ($oldPath ?? '?') . ' -> ' . $change->path;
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

            if (!in_array($change->path, $inventory, true)) {
                $warnings[] = 'Test file renamed outside the configured test directories: '
                    . ($oldPath ?? '?') . ' -> ' . $change->path;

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
            $warnings[] = 'Test file outside the configured test directories: ' . $change->path;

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
     * A module's tests may live in every configured test directory. An
     * explicit map for src/<module> replaces those default prefixes.
     *
     * @param list<array{source: string, target: string}> $maps
     * @return list<array{prefix: string, explicit: bool}>
     */
    private function testPrefixEntriesForModule(string $module, array $maps): array
    {
        $prefixes = $this->explicitTestTargetsForModule($module, $maps);

        if ($prefixes !== []) {
            $entries = [];

            foreach ($prefixes as $prefix) {
                $entries[] = ['prefix' => $prefix, 'explicit' => true];
            }

            return $entries;
        }

        $entries = [];

        foreach ($this->defaultTestPrefixesForModule($module) as $prefix) {
            $entries[] = ['prefix' => $prefix, 'explicit' => false];
        }

        return $entries;
    }

    /**
     * A deleted test must preserve both conventional sibling coverage and any
     * explicit module coverage living outside that conventional directory.
     *
     * @param list<array{source: string, target: string}> $maps
     * @return list<string>
     */
    private function deletionTestPrefixesForModule(string $module, array $maps): array
    {
        return array_values(array_unique(array_merge(
            $this->defaultTestPrefixesForModule($module),
            $this->explicitTestTargetsForModule($module, $maps),
        )));
    }

    /**
     * @param list<array{source: string, target: string}> $maps
     * @return list<string>
     */
    private function explicitTestTargetsForModule(string $module, array $maps): array
    {
        $source = $this->moduleRootPrefix() . $module . '/';
        $targets = [];

        foreach ($maps as $map) {
            $mapSource = $this->pathPrefix($map['source']);
            $sameSource = PHP_OS_FAMILY === 'Windows'
                ? strcasecmp($mapSource, $source) === 0
                : $mapSource === $source;

            if ($sameSource && !in_array($map['target'], $targets, true)) {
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
            foreach ($this->testPrefixEntriesForModule($consumer, $maps) as $entry) {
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

    /** @param list<array{source: string, target: string}> $maps */
    private function isSourcePath(string $path, array $maps): bool
    {
        if (str_starts_with($path, $this->moduleRootPrefix()) || str_starts_with($path, 'templates/')) {
            return true;
        }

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
        $seen = [$this->moduleIdentityKey($module) => true];

        while ($queue !== []) {
            $current = array_shift($queue);

            foreach ($dependencies as $consumerKey => $declared) {
                $consumer = (string) $consumerKey;
                $dependsOnCurrent = false;

                foreach ($declared as $dependency) {
                    if ($this->sameModuleName($dependency, $current)) {
                        $dependsOnCurrent = true;
                        break;
                    }
                }

                $consumerKey = $this->moduleIdentityKey($consumer);

                if ($dependsOnCurrent && !isset($seen[$consumerKey])) {
                    $seen[$consumerKey] = true;
                    $result[] = $consumer;
                    $queue[] = $consumer;
                }
            }
        }

        return $result;
    }

    private function sameModuleName(string $left, string $right): bool
    {
        return PHP_OS_FAMILY === 'Windows' ? strcasecmp($left, $right) === 0 : $left === $right;
    }

    private function moduleIdentityKey(string $module): string
    {
        return PHP_OS_FAMILY === 'Windows' ? strtolower($module) : $module;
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

                if (!$file->isFile() || !str_ends_with($file->getFilename(), '.test.php')) {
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
