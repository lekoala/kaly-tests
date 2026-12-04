<?php

declare(strict_types=1);

namespace Kaly\Tests\Validation;

use HashContext;
use Kaly\Tests\Planning\CasePlan;
use Kaly\Tests\Planning\TestPlan;

use function array_keys;
use function bin2hex;
use function clearstatcache;
use function count;
use function explode;
use function hash;
use function hash_final;
use function hash_init;
use function hash_update;
use function implode;
use function is_array;
use function is_string;
use function is_bool;
use function is_file;
use function is_float;
use function is_int;
use function is_link;
use function ltrim;
use function pack;
use function preg_match;
use function realpath;
use function rtrim;
use function serialize;
use function sprintf;
use function str_replace;
use function str_starts_with;
use function strlen;
use function substr;
use function usort;

/**
 * Builds case fingerprints from explicit declarations only.
 *
 * There is intentionally no AST analysis, no coverage data and no transitive
 * dependency discovery. The author owns the dependency contract.
 *
 * @internal
 */
final class ValidationFingerprinter
{
    private readonly FileHasher $hasher;
    private readonly ComposerClassFileLocator $locator;
    private readonly EnvironmentFingerprint $environment;
    private readonly string $mutableEnvironmentBaseline;

    public function __construct(
        private readonly string $root,
        private readonly ?string $bootstrapPath,
        private readonly ?string $resourcesPath,
        private readonly string $executionMode,
        ?string $explicitEnvironmentIdentity = null,
        ?string $validationEnvironmentHash = null,
    ) {
        $this->hasher = new FileHasher();
        $this->locator = new ComposerClassFileLocator();
        $this->environment = new EnvironmentFingerprint($explicitEnvironmentIdentity, $validationEnvironmentHash);
        $this->mutableEnvironmentBaseline = $this->environment->mutableValidationValue();
    }

    public function mutableEnvironmentBaseline(): string
    {
        return $this->mutableEnvironmentBaseline;
    }

    /** @return array{fingerprint: ?DefinitionFingerprint, error: ?string} */
    public function forDefinition(TestPlan $plan): array
    {
        $classes = $plan->definition->reusableClasses();

        if ($classes === null) {
            return ['fingerprint' => null, 'error' => 'not declared reusable'];
        }

        $inputs = [$this->absolute($plan->file) => null];

        foreach ([$this->bootstrapPath, $this->resourcesPath] as $requiredInput) {
            if ($requiredInput !== null) {
                $inputs[$requiredInput] = null;
            }
        }

        foreach (['composer.json', 'composer.lock', 'vendor/composer/installed.json'] as $optional) {
            $path = $this->absolute($optional);

            if (is_file($path)) {
                $inputs[$path] = null;
            }
        }

        /** @var array<string, array{relative: string, physicalPath: string, contentsHash: string}> $dependencyResolutions */
        $dependencyResolutions = [];

        foreach ($plan->definition->dependencyFiles() as $dependencyFile) {
            $dependencyInput = $this->dependencyInput($dependencyFile);

            if ($dependencyInput['error'] !== null
                || $dependencyInput['path'] === null
                || $dependencyInput['identity'] === null
                || $dependencyInput['relative'] === null
                || $dependencyInput['physicalPath'] === null
            ) {
                return ['fingerprint' => null, 'error' => $dependencyInput['error'] ?? 'validation file dependency is invalid'];
            }

            $inputs[$dependencyInput['path']] = $dependencyInput['identity'];
            $dependencyResolutions[$dependencyInput['identity']] = [
                'relative' => $dependencyInput['relative'],
                'physicalPath' => $dependencyInput['physicalPath'],
                'contentsHash' => '',
            ];
        }

        $declared = [];

        foreach ($classes as $class) {
            $declared[ltrim($class, '\\')] = true;
        }

        $classes = array_keys($declared);
        usort($classes, static fn (string $left, string $right): int => $left <=> $right);

        foreach ($classes as $class) {
            $file = $this->locator->find($class);

            if ($file === null) {
                return [
                    'fingerprint' => null,
                    'error' => sprintf('reusable dependency "%s" cannot be resolved without autoloading', $class),
                ];
            }

            $inputs[$file] = 'class:' . $class;
        }

        $fileHashes = [];
        $validationFileHashes = [];

        foreach (array_keys($inputs) as $path) {
            $real = realpath($path);
            $normalized = str_replace('\\', '/', $real === false ? $path : $real);
            $contentsHash = $this->hasher->hashContents($normalized);

            if ($contentsHash === null) {
                return ['fingerprint' => null, 'error' => 'validation input cannot be read: ' . $normalized];
            }

            $fileHashes[$normalized] = $this->hasher->hashWithIdentity($contentsHash, $normalized);

            $identity = $inputs[$path] ?? $this->projectIdentity($normalized);

            foreach ($dependencyResolutions as $dependencyIdentity => $resolution) {
                if ($resolution['physicalPath'] === $normalized) {
                    $dependencyResolutions[$dependencyIdentity]['contentsHash'] = $contentsHash;
                }
            }
            $projectIdentity = $this->projectIdentity($normalized);

            if ($identity !== null && str_starts_with($identity, 'class:') && $projectIdentity !== null) {
                $identity .= '@' . $projectIdentity;
            }

            if ($identity === null) {
                return [
                    'fingerprint' => null,
                    'error' => 'validation input is outside the project root: ' . $normalized,
                ];
            }

            $validationFileHashes[$identity] = $this->hasher->hashWithIdentity($contentsHash, $identity);
        }

        $environmentHash = $this->environment->validationValue();

        return [
            'fingerprint' => new DefinitionFingerprint(
                $fileHashes,
                $environmentHash,
                $validationFileHashes,
                $environmentHash,
                $dependencyResolutions,
            ),
            'error' => null,
        ];
    }

    /** @return array{fingerprint: ?CaseFingerprint, error: ?string} */
    public function forCase(DefinitionFingerprint $definition, CasePlan $case): array
    {
        if ($case->resourceIds !== []) {
            return ['fingerprint' => null, 'error' => 'injected resources'];
        }

        $dataset = $this->datasetFingerprint($case);

        if ($dataset['error'] !== null || $dataset['hash'] === null) {
            return ['fingerprint' => null, 'error' => $dataset['error'] ?? 'dataset fingerprint is unavailable'];
        }

        if ($definition->validationInputHash === null || $definition->validationEnvironmentHash === null) {
            return ['fingerprint' => null, 'error' => 'validation fingerprint is unavailable'];
        }

        $key = hash('sha256', serialize([
            'schema' => 'validation-evidence:2',
            'input' => $definition->validationInputHash,
            'environment' => $definition->validationEnvironmentHash,
            'case' => $case->id,
            'executionMode' => $this->executionMode,
            'dataset' => $dataset['hash'],
        ]));

        return ['fingerprint' => new CaseFingerprint($key, $definition, $dataset['hash']), 'error' => null];
    }

    /** @return array{hash: ?string, error: ?string} */
    public function datasetFingerprint(CasePlan $case): array
    {
        if ($case->resourceIds !== []) {
            return ['hash' => null, 'error' => 'injected resources'];
        }

        $datasetHash = hash_init('sha256');
        hash_update($datasetHash, 'arguments:' . count($case->arguments) . ':[');

        foreach ($case->arguments as $argument) {
            if ($argument->isResource) {
                return ['hash' => null, 'error' => 'injected resources'];
            }

            if (!$this->hashValue($argument->value, $datasetHash)) {
                return ['hash' => null, 'error' => 'dataset contains a non-scalar value'];
            }
        }

        hash_update($datasetHash, ']');

        return ['hash' => hash_final($datasetHash), 'error' => null];
    }

    /**
     * Recheck contents and the logical-to-physical resolution of explicit
     * file dependencies. A retargeted intermediate symlink is unstable even
     * when the originally resolved file still exists unchanged.
     */
    public function inputsUnchanged(DefinitionFingerprint $definition): bool
    {
        if (!$definition->inputsUnchanged($this->hasher)) {
            return false;
        }

        foreach ($definition->dependencyResolutions as $resolution) {
            $current = $this->dependencyInput($resolution['relative']);

            if ($current['error'] !== null
                || $current['physicalPath'] === null
                || $current['physicalPath'] !== $resolution['physicalPath']
                || $this->hasher->hashContents($current['physicalPath']) !== $resolution['contentsHash']
            ) {
                return false;
            }
        }

        return true;
    }

    public function hasher(): FileHasher
    {
        return $this->hasher;
    }

    private function hashValue(mixed $value, HashContext $context, int $depth = 0): bool
    {
        if ($depth > 32) {
            return false;
        }

        if ($value === null) {
            hash_update($context, 'n;');

            return true;
        }

        if (is_bool($value)) {
            hash_update($context, 'b:' . ($value ? '1' : '0') . ';');

            return true;
        }

        if (is_int($value)) {
            hash_update($context, 'i:' . $value . ';');

            return true;
        }

        if (is_float($value)) {
            // Keep the exact IEEE-754 bits independent of serialize_precision.
            hash_update($context, 'f:' . bin2hex(pack('e', $value)) . ';');

            return true;
        }

        if (is_string($value)) {
            hash_update($context, 's:' . strlen($value) . ':');
            hash_update($context, $value);
            hash_update($context, ';');

            return true;
        }

        if (!is_array($value)) {
            return false;
        }

        hash_update($context, 'a:' . count($value) . ':[');

        foreach ($value as $key => $item) {
            if (is_int($key)) {
                hash_update($context, 'k:i:' . $key . ';');
            } else {
                hash_update($context, 'k:s:' . strlen($key) . ':');
                hash_update($context, $key);
                hash_update($context, ';');
            }

            if (!$this->hashValue($item, $context, $depth + 1)) {
                return false;
            }
        }

        hash_update($context, ']');

        return true;
    }

    /**
     * Resolve one declared logical file dependency without letting lexical
     * normalization change its filesystem meaning. Parent segments are
     * rejected because `link/..` is not equivalent to the project root when
     * `link` is a symlink. Dot segments and repeated separators are only
     * spelling normalization and remain accepted.
     *
     * @return array{path: ?string, identity: ?string, relative: ?string, physicalPath: ?string, error: ?string}
     */
    private function dependencyInput(string $declaredPath): array
    {
        clearstatcache(true);
        $invalid = static fn (string $error): array => [
            'path' => null,
            'identity' => null,
            'relative' => null,
            'physicalPath' => null,
            'error' => $error,
        ];
        $path = str_replace('\\', '/', $declaredPath);

        if (str_starts_with($path, '/') || preg_match('/^[A-Za-z]:/', $path) === 1) {
            return $invalid('validation file dependency must be project-relative: ' . $declaredPath);
        }

        $segments = [];

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                return $invalid('validation file dependency cannot contain a parent segment: ' . $declaredPath);
            }

            $segments[] = $segment;
        }

        if ($segments === []) {
            return $invalid('validation file dependency does not name a file: ' . $declaredPath);
        }

        $relative = implode('/', $segments);
        $rootReal = realpath($this->root);
        $root = rtrim(str_replace('\\', '/', $rootReal === false ? $this->root : $rootReal), '/');
        $absolute = $root . '/' . $relative;
        $current = $root;

        foreach ($segments as $segment) {
            $current .= '/' . $segment;

            if (is_link($current)) {
                return $invalid('validation file dependency cannot traverse a symlink: ' . $relative);
            }
        }

        $real = realpath($absolute);

        if ($real === false || !is_file($real)) {
            return $invalid('validation file dependency is missing or unreadable: ' . $relative);
        }

        $normalized = str_replace('\\', '/', $real);

        if ($this->projectIdentity($normalized) === null) {
            return $invalid('validation file dependency resolves outside the project root: ' . $relative);
        }

        return [
            'path' => $absolute,
            'identity' => 'file:' . $relative,
            'relative' => $relative,
            'physicalPath' => $normalized,
            'error' => null,
        ];
    }

    private function projectIdentity(string $path): ?string
    {
        $rootReal = realpath($this->root);
        $root = rtrim(str_replace('\\', '/', $rootReal === false ? $this->root : $rootReal), '/');
        $normalized = str_replace('\\', '/', $path);

        if (!str_starts_with($normalized, $root . '/')) {
            return null;
        }

        return 'project:' . substr($normalized, strlen($root) + 1);
    }

    private function absolute(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $root = rtrim(str_replace('\\', '/', $this->root), '/');

        if (str_starts_with($path, '/') || preg_match('/^[A-Za-z]:\//', $path) === 1) {
            return $path;
        }

        return $root . '/' . $path;
    }
}
