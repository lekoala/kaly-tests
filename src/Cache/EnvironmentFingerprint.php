<?php

declare(strict_types=1);

namespace Kaly\Tests\Cache;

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

use const PHP_BINARY;
use const PHP_OS_FAMILY;
use const PHP_SAPI;
use const PHP_VERSION;

/**
 * Conservative local execution-environment fingerprint.
 *
 * Including every ini value is deliberately over-selective: a cache is an
 * optimization, while an unnecessary miss is safe and an incorrect hit is not.
 *
 * @internal
 */
final class EnvironmentFingerprint
{
    private ?string $value = null;

    public function value(): string
    {
        if ($this->value !== null) {
            return $this->value;
        }

        $extensions = [];

        foreach (get_loaded_extensions() as $extension) {
            $version = phpversion($extension);
            $extensions[$extension] = $version === false ? '' : $version;
        }

        ksort($extensions);
        $ini = ini_get_all();

        if (!is_array($ini)) {
            $ini = [];
        }

        ksort($ini);

        return $this->value = hash('sha256', serialize([
            'php' => PHP_VERSION,
            'binary' => PHP_BINARY,
            'os' => PHP_OS_FAMILY,
            'sapi' => PHP_SAPI,
            'machine' => php_uname('m'),
            'extensions' => $extensions,
            'ini' => $ini,
            'engine' => $this->engineVersion(),
            'engineFiles' => $this->engineFiles(),
        ]));
    }


    /** @return array<string, string|null> */
    private function engineFiles(): array
    {
        $root = dirname(__DIR__, 2);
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
            $hashes[$normalized] = $hasher->hashFile($path);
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
