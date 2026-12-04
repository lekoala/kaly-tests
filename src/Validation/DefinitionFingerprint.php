<?php

declare(strict_types=1);

namespace Kaly\Tests\Validation;

use function hash;
use function ksort;
use function serialize;

/** @internal */
final class DefinitionFingerprint
{
    /** @var array<string, string> */
    public readonly array $fileHashes;

    public readonly string $commonHash;

    public readonly ?string $validationInputHash;

    /**
     * @param array<string, string> $fileHashes
     * @param array<string, array{relative: string, physicalPath: string, contentsHash: string}> $dependencyResolutions
     */
    public function __construct(
        array $fileHashes,
        public readonly string $environmentHash,
        array $validationFileHashes = [],
        public readonly ?string $validationEnvironmentHash = null,
        public readonly array $dependencyResolutions = [],
    ) {
        ksort($fileHashes);
        $this->fileHashes = $fileHashes;
        $this->commonHash = hash('sha256', serialize([
            'environment' => $environmentHash,
            'files' => $fileHashes,
        ]));

        if ($validationFileHashes === [] || $validationEnvironmentHash === null) {
            $this->validationInputHash = null;
        } else {
            ksort($validationFileHashes);
            $this->validationInputHash = hash('sha256', serialize([
                'schema' => 1,
                'files' => $validationFileHashes,
            ]));
        }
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
