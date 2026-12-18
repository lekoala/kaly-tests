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
            'toBe' => 'static<TActual&TExpected>',
            'toBeTrue' => 'static<TActual&true>',
            'toBeFalse' => 'static<TActual&false>',
            'toBeNull' => 'static<TActual&null>',
            'toBeInstanceOf' => 'static<TActual&TInstance>',
            'toContain' => 'static<TActual&(string|array<mixed, mixed>)',
            'notToContain' => 'static<TActual&(string|array<mixed, mixed>)',
            'toHaveKey' => 'static<TActual&array<mixed, mixed>>',
            'notToHaveKey' => 'static<TActual&array<mixed, mixed>>',
            'toMatch' => 'static<TActual&string>',
            'toStartWith' => 'static<TActual&string>',
            'toEndWith' => 'static<TActual&string>',
            'toBeGreaterThan' => 'static<TActual&(int|float)>',
            'toBeGreaterThanOrEqual' => 'static<TActual&(int|float)>',
            'toBeLessThan' => 'static<TActual&(int|float)>',
            'toBeLessThanOrEqual' => 'static<TActual&(int|float)>',
            'toBeString' => 'static<TActual&string>',
            'toBeInt' => 'static<TActual&int>',
            'toBeFloat' => 'static<TActual&float>',
            'toBeArray' => 'static<TActual&array<mixed, mixed>>',
            'toBeBool' => 'static<TActual&bool>',
            'toBeFile' => 'static<TActual&non-empty-string>',
            'toBeDirectory' => 'static<TActual&non-empty-string>',
            'toThrow' => 'static<TActual&callable>',
        ];

        foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isConstructor() || $method->class !== Expectation::class) {
                continue;
            }

            $documentation = (string) $method->getDocComment();
            $narrowedType = $narrowedMethods[$method->getName()] ?? null;

            expect($documentation, $method->getName())->toContain('@return $this');

            expect(str_contains($documentation, '@phpstan-this-out '), $method->getName())->toBe($narrowedType !== null);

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
