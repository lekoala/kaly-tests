<?php

declare(strict_types=1);

namespace Kaly\Tests\Cache;

use Kaly\Tests\Planning\CasePlan;
use Kaly\Tests\Planning\TestPlan;

use function array_keys;
use function array_unique;
use function bin2hex;
use function hash;
use function is_array;
use function is_scalar;
use function is_string;
use function is_bool;
use function is_file;
use function is_float;
use function is_int;
use function ltrim;
use function pack;
use function preg_match;
use function realpath;
use function rtrim;
use function serialize;
use function sprintf;
use function str_replace;
use function str_starts_with;
use function usort;

/**
 * Builds case fingerprints from explicit declarations only.
 *
 * There is intentionally no AST analysis, no coverage data and no transitive
 * dependency discovery. The author owns the dependency contract.
 *
 * @internal
 */
final class CacheFingerprinter
{
    private readonly FileHasher $hasher;
    private readonly ComposerClassFileLocator $locator;
    private readonly EnvironmentFingerprint $environment;

    public function __construct(
        private readonly string $root,
        private readonly ?string $bootstrapPath,
        private readonly ?string $resourcesPath,
        private readonly string $executionMode,
    ) {
        $this->hasher = new FileHasher();
        $this->locator = new ComposerClassFileLocator();
        $this->environment = new EnvironmentFingerprint();
    }

    /** @return array{fingerprint: ?DefinitionFingerprint, error: ?string} */
    public function forDefinition(TestPlan $plan): array
    {
        $classes = $plan->definition->cacheableClasses();

        if ($classes === null) {
            return ['fingerprint' => null, 'error' => 'not declared cacheable'];
        }

        $paths = [$this->absolute($plan->file)];

        foreach ([$this->bootstrapPath, $this->resourcesPath] as $requiredInput) {
            if ($requiredInput !== null) {
                $paths[] = $requiredInput;
            }
        }

        foreach (['composer.json', 'composer.lock', 'vendor/composer/installed.json'] as $optional) {
            $path = $this->absolute($optional);

            if (is_file($path)) {
                $paths[] = $path;
            }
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
                    'error' => sprintf('cache dependency "%s" cannot be resolved without autoloading', $class),
                ];
            }

            $paths[] = $file;
        }

        $fileHashes = [];

        foreach (array_unique($paths) as $path) {
            $real = realpath($path);
            $normalized = str_replace('\\', '/', $real === false ? $path : $real);
            $hash = $this->hasher->hashFile($normalized);

            if ($hash === null) {
                return ['fingerprint' => null, 'error' => 'cache input cannot be read: ' . $normalized];
            }

            $fileHashes[$normalized] = $hash;
        }

        return [
            'fingerprint' => new DefinitionFingerprint($fileHashes, $this->environment->value()),
            'error' => null,
        ];
    }

    /** @return array{fingerprint: ?CaseFingerprint, error: ?string} */
    public function forCase(DefinitionFingerprint $definition, CasePlan $case): array
    {
        if ($case->resourceIds !== []) {
            return ['fingerprint' => null, 'error' => 'injected resources'];
        }

        $dataset = [];

        foreach ($case->arguments as $argument) {
            if ($argument->isResource) {
                return ['fingerprint' => null, 'error' => 'injected resources'];
            }

            if (!$this->isCacheableValue($argument->value)) {
                return ['fingerprint' => null, 'error' => 'dataset contains a non-scalar value'];
            }

            $dataset[] = $this->normalizeValue($argument->value);
        }

        $key = hash('sha256', serialize([
            'schema' => SuccessCacheStore::SCHEMA_VERSION,
            'common' => $definition->commonHash,
            'case' => $case->id,
            'executionMode' => $this->executionMode,
            'dataset' => serialize($dataset),
        ]));

        return ['fingerprint' => new CaseFingerprint($key, $definition), 'error' => null];
    }

    public function hasher(): FileHasher
    {
        return $this->hasher;
    }

    private function isCacheableValue(mixed $value, int $depth = 0): bool
    {
        if ($depth > 32) {
            return false;
        }

        if ($value === null || is_scalar($value)) {
            return true;
        }

        if (!is_array($value)) {
            return false;
        }

        foreach ($value as $item) {
            if (!$this->isCacheableValue($item, $depth + 1)) {
                return false;
            }
        }

        return true;
    }


    private function normalizeValue(mixed $value, int $depth = 0): array
    {
        if ($depth > 32) {
            return ['type' => 'invalid'];
        }

        if ($value === null) {
            return ['type' => 'null'];
        }

        if (is_bool($value)) {
            return ['type' => 'bool', 'value' => $value];
        }

        if (is_int($value)) {
            return ['type' => 'int', 'value' => $value];
        }

        if (is_float($value)) {
            // Keep the exact IEEE-754 bits independent of serialize_precision.
            return ['type' => 'float', 'value' => bin2hex(pack('e', $value))];
        }

        if (is_string($value)) {
            return ['type' => 'string', 'value' => $value];
        }

        $entries = [];

        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $entries[] = [
                    'key' => is_int($key)
                        ? ['type' => 'int', 'value' => $key]
                        : ['type' => 'string', 'value' => $key],
                    'value' => $this->normalizeValue($item, $depth + 1),
                ];
            }
        }

        return ['type' => 'array', 'value' => $entries];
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
