<?php

declare(strict_types=1);

use Kaly\Tests\Assertion\AssertionFailure;
use Kaly\Tests\Assertion\Assertions;

use function Kaly\Tests\ensure;
use function Kaly\Tests\expect;
use function Kaly\Tests\test;

return [
    test('ensure publishes its condition assertion metadata', function (): void {
        $function = new ReflectionFunction('Kaly\\Tests\\ensure');
        $documentation = (string) $function->getDocComment();

        expect($documentation)->toContain('@phpstan-assert true $condition');
    }),

    test('assertion failure metadata is public but not externally writable', function (): void {
        foreach (['reason', 'callerFile', 'callerLine'] as $name) {
            $property = new ReflectionProperty(AssertionFailure::class, $name);

            expect($property->isPublic(), $name)->toBeTrue();
            expect($property->isPrivateSet(), $name)->toBeTrue();
            expect($property->isReadOnly(), $name)->toBeTrue();
        }
    }),

    test('a passing ensure counts as one assertion and does not throw', function (): void {
        $before = Assertions::count();
        ensure(true, 'must never appear');

        expect(Assertions::count())->toBe($before + 1);
    }),

    test('a failing ensure raises an assertion failure with the default reason', function (): void {
        $before = Assertions::count();
        $caught = false;

        try {
            ensure(false);
        } catch (AssertionFailure $failure) {
            $caught = true;
            $countAfterEnsure = Assertions::count();
            expect($countAfterEnsure)->toBe($before + 1);
            expect($failure->reason)->toBe('Expected condition to be true.');
        }

        expect($caught)->toBeTrue();
    }),

    test('a failing ensure uses the custom message as its reason', function (): void {
        $caught = false;

        try {
            ensure(false, 'Booking must succeed');
        } catch (AssertionFailure $failure) {
            $caught = true;
            expect($failure->reason)->toBe('Booking must succeed');
        }

        expect($caught)->toBeTrue();
    }),

    test('an ensure failure points at the calling line', function (): void {
        try {
            $line = __LINE__ + 1;
            ensure(1 > 2);
            expect(false)->toBeTrue();
        } catch (AssertionFailure $failure) {
            expect($failure->callerLine)->toBe($line);
            expect($failure->callerFile)->toBe(__FILE__);
        }
    }),
];
