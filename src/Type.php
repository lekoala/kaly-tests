<?php

declare(strict_types=1);

namespace Kaly\Tests;

use ReflectionClass;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;

use function class_exists;
use function get_debug_type;
use function interface_exists;
use function is_a;
use function is_callable;
use function is_iterable;
use function is_object;
use function strtolower;

/**
 * Type compatibility used by the planner and the resource catalogue.
 *
 * This is engine-owned: the dataset contract must not depend on an external
 * matcher or on zend.assertions.
 *
 * @internal
 */
final class Type
{
    /** @param ReflectionClass<object>|null $scope */
    public static function matches(mixed $value, ?ReflectionType $type, ?ReflectionClass $scope = null): bool
    {
        if ($type === null) {
            return true;
        }

        if ($type instanceof ReflectionUnionType) {
            foreach ($type->getTypes() as $candidate) {
                if (self::matches($value, $candidate, $scope)) {
                    return true;
                }
            }

            return false;
        }

        if ($type instanceof ReflectionIntersectionType) {
            foreach ($type->getTypes() as $candidate) {
                if (!self::matches($value, $candidate, $scope)) {
                    return false;
                }
            }

            return true;
        }

        if (!$type instanceof ReflectionNamedType) {
            return false;
        }

        if ($value === null) {
            return $type->allowsNull();
        }

        if ($type->isBuiltin()) {
            return match ($type->getName()) {
                'mixed' => true,
                'iterable' => is_iterable($value),
                'callable' => is_callable($value),
                'object' => is_object($value),
                'false' => $value === false,
                'true' => $value === true,
                'float' => is_float($value) || is_int($value),
                default => get_debug_type($value) === $type->getName(),
            };
        }

        if (!is_object($value)) {
            return false;
        }

        $class = self::className($type, $scope);

        if (!class_exists($class) && !interface_exists($class)) {
            return false;
        }

        /** @var class-string $class */
        return is_a($value, $class);
    }

    /** @param ReflectionClass<object>|null $scope */
    public static function className(ReflectionNamedType $type, ?ReflectionClass $scope): string
    {
        $name = $type->getName();

        if ($scope === null) {
            return $name;
        }

        $parent = $scope->getParentClass();

        return match (strtolower($name)) {
            'self' => $scope->getName(),
            'parent' => $parent !== false ? $parent->getName() : $name,
            default => $name,
        };
    }

    public static function describe(?ReflectionType $type): string
    {
        return $type === null ? 'mixed' : (string) $type;
    }
}
