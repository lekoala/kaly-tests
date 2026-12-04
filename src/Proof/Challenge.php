<?php

declare(strict_types=1);

namespace Kaly\Tests\Proof;

use InvalidArgumentException;

use function is_int;
use function strlen;
use function strpos;
use function substr;
use function substr_replace;

/**
 * One single-file, single-replacement behavioral challenge.
 *
 * @internal Experimental implementation, not part of the public engine surface.
 */
final class Challenge
{
    /**
     * @param list<string>|null $args Runner arguments overriding the command-wide arguments
     */
    public function __construct(
        public readonly string $id,
        public readonly string $file,
        public readonly string $replace,
        public readonly string $with,
        public readonly ?int $position = null,
        public readonly ?int $line = null,
        public readonly ?string $description = null,
        public readonly ?array $args = null,
    ) {
        if ($id === '') {
            throw new InvalidArgumentException('A proof challenge requires a non-empty id.');
        }

        if ($file === '') {
            throw new InvalidArgumentException('Proof challenge ' . $id . ' requires a file.');
        }

        if ($replace === '') {
            throw new InvalidArgumentException('Proof challenge ' . $id . ' requires a non-empty replacement target.');
        }

        if ($replace === $with) {
            throw new InvalidArgumentException('Proof challenge ' . $id . ' must change the source.');
        }

        if ($position !== null && $position < 0) {
            throw new InvalidArgumentException('Proof challenge ' . $id . ' has a negative source position.');
        }
    }

    /** @return array{position: non-negative-int, length: non-negative-int} */
    public function locate(string $source): array
    {
        $length = strlen($this->replace);

        if ($this->position !== null) {
            if ($this->position < 0) {
                throw new InvalidArgumentException('Proof challenge ' . $this->id . ' has a negative source position.');
            }

            if (substr($source, $this->position, $length) !== $this->replace) {
                throw new InvalidArgumentException(
                    'Proof challenge ' . $this->id . ' does not match the source at its recorded position.',
                );
            }

            return ['position' => $this->position, 'length' => $length];
        }

        $first = strpos($source, $this->replace);

        if (!is_int($first)) {
            throw new InvalidArgumentException(
                'Proof challenge ' . $this->id . ' target was not found in ' . $this->file . '.',
            );
        }

        if (strpos($source, $this->replace, $first + 1) !== false) {
            throw new InvalidArgumentException(
                'Proof challenge ' . $this->id . ' target is not unique in ' . $this->file . '.',
            );
        }

        return ['position' => $first, 'length' => $length];
    }

    public function applyTo(string $source): string
    {
        $location = $this->locate($source);

        return substr_replace(
            $source,
            $this->with,
            $location['position'],
            $location['length'],
        );
    }

    public function label(): string
    {
        return $this->description ?? $this->id;
    }
}
