<?php

declare(strict_types=1);

namespace Kaly\Tests\Experiments\ExpensiveValidation;

use RuntimeException;

use function array_map;
use function array_values;
use function count;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function hash;
use function hash_file;
use function hash_init;
use function hash_update;
use function hash_final;
use function hrtime;
use function implode;
use function is_array;
use function is_dir;
use function is_file;
use function is_resource;
use function json_decode;
use function json_encode;
use function mkdir;
use function proc_close;
use function proc_open;
use function rsort;
use function scandir;
use function sort;
use function sprintf;
use function stream_get_contents;
use function usort;

use const JSON_THROW_ON_ERROR;
use const JSON_PRETTY_PRINT;
use const JSON_UNESCAPED_SLASHES;

final class Spike
{
    /** @return array{0: mixed, 1: float} */
    public static function measure(callable $operation): array
    {
        $startedAt = hrtime(true);
        $result = $operation();

        return [$result, (hrtime(true) - $startedAt) / 1_000_000];
    }

    /** @param list<float> $values */
    public static function median(array $values): float
    {
        sort($values);
        $count = count($values);

        if ($count === 0) {
            return 0.0;
        }

        $middle = intdiv($count, 2);

        return $count % 2 === 1
            ? $values[$middle]
            : ($values[$middle - 1] + $values[$middle]) / 2;
    }

    /** @param array<string, mixed> $data */
    public static function writeJson(string $path, array $data): void
    {
        self::ensureDir(dirname($path));
        $contents = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        $temporary = dirname($path) . '/.' . basename($path) . '-' . bin2hex(random_bytes(6)) . '.tmp';
        $written = file_put_contents($temporary, $contents);

        if ($written === false || $written !== strlen($contents)) {
            if (is_file($temporary)) {
                unlink($temporary);
            }

            throw new RuntimeException('Cannot write a complete JSON document: ' . $path);
        }

        if (!rename($temporary, $path)) {
            if (is_file($temporary)) {
                unlink($temporary);
            }

            throw new RuntimeException('Cannot publish JSON document atomically: ' . $path);
        }
    }

    /** @return array<string, mixed> */
    public static function readJson(string $path): array
    {
        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        if (!is_array($decoded)) {
            throw new RuntimeException('Expected a JSON object: ' . $path);
        }

        return $decoded;
    }

    public static function ensureDir(string $path): void
    {
        if (!is_dir($path) && !mkdir($path, 0o777, true) && !is_dir($path)) {
            throw new RuntimeException('Cannot create directory: ' . $path);
        }
    }

    /** @return list<string> */
    public static function filesRecursively(string $root): array
    {
        $files = [];
        $scan = scandir($root);

        if ($scan === false) {
            throw new RuntimeException('Cannot scan directory: ' . $root);
        }

        foreach ($scan as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $root . '/' . $entry;

            if (is_link($path)) {
                if (is_file($path)) {
                    $files[] = $path;
                }

                continue;
            }

            if (is_dir($path)) {
                foreach (self::filesRecursively($path) as $child) {
                    $files[] = $child;
                }
            } elseif (is_file($path)) {
                $files[] = $path;
            }
        }

        usort($files, static fn (string $left, string $right): int => $left <=> $right);

        return $files;
    }

    /**
     * @param list<string> $files
     * @return array{aggregate: string, elements: array<string, string>}
     */
    public static function fingerprintFiles(array $files, string $root): array
    {
        $elements = [];
        $aggregate = hash_init('sha256');

        foreach ($files as $file) {
            $contentsHash = hash_file('sha256', $file);

            if ($contentsHash === false) {
                throw new RuntimeException('Cannot hash file: ' . $file);
            }

            $identity = substr(str_replace('\\', '/', $file), strlen(rtrim(str_replace('\\', '/', $root), '/')) + 1);
            $elements[$identity] = $contentsHash;
            hash_update($aggregate, $identity . "\0" . $contentsHash . "\0");
        }

        return ['aggregate' => hash_final($aggregate), 'elements' => $elements];
    }

    /** @param array<string, mixed> $payload */
    public static function stableHash(array $payload): string
    {
        return hash('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * @return array{stdout: string, stderr: string, exitCode: int, durationMs: float}
     */
    public static function shell(string $command, ?string $stdin = null): array
    {
        $startedAt = hrtime(true);
        $process = proc_open(
            ['bash', '-o', 'pipefail', '-c', $command],
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
        );

        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start shell command: ' . $command);
        }

        if ($stdin !== null) {
            fwrite($pipes[0], $stdin);
        }
        fclose($pipes[0]);

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        return [
            'stdout' => $stdout,
            'stderr' => $stderr,
            'exitCode' => $exitCode,
            'durationMs' => (hrtime(true) - $startedAt) / 1_000_000,
        ];
    }

    /** @return array{stdout: string, stderr: string, durationMs: float} */
    public static function mustShell(string $command, ?string $stdin = null): array
    {
        $result = self::shell($command, $stdin);

        if ($result['exitCode'] !== 0) {
            throw new RuntimeException(sprintf(
                "Command failed (%d): %s\n%s",
                $result['exitCode'],
                $command,
                $result['stderr'] !== '' ? $result['stderr'] : $result['stdout'],
            ));
        }

        return $result;
    }

    /** @param list<float> $values @return array<string, float> */
    public static function stats(array $values): array
    {
        rsort($values);

        return [
            'median' => self::median($values),
            'min' => $values[count($values) - 1] ?? 0.0,
            'max' => $values[0] ?? 0.0,
        ];
    }
}
