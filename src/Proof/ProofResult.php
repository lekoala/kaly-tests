<?php

declare(strict_types=1);

namespace Kaly\Tests\Proof;

use function strlen;
use function str_starts_with;
use function substr;

/** @internal Experimental implementation, not part of the public engine surface. */
final class ProofResult
{
    public const string DETECTED = 'detected';
    public const string UNDETECTED = 'undetected';
    public const string INVALID = 'invalid';

    public function __construct(
        public readonly Challenge $challenge,
        public readonly string $status,
        public readonly ?string $witnessId = null,
        public readonly ?string $witnessMessage = null,
        public readonly ?string $detail = null,
    ) {}

    /** @return array<string, mixed> */
    public function document(string $root): array
    {
        return [
            'id' => $this->challenge->id,
            'description' => $this->challenge->label(),
            'file' => self::relativeFile($this->challenge->file, $root),
            'line' => $this->challenge->line,
            'replace' => $this->challenge->replace,
            'with' => $this->challenge->with,
            'status' => $this->status,
            'witness' => $this->witnessId === null ? null : [
                'id' => $this->witnessId,
                'message' => $this->witnessMessage,
            ],
            'detail' => $this->detail,
        ];
    }

    public static function relativeFile(string $file, string $root): string
    {
        $root = $root === '/' ? $root : $root . '/';

        if (str_starts_with($file, $root)) {
            return substr($file, strlen($root));
        }

        return $file;
    }
}
