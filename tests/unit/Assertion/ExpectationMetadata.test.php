<?php

declare(strict_types=1);

use Kaly\Tests\Assertion\Assertions;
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
            'toBeTrue' => 'static<TActual&true>',
            'toBeFalse' => 'static<TActual&false>',
            'toBeNull' => 'static<TActual&null>',
            'toBeInstanceOf' => 'static<TInstance&TActual>',
            'toBeString' => 'static<TActual&string>',
            'toBeInt' => 'static<TActual&int>',
            'toBeFloat' => 'static<TActual&float>',
            'toBeArray' => 'static<TActual&array<mixed, mixed>>',
            'toBeBool' => 'static<TActual&bool>',
        ];

        foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isConstructor() || $method->class !== Expectation::class) {
                continue;
            }

            $documentation = (string) $method->getDocComment();
            $narrowedType = $narrowedMethods[$method->getName()] ?? null;
            $hasNarrowingPostcondition = str_contains($documentation, '@phpstan-this-out ');

            if ($method->getName() === 'value') {
                expect($documentation)->toContain('@return TActual');
                expect($hasNarrowingPostcondition)->toBeFalse();
                continue;
            }

            expect($documentation, $method->getName())->toContain('@return $this');
            expect($hasNarrowingPostcondition, $method->getName())->toBe($narrowedType !== null);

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

    test('value returns the encapsulated actual value without an assertion', function (): void {
        $object = new stdClass();
        $before = Assertions::count();
        $value = expect('x')->toBeString()->value();

        expect(Assertions::count())->toBe($before + 1);
        expect($value)->toBe('x');
        expect(expect($object)->value())->toBe($object);
    }),
];
