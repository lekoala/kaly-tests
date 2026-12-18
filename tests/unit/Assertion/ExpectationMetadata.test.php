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
            'toBe' => 'static<TExpected>',
            'toBeTrue' => 'static<true>',
            'toBeFalse' => 'static<false>',
            'toBeNull' => 'static<null>',
            'toBeInstanceOf' => 'static<TActual&TInstance>',
            'toBeEmpty' => 'static<string|array<mixed, mixed>|Countable>',
            'notToBeEmpty' => 'static<string|array<mixed, mixed>|Countable>',
            'toHaveCount' => 'static<array<mixed, mixed>|Countable>',
            'toContain' => 'static<string|array<mixed, mixed>>',
            'notToContain' => 'static<string|array<mixed, mixed>>',
            'toHaveKey' => 'static<array<mixed, mixed>>',
            'notToHaveKey' => 'static<array<mixed, mixed>>',
            'toMatch' => 'static<string>',
            'toStartWith' => 'static<string>',
            'toEndWith' => 'static<string>',
            'toBeGreaterThan' => 'static<int|float>',
            'toBeGreaterThanOrEqual' => 'static<int|float>',
            'toBeLessThan' => 'static<int|float>',
            'toBeLessThanOrEqual' => 'static<int|float>',
            'toBeString' => 'static<string>',
            'toBeInt' => 'static<int>',
            'toBeFloat' => 'static<float>',
            'toBeArray' => 'static<array<mixed, mixed>>',
            'toBeBool' => 'static<bool>',
            'toBeFile' => 'static<non-empty-string>',
            'toBeDirectory' => 'static<non-empty-string>',
            'toThrow' => 'static<callable>',
        ];

        foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isConstructor() || $method->class !== Expectation::class) {
                continue;
            }

            $documentation = (string) $method->getDocComment();
            $narrowedType = $narrowedMethods[$method->getName()] ?? null;

            expect($documentation, $method->getName())->toContain('@return $this');

            if ($narrowedType !== null) {
                expect($documentation, $method->getName())->toContain('@phpstan-this-out ' . $narrowedType);
            }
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
