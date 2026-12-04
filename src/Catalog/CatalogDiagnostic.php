<?php

declare(strict_types=1);

namespace Kaly\Tests\Catalog;

use function sprintf;

/** @internal */
final class CatalogDiagnostic
{
    public function __construct(
        public readonly string $type,
        public readonly string $message,
        public readonly ?string $file = null,
        public readonly ?int $line = null,
    ) {}

    public function format(): string
    {
        $location = '';

        if ($this->file !== null) {
            $location = $this->file . ($this->line === null ? '' : ':' . $this->line) . ': ';
        }

        return sprintf('%s%s', $location, $this->message);
    }

    /** @return array{type: string, message: string, file: ?string, line: ?int} */
    public function document(): array
    {
        return [
            'type' => $this->type,
            'message' => $this->message,
            'file' => $this->file,
            'line' => $this->line,
        ];
    }
}
