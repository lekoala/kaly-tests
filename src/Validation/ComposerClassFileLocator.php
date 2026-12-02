<?php

declare(strict_types=1);

namespace Kaly\Tests\Validation;

use Composer\Autoload\ClassLoader;
use ReflectionClass;
use Throwable;

use function class_exists;
use function interface_exists;
use function is_array;
use function is_file;
use function is_string;
use function ltrim;
use function trait_exists;
use function realpath;
use function spl_autoload_functions;
use function str_replace;

/**
 * Locates class files through Composer metadata without invoking the autoloader.
 *
 * `ClassLoader::findFile()` resolves the path but does not include it, so a
 * validation lookup never executes application code as a side effect.
 *
 * @internal
 */
final class ComposerClassFileLocator
{
    public function find(string $class): ?string
    {
        $class = ltrim($class, '\\');
        foreach (spl_autoload_functions() as $loader) {
            if (!is_array($loader) || !$loader[0] instanceof ClassLoader) {
                continue;
            }

            try {
                $file = $loader[0]->findFile($class);
            } catch (Throwable) {
                continue;
            }

            if (!is_string($file)) {
                continue;
            }

            $real = realpath($file);
            $path = $real === false ? $file : $real;

            if (is_file($path) && $this->matchesLoadedFile($class, $path)) {
                return str_replace('\\', '/', $path);
            }
        }

        return null;
    }

    private function matchesLoadedFile(string $class, string $path): bool
    {
        if (!class_exists($class, false) && !interface_exists($class, false) && !trait_exists($class, false)) {
            return true;
        }

        $reflection = new ReflectionClass($class);
        $loadedFile = $reflection->getFileName();

        if (!is_string($loadedFile)) {
            return false;
        }

        $real = realpath($loadedFile);
        $loadedPath = str_replace('\\', '/', $real === false ? $loadedFile : $real);
        $composerPath = str_replace('\\', '/', $path);

        return $loadedPath === $composerPath;
    }
}
