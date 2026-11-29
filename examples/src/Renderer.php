<?php

declare(strict_types=1);

namespace Kaly\Tests\Examples;

use RuntimeException;
use Throwable;

use function extract;
use function is_file;
use function ob_end_clean;
use function ob_get_clean;
use function ob_start;

use const EXTR_SKIP;

final class Renderer
{
    public function __construct(
        private readonly string $templateDirectory = __DIR__ . '/../templates',
    ) {}

    /** @param array<string, mixed> $data */
    public function render(string $template, array $data): string
    {
        $path = $this->templateDirectory . '/' . $template . '.php';

        if (!is_file($path)) {
            throw new RuntimeException('Template not found: ' . $path);
        }

        extract($data, EXTR_SKIP);

        ob_start();

        try {
            include $path;
        } catch (Throwable $exception) {
            ob_end_clean();

            throw $exception;
        }

        return (string) ob_get_clean();
    }
}
