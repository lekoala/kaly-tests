<?php

declare(strict_types=1);

namespace Kaly\Tests\Reporting;

use InvalidArgumentException;
use Throwable;

use function fclose;
use function fflush;
use function fopen;
use function fwrite;
use function hrtime;
use function is_resource;
use function json_encode;
use function max;
use function restore_error_handler;
use function set_error_handler;
use function strlen;

use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

/**
 * Incremental public NDJSON event stream owned by the supervisor process.
 *
 * The stream is intentionally independent from the internal worker protocol.
 * A hard process termination can leave it without run:finish; consumers must
 * treat that state as incomplete. Once writing fails, the stream disables
 * itself so observability does not interrupt the validation engine.
 *
 * @internal
 */
final class EventStream
{
    /** @var resource */
    private mixed $handle;

    private int $sequence = 0;

    private readonly int $startedAtNs;

    private bool $active = true;

    private ?string $failure = null;

    public function __construct(
        string $path,
        private readonly string $runId,
    ) {
        $handle = fopen($path, 'wb');

        if (!is_resource($handle)) {
            throw new InvalidArgumentException('Cannot open event stream for writing: ' . $path);
        }

        $this->handle = $handle;
        $this->startedAtNs = (int) hrtime(true);
    }

    /** @param array<string, mixed> $fields */
    public function emit(string $event, array $fields = []): bool
    {
        if (!$this->active) {
            return false;
        }

        set_error_handler(static function (int $severity, string $message): bool {
            throw new InvalidArgumentException($message);
        });

        try {
            $document = [
                'schemaVersion' => 1,
                'runId' => $this->runId,
                'seq' => ++$this->sequence,
                'event' => $event,
                'elapsedMs' => max(0.0, (hrtime(true) - $this->startedAtNs) / 1_000_000),
            ] + $fields;

            $line = json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
            $written = fwrite($this->handle, $line);

            if ($written !== strlen($line)) {
                throw new InvalidArgumentException('Cannot write the complete event stream.');
            }

            if (!fflush($this->handle)) {
                throw new InvalidArgumentException('Cannot flush the event stream.');
            }

            return true;
        } catch (Throwable $error) {
            $this->disable($error->getMessage());

            return false;
        } finally {
            restore_error_handler();
        }
    }

    public function failure(): ?string
    {
        return $this->failure;
    }

    private function disable(string $message): void
    {
        if ($this->failure === null) {
            $this->failure = $message;
        }

        $this->active = false;

        if (is_resource($this->handle)) {
            fclose($this->handle);
        }
    }
}
