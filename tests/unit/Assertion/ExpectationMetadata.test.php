<?php

declare(strict_types=1);

use Kaly\Tests\Assertion\Expectation;

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('Expectation publishes generic actual metadata', function (): void {
        $class = new ReflectionClass(Expectation::class);
        expect((string) $class->getDocComment())->toContain('@template TActual');

        $constructor = $class->getConstructor();
        expect($constructor !== null)->toBeTrue();
        expect((string) $constructor->getDocComment())->toContain('@param TActual $actual');

        foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isConstructor() || $method->class !== Expectation::class) {
                continue;
            }

            expect((string) $method->getDocComment(), $method->getName())->toContain('@return self<TActual>');
        }
    }),

    test('expect publishes generic actual metadata', function (): void {
        $function = new ReflectionFunction('Kaly\Tests\expect');
        $documentation = (string) $function->getDocComment();

        expect($documentation)->toContain('@template TActual');
        expect($documentation)->toContain('@param TActual $actual');
        expect($documentation)->toContain('@return Expectation<TActual>');
    }),
];
