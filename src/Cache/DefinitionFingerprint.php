<?php

declare(strict_types=1);

namespace Kaly\Tests\Cache;

use function hash;
use function ksort;
use function serialize;

/** @internal */
final class DefinitionFingerprint
{
    /** @var array<string, string> */
    public readonly array $fileHashes;

    public readonly string $commonHash;

    /** @param array<string, string> $fileHashes */
    public function __construct(
        array $fileHashes,
        public readonly string $environmentHash,
    ) {
        ksort($fileHashes);
        $this->fileHashes = $fileHashes;
        $this->commonHash = hash('sha256', serialize([
            'environment' => $environmentHash,
            'files' => $fileHashes,
        ]));
    }

    public function inputsUnchanged(FileHasher $hasher): bool
    {
        foreach ($this->fileHashes as $path => $expected) {
            if ($hasher->hashFile($path) !== $expected) {
                return false;
            }
        }

        return true;
    }
}
