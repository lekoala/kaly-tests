<?php

declare(strict_types=1);

namespace Kaly\Tests\Assertion;

use Psr\Http\Message\ResponseInterface;
use stdClass;
use Throwable;
use UnexpectedValueException;

use function array_is_list;
use function get_object_vars;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function json_last_error;
use function ksort;
use function spl_object_id;
use function sprintf;
use function str_contains;
use function strlen;
use function substr;

use const JSON_ERROR_NONE;
use const JSON_PRESERVE_ZERO_FRACTION;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Fluent assertions for any PSR-7 response implementation.
 *
 * Each public method is exactly one assertion, including stream and JSON
 * decoding failures.
 */
final class ResponseExpectation
{
    private const JSON_MAX_DEPTH = 512;
    private const JSON_MESSAGE_MAX_LENGTH = 240;

    public function __construct(
        private readonly ResponseInterface $response,
        private readonly string $context = '',
    ) {}

    public function toHaveStatus(int $expected): self
    {
        Assertions::increment();
        $actual = $this->response->getStatusCode();

        if ($actual !== $expected) {
            $this->fail(sprintf('Expected response status %d, got %d.', $expected, $actual));
        }

        return $this;
    }

    public function toHaveHeader(string $name, string $expected): self
    {
        Assertions::increment();

        if (!$this->response->hasHeader($name)) {
            $this->fail(sprintf('Expected response header %s to be %s, but it is missing.', $name, Export::value($expected)));
        }

        $actual = $this->response->getHeaderLine($name);

        if ($actual !== $expected) {
            $this->fail(sprintf(
                'Expected response header %s to be %s, got %s.',
                $name,
                Export::value($expected),
                Export::value($actual),
            ));
        }

        return $this;
    }

    public function notToHaveHeader(string $name): self
    {
        Assertions::increment();

        if ($this->response->hasHeader($name)) {
            $this->fail(sprintf(
                'Expected response header %s to be absent, got %s.',
                $name,
                Export::value($this->response->getHeaderLine($name)),
            ));
        }

        return $this;
    }

    public function toHaveLocation(string $expected): self
    {
        Assertions::increment();

        if (!$this->response->hasHeader('Location')) {
            $this->fail(sprintf('Expected response Location header to be %s, but it is missing.', Export::value($expected)));
        }

        $actual = $this->response->getHeaderLine('Location');

        if ($actual !== $expected) {
            $this->fail(sprintf('Expected response Location header to be %s, got %s.', Export::value($expected), Export::value($actual)));
        }

        return $this;
    }

    public function toHaveBody(string $expected): self
    {
        Assertions::increment();
        $actual = $this->readBody();

        if ($actual !== $expected) {
            $this->fail(sprintf('Expected response body %s, got %s.', Export::value($expected), Export::value($actual)));
        }

        return $this;
    }

    public function toHaveBodyContaining(string $expected): self
    {
        Assertions::increment();
        $actual = $this->readBody();

        if (!str_contains($actual, $expected)) {
            $this->fail(sprintf('Expected response body to contain %s. Actual: %s', Export::value($expected), Export::value($actual)));
        }

        return $this;
    }

    public function toHaveJson(mixed $expected): self
    {
        Assertions::increment();
        $body = $this->readBody();
        $decoded = json_decode($body, false, self::JSON_MAX_DEPTH);

        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->fail('Expected response body to contain valid JSON.');
        }

        try {
            $actualStructure = $this->jsonStructure($decoded);
            $expectedStructure = $this->jsonStructure($expected);
        } catch (UnexpectedValueException $exception) {
            $this->fail($exception->getMessage(), $exception);
        }

        if ($actualStructure !== $expectedStructure) {
            $this->fail(sprintf(
                'Expected JSON response %s, got %s.',
                $this->exportJson($expected),
                $this->exportJson($decoded),
            ));
        }

        return $this;
    }

    /**
     * Assert that the JSON response contains the expected subset.
     *
     * Objects are recursive subsets: extra actual properties are allowed.
     * Lists are strict: same length, same order, and each item is matched
     * recursively. Scalars and null use strict identity, including their type.
     * An empty JSON object is not an empty JSON array.
     */
    public function toHaveJsonSubset(mixed $expected): self
    {
        Assertions::increment();
        $body = $this->readBody();
        $decoded = json_decode($body, false, self::JSON_MAX_DEPTH);

        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->fail('Expected response body to contain valid JSON.');
        }

        try {
            $this->assertJsonSubset($decoded, $expected, '$');
        } catch (UnexpectedValueException $exception) {
            $this->fail($exception->getMessage(), $exception);
        }

        return $this;
    }

    /**
     * @param array<int, true> $expectedObjectPath Object ids on the current expected-value branch
     */
    private function assertJsonSubset(mixed $actual, mixed $expected, string $path, int $depth = 0, array $expectedObjectPath = []): void
    {
        if ($depth >= self::JSON_MAX_DEPTH) {
            throw new UnexpectedValueException('toHaveJsonSubset() supports JSON-compatible structures up to 512 levels deep.');
        }

        $object = $expected instanceof stdClass || (is_array($expected) && !array_is_list($expected));

        if ($object) {
            if ($expected instanceof stdClass) {
                $objectId = spl_object_id($expected);

                if (isset($expectedObjectPath[$objectId])) {
                    throw new UnexpectedValueException('toHaveJsonSubset() cannot compare recursive object structures.');
                }

                $expectedObjectPath[$objectId] = true;
            }

            $properties = $expected instanceof stdClass ? get_object_vars($expected) : $expected;

            if (!$actual instanceof stdClass) {
                throw new UnexpectedValueException(sprintf(
                    'Expected a JSON object at %s, got %s.',
                    $path,
                    $this->exportJson($actual),
                ));
            }

            $actualProperties = get_object_vars($actual);
            foreach ($properties as $key => $value) {
                $key = (string) $key;
                $child = $path . '.' . $key;
                if (!array_key_exists($key, $actualProperties)) {
                    throw new UnexpectedValueException(sprintf('Expected JSON property %s to exist.', $child));
                }
                $this->assertJsonSubset($actualProperties[$key], $value, $child, $depth + 1, $expectedObjectPath);
            }

            return;
        }

        if (is_array($expected)) {
            if (!is_array($actual) || !array_is_list($actual)) {
                throw new UnexpectedValueException(sprintf(
                    'Expected a JSON list at %s, got %s.',
                    $path,
                    $this->exportJson($actual),
                ));
            }

            if (count($actual) !== count($expected)) {
                throw new UnexpectedValueException(sprintf(
                    'Expected JSON list %s to have %d items, got %d.',
                    $path,
                    count($expected),
                    count($actual),
                ));
            }

            foreach ($expected as $index => $value) {
                $this->assertJsonSubset($actual[$index], $value, $path . '.' . $index, $depth + 1, $expectedObjectPath);
            }

            return;
        }

        if ($expected === null || is_bool($expected) || is_int($expected) || is_float($expected) || is_string($expected)) {
            if ($actual !== $expected) {
                throw new UnexpectedValueException(sprintf(
                    'Expected JSON value at %s to be %s, got %s.',
                    $path,
                    $this->exportJson($expected),
                    $this->exportJson($actual),
                ));
            }

            return;
        }

        throw new UnexpectedValueException(
            'toHaveJsonSubset() expects a JSON-compatible scalar, array, stdClass or null value.',
        );
    }

    private function readBody(): string
    {
        $stream = $this->response->getBody();

        if (!$stream->isSeekable()) {
            $this->fail('Response body stream must be seekable so assertions can read it without consuming it.');
        }

        try {
            $position = $stream->tell();
        } catch (Throwable $exception) {
            $this->fail('Response body stream position could not be read.', $exception);
        }

        try {
            $stream->rewind();
            $contents = $stream->getContents();
        } catch (Throwable $exception) {
            $restored = true;

            try {
                $stream->seek($position);
            } catch (Throwable) {
                $restored = false;
            }

            $reason = $restored
                ? 'Response body stream could not be read while preserving its position.'
                : 'Response body stream could not be read, and its original position could not be restored.';
            $this->fail($reason, $exception);
        }

        try {
            $stream->seek($position);
        } catch (Throwable $exception) {
            $this->fail('Response body stream position could not be restored.', $exception);
        }

        return $contents;
    }

    /**
     * @param array<int, true> $objectPath Object ids on the current value branch
     * @return array{0: string, 1: mixed}
     */
    private function jsonStructure(mixed $value, int $depth = 0, array $objectPath = []): array
    {
        if ($value instanceof stdClass) {
            $this->assertJsonDepth($depth);
            $objectId = spl_object_id($value);

            if (isset($objectPath[$objectId])) {
                throw new UnexpectedValueException('toHaveJson() cannot compare recursive object structures.');
            }

            $objectPath[$objectId] = true;

            return ['object', $this->jsonObjectStructure(get_object_vars($value), $depth + 1, $objectPath)];
        }

        if (is_array($value)) {
            $this->assertJsonDepth($depth);

            if (array_is_list($value)) {
                $items = [];

                foreach ($value as $item) {
                    $items[] = $this->jsonStructure($item, $depth + 1, $objectPath);
                }

                return ['list', $items];
            }

            return ['object', $this->jsonObjectStructure($value, $depth + 1, $objectPath)];
        }

        if ($value === null || is_bool($value) || is_int($value) || is_float($value) || is_string($value)) {
            return ['scalar', $value];
        }

        throw new UnexpectedValueException('toHaveJson() expects a JSON-compatible scalar, array, stdClass or null value.');
    }

    /**
     * @param array<array-key, mixed> $properties
     * @param array<int, true> $objectPath
     * @return array<string, mixed>
     */
    private function jsonObjectStructure(array $properties, int $depth, array $objectPath): array
    {
        $normalized = [];

        foreach ($properties as $key => $value) {
            $normalized[(string) $key] = $this->jsonStructure($value, $depth, $objectPath);
        }

        ksort($normalized, SORT_STRING);

        return $normalized;
    }

    private function assertJsonDepth(int $depth): void
    {
        if ($depth >= self::JSON_MAX_DEPTH) {
            throw new UnexpectedValueException('toHaveJson() supports JSON-compatible structures up to 512 levels deep.');
        }
    }

    private function exportJson(mixed $value): string
    {
        $encoded = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

        if ($encoded === false) {
            return Export::value($value);
        }

        if (strlen($encoded) <= self::JSON_MESSAGE_MAX_LENGTH) {
            return $encoded;
        }

        return substr($encoded, 0, self::JSON_MESSAGE_MAX_LENGTH - 3) . '...';
    }

    private function fail(string $reason, ?Throwable $previous = null): never
    {
        throw new AssertionFailure($reason, $this->context, $previous);
    }
}
