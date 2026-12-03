<?php

declare(strict_types=1);

namespace Kaly\Tests\Validation;

use Composer\InstalledVersions;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Throwable;

use function class_exists;
use function get_loaded_extensions;
use function dirname;
use function hash;
use function is_dir;
use function ini_get_all;
use function is_array;
use function ksort;
use function php_uname;
use function phpversion;
use function serialize;
use function sort;
use function str_replace;
use function str_starts_with;
use function strlen;
use function substr;

use const PHP_BINARY;
use const PHP_OS_FAMILY;
use const PHP_SAPI;
use const PHP_VERSION;

/**
 * Conservative execution-environment fingerprints.
 *
 * The local value includes machine-specific details. The validation value
 * omits absolute paths so evidence can move across checkouts,
 * while remaining deliberately over-selective: an unnecessary miss is safe and
 * an incorrect reuse is not.
 *
 * @internal
 */
final class EnvironmentFingerprint
{
    public function __construct(
        private readonly ?string $explicitIdentity = null,
        private readonly ?string $validationValueOverride = null,
    ) {}

    private ?string $value = null;

    private ?string $validationValue = null;

    public function value(): string
    {
        if ($this->value !== null) {
            return $this->value;
        }

        return $this->value = hash('sha256', serialize([
            'php' => PHP_VERSION,
            'binary' => PHP_BINARY,
            'os' => PHP_OS_FAMILY,
            'sapi' => PHP_SAPI,
            'machine' => php_uname('m'),
            'extensions' => $this->extensions(),
            'ini' => $this->iniSettings(),
            'engine' => $this->engineVersion(),
            'engineFiles' => $this->engineFiles(false),
            'explicit' => $this->explicitIdentity,
        ]));
    }

    public function validationValue(): string
    {
        if ($this->validationValueOverride !== null) {
            return $this->validationValueOverride;
        }

        if ($this->validationValue !== null) {
            return $this->validationValue;
        }

        return $this->validationValue = hash('sha256', serialize([
            'schema' => 1,
            'php' => PHP_VERSION,
            'os' => PHP_OS_FAMILY,
            'sapi' => PHP_SAPI,
            'machine' => php_uname('m'),
            'extensions' => $this->extensions(),
            'ini' => $this->iniSettings(),
            'engine' => $this->engineVersion(),
            'engineFiles' => $this->engineFiles(true),
            'explicit' => $this->explicitIdentity,
        ]));
    }

    /**
     * Process conditions that ordinary test execution cannot change.
     * Engine file contents can change on disk, but they cannot alter code
     * already loaded in this PHP process.
     */
    public function immutableValidationValue(): string
    {
        return hash('sha256', serialize([
            'schema' => 1,
            'php' => PHP_VERSION,
            'os' => PHP_OS_FAMILY,
            'sapi' => PHP_SAPI,
            'machine' => php_uname('m'),
            'extensions' => $this->extensions(),
            'engine' => $this->engineVersion(),
            'engineFiles' => $this->engineFiles(true),
            'explicit' => $this->explicitIdentity,
        ]));
    }

    /**
     * Mutable process-local configuration. This intentionally avoids hashing
     * engine sources again so persistent workers can check drift around cases.
     */
    public function mutableValidationValue(): string
    {
        return hash('sha256', serialize([
            'schema' => 1,
            'ini' => $this->iniSettings(),
        ]));
    }

    /** @return array<string, string> */
    private function extensions(): array
    {
        $extensions = [];

        foreach (get_loaded_extensions() as $extension) {
            $version = phpversion($extension);
            $extensions[$extension] = $version === false ? '' : $version;
        }

        ksort($extensions);

        return $extensions;
    }

    /** @return array<string, mixed> */
    private function iniSettings(): array
    {
        $ini = ini_get_all();

        if (!is_array($ini)) {
            return [];
        }

        ksort($ini);

        return $ini;
    }

    /** @return array<string, string|null> */
    private function engineFiles(bool $portable): array
    {
        $root = str_replace('\\', '/', dirname(__DIR__, 2));
        $paths = [$root . '/bin/kaly-tests'];
        $source = $root . '/src';

        if (is_dir($source)) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
            );

            foreach ($iterator as $file) {
                if (!$file instanceof SplFileInfo || !$file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }

                $paths[] = $file->getPathname();
            }
        }

        sort($paths);
        $hashes = [];
        $hasher = new FileHasher();

        foreach ($paths as $path) {
            $normalized = str_replace('\\', '/', $path);

            if (!$portable) {
                $hashes[$normalized] = $hasher->hashFile($path);
                continue;
            }

            $relative = str_starts_with($normalized, $root . '/')
                ? substr($normalized, strlen($root) + 1)
                : $normalized;
            $identity = 'engine:' . $relative;
            $hashes[$identity] = $hasher->hashFile($path, $identity);
        }

        return $hashes;
    }

    private function engineVersion(): string
    {
        if (!class_exists(InstalledVersions::class)) {
            return 'unknown';
        }

        try {
            if (InstalledVersions::isInstalled('lekoala/kaly-tests')) {
                return InstalledVersions::getPrettyVersion('lekoala/kaly-tests')
                    ?? InstalledVersions::getVersion('lekoala/kaly-tests')
                    ?? 'unknown';
            }
        } catch (Throwable) {
            return 'unknown';
        }

        return 'root';
    }
}
