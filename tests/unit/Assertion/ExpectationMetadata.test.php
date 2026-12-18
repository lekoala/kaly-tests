<?php

declare(strict_types=1);

use Kaly\Tests\Assertion\Expectation;

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('Expectation publishes generic actual and chain narrowing metadata', function (): void {
        $class = new ReflectionClass(Expectation::class);
        expect((string) $class->getDocComment())->toContain('@template-covariant TActual');

        $constructor = $class->getConstructor();
        expect($constructor !== null)->toBeTrue();
        expect((string) $constructor->getDocComment())->toContain('@param TActual $actual');

        $narrowedMethods = [
            'toBeTrue' => 'static<true>',
            'toBeFalse' => 'static<false>',
            'toBeNull' => 'static<null>',
            'toBeInstanceOf' => 'static<TActual&TInstance>',
            'toBeString' => 'static<string>',
            'toBeInt' => 'static<int>',
            'toBeFloat' => 'static<float>',
            'toBeArray' => 'static<array>',
            'toBeBool' => 'static<bool>',
        ];

        foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isConstructor() || $method->class !== Expectation::class) {
                continue;
            }

            $documentation = (string) $method->getDocComment();
            $narrowedType = $narrowedMethods[$method->getName()] ?? null;

            if ($narrowedType === null) {
                expect($documentation, $method->getName())->toContain('@return self<TActual>');
                continue;
            }

            expect($documentation, $method->getName())->toContain('@return $this');
            expect($documentation, $method->getName())->toContain('@phpstan-this-out ' . $narrowedType);
        }

        $instanceDocumentation = (string) $class->getMethod('toBeInstanceOf')->getDocComment();
        expect($instanceDocumentation)->toContain('@template TInstance of object');
        expect($instanceDocumentation)->toContain('@param class-string<TInstance> $class');
    }),

    test('expect publishes generic actual metadata', function (): void {
        $function = new ReflectionFunction('Kaly\Tests\expect');
        $documentation = (string) $function->getDocComment();

        expect($documentation)->toContain('@template TActual');
        expect($documentation)->toContain('@param TActual $actual');
        expect($documentation)->toContain('@return Expectation<TActual>');
    }),
];
