<?php

declare(strict_types=1);

namespace Kaly\Tests\Planning;

use Kaly\Tests\Definition\DiscoveredTest;
use Kaly\Tests\Resource\ResourceDefinitions;
use Kaly\Tests\Resource\RunContext;
use Kaly\Tests\Resource\Scope;
use Kaly\Tests\Resource\WorkerContext;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use ReflectionFunction;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionType;
use ReflectionUnionType;

use function array_key_exists;
use function array_keys;
use function array_map;
use function count;
use function get_debug_type;
use function implode;
use function is_int;
use function is_string;
use function sprintf;
use function strcasecmp;

/**
 * Turns discovered definitions into an execution plan.
 *
 * The planner owns the test-specific contract: signature interpretation,
 * dataset/resource split, pre-acquisition validation, transitive resource
 * closure and cycle detection. Kaly DI resolves a single invocation; it cannot
 * express "this parameter is data for every case and that one is a resource".
 * The overlap with kaly-di's argument validation is deliberate and bounded:
 * kaly-di's matcher is @internal, and dataset values must be checked before any
 * factory is acquired.
 *
 * The planner owns the restrictive contract: every callback parameter is
 * either supplied by every dataset case, or resolved as a registered resource.
 * Nothing falls back to a default, null, union or container lookup.
 *
 * @internal
 */
final class Planner
{
    public function __construct(private readonly ResourceDefinitions $resources) {}

    /** @param list<DiscoveredTest> $tests */
    public function planAll(array $tests): PlanningResult
    {
        $plans = [];
        $errors = [];
        /** @var array<string, true> $caseIds */
        $caseIds = [];

        foreach ($tests as $test) {
            try {
                $plan = $this->plan($test);
            } catch (PlanningError $exception) {
                $errors[] = ['id' => $test->id, 'message' => $exception->getMessage()];

                continue;
            }

            $duplicate = null;
            $planCaseIds = [];

            foreach ($plan->cases as $case) {
                if (isset($caseIds[$case->id]) || isset($planCaseIds[$case->id])) {
                    $duplicate = $case->id;

                    break;
                }

                $planCaseIds[$case->id] = true;
            }

            if ($duplicate !== null) {
                // Two final identities must never collide in one plan.
                // Refuse the later definition before anything is executed.
                $errors[] = [
                    'id' => $test->id,
                    'message' => sprintf(
                        'Case id "%s" is declared more than once in the plan; rename the test or the dataset case.',
                        $duplicate,
                    ),
                ];

                continue;
            }

            foreach ($planCaseIds as $id => $_) {
                $caseIds[$id] = true;
            }

            $plans[] = $plan;
        }

        return new PlanningResult($plans, $errors);
    }

    public function plan(DiscoveredTest $test): TestPlan
    {
        $definition = $test->definition;
        $reflection = $definition->reflection();
        /** @var list<ReflectionParameter> $parameters */
        $parameters = $reflection->getParameters();
        $scope = $definition->reflectionScope();

        if ($definition->isMethod()) {
            $this->assertInstantiableTestClass($definition->testClass(), $test->id);
        }

        foreach ($parameters as $parameter) {
            if ($parameter->isVariadic()) {
                throw new PlanningError(sprintf(
                    'Test "%s" declares a variadic parameter $%s; variadics are not supported.',
                    $test->id,
                    $parameter->getName(),
                ));
            }

            if ($parameter->isPassedByReference()) {
                throw new PlanningError(sprintf(
                    'Test "%s" declares a by-reference parameter $%s; by-reference parameters are not supported.',
                    $test->id,
                    $parameter->getName(),
                ));
            }
        }

        $cases = $definition->hasCases()
            ? $definition->cases()
            : [['name' => null, 'arguments' => []]];

        /** @var list<array<string, mixed>> $provided */
        $provided = [];
        /** @var array<string, int> $seen */
        $seen = [];

        foreach ($cases as $index => $case) {
            $values = $this->normalizeRow($parameters, $case['arguments'], $test->id);
            $provided[$index] = $values;

            foreach (array_keys($values) as $name) {
                $seen[$name] = ($seen[$name] ?? 0) + 1;
            }
        }

        $caseCount = count($cases);
        /** @var array<string, ReflectionParameter> $datasetParameters */
        $datasetParameters = [];
        /** @var array<string, ReflectionParameter> $resourceParameters */
        $resourceParameters = [];

        foreach ($parameters as $parameter) {
            $name = $parameter->getName();
            $count = $seen[$name] ?? 0;

            if ($count === 0) {
                $resourceParameters[$name] = $parameter;
                continue;
            }

            if ($count !== $caseCount) {
                throw new PlanningError(sprintf(
                    'Parameter $%s of "%s" is provided by %d of %d dataset cases. Provide it in every case or in none.',
                    $name,
                    $test->id,
                    $count,
                    $caseCount,
                ));
            }

            $datasetParameters[$name] = $parameter;
        }

        /** @var array<string, string> $resourceClasses */
        $resourceClasses = [];

        foreach ($resourceParameters as $parameter) {
            $resourceClasses[$parameter->getName()] = $this->resourceClassFor($parameter, $scope, $test->id);
        }

        /** @var array<string, true> $allowed */
        $allowed = [];
        /** @var array<string, true> $tags */
        $tags = [];
        $visiting = [];

        foreach ($resourceClasses as $class) {
            $this->collectResource($class, $visiting, $allowed, $tags, $test->id);
        }

        $casePlans = [];
        $caseIds = [];

        foreach ($cases as $index => $case) {
            $caseId = $definition->hasCases()
                ? $test->id . '::' . ($case['name'] ?? '#' . ($index + 1))
                : $test->id;

            if (isset($caseIds[$caseId])) {
                throw new PlanningError(sprintf('Duplicate case id "%s" in "%s".', $caseId, $test->id));
            }

            $caseIds[$caseId] = true;
            $arguments = [];

            foreach ($parameters as $parameter) {
                $name = $parameter->getName();

                if (isset($datasetParameters[$name])) {
                    $value = $provided[$index][$name];
                    $this->assertDatasetValue($parameter, $scope, $value, $caseId, $test->id);
                    $arguments[] = new ArgumentPlan($name, false, $value);

                    continue;
                }

                $arguments[] = new ArgumentPlan($name, true, $resourceClasses[$name]);
            }

            $casePlans[] = new CasePlan(
                $caseId,
                $arguments,
                array_keys($allowed),
                array_keys($tags),
            );
        }

        return new TestPlan(
            $test->id,
            $test->file,
            $definition,
            $casePlans,
            $definition->skipReason(),
        );
    }

    /** @param class-string|null $className */
    private function assertInstantiableTestClass(?string $className, string $testId): void
    {
        if ($className === null) {
            throw new PlanningError(sprintf('Class-based test "%s" is missing its class metadata.', $testId));
        }

        $class = new ReflectionClass($className);

        if (!$class->isInstantiable()) {
            throw new PlanningError(sprintf(
                'Class-based test "%s" must be instantiable; "%s" is abstract or not a concrete class.',
                $testId,
                $className,
            ));
        }

        $constructor = $class->getConstructor();

        if ($constructor === null) {
            return;
        }

        foreach ($constructor->getParameters() as $parameter) {
            if (!$parameter->isOptional()) {
                throw new PlanningError(sprintf(
                    'Class-based test "%s" requires constructor parameter $%s. Constructor injection is not supported; declare resources on the test method.',
                    $testId,
                    $parameter->getName(),
                ));
            }
        }
    }

    /**
     * @param list<ReflectionParameter> $parameters
     * @param array<int|string, mixed> $row
     * @return array<string, mixed>
     */
    private function normalizeRow(array $parameters, array $row, string $testId): array
    {
        $names = array_map(static fn (ReflectionParameter $parameter): string => $parameter->getName(), $parameters);
        $byName = [];

        foreach ($names as $index => $name) {
            $byName[$name] = $index;
        }

        $values = [];

        foreach ($row as $key => $value) {
            if (is_string($key)) {
                if (!array_key_exists($key, $byName)) {
                    throw new PlanningError(sprintf(
                        'Dataset for "%s" has an unknown named argument $%s. Available parameters: %s.',
                        $testId,
                        $key,
                        implode(', ', array_map(static fn (string $name): string => '$' . $name, $names)),
                    ));
                }

                $name = $key;
            } else {
                if (!array_key_exists($key, $parameters)) {
                    throw new PlanningError(sprintf(
                        'Dataset for "%s" has a surplus positional value at index %d.',
                        $testId,
                        $key,
                    ));
                }

                $name = $parameters[$key]->getName();
            }

            if (array_key_exists($name, $values)) {
                throw new PlanningError(sprintf(
                    'Parameter $%s of "%s" is provided twice in the same dataset row.',
                    $name,
                    $testId,
                ));
            }

            $values[$name] = $value;
        }

        return $values;
    }

    private function assertDatasetValue(
        ReflectionParameter $parameter,
        ?ReflectionClass $scope,
        mixed $value,
        string $caseId,
        string $testId,
    ): void {
        $name = $parameter->getName();
        $type = $parameter->getType();
        $className = $this->singleClassName($type, $scope);

        if ($className !== null && ($this->resources->has($className) || $this->isRuntimeContext($className))) {
            throw new PlanningError(sprintf(
                'Parameter $%s of "%s" is provided by the dataset, but "%s" is a registered resource. '
                . 'A parameter is either scenario data or a resource.',
                $name,
                $testId,
                $className,
            ));
        }

        if (!Type::matches($value, $type, $scope)) {
            throw new PlanningError(sprintf(
                'Dataset value for $%s in "%s" does not match %s; got %s.',
                $name,
                $caseId,
                Type::describe($type),
                get_debug_type($value),
            ));
        }
    }

    private function resourceClassFor(
        ReflectionParameter $parameter,
        ?ReflectionClass $scope,
        string $testId,
    ): string {
        $name = $parameter->getName();
        $type = $parameter->getType();

        if ($type === null) {
            throw new PlanningError(sprintf(
                'Parameter $%s of "%s" has no type and is not provided by the dataset.',
                $name,
                $testId,
            ));
        }

        if ($type instanceof ReflectionUnionType || $type instanceof ReflectionIntersectionType) {
            throw new PlanningError(sprintf(
                'Parameter $%s of "%s" has an ambiguous type %s and is not provided by the dataset.',
                $name,
                $testId,
                Type::describe($type),
            ));
        }

        if ($type->isBuiltin()) {
            throw new PlanningError(sprintf(
                'Parameter $%s of "%s" is builtin (%s) and is not provided by the dataset.',
                $name,
                $testId,
                Type::describe($type),
            ));
        }

        if ($parameter->isDefaultValueAvailable()) {
            throw new PlanningError(sprintf(
                'Parameter $%s of "%s" has a default value. A resource parameter must be required: no implicit fallback.',
                $name,
                $testId,
            ));
        }

        if ($type->allowsNull()) {
            throw new PlanningError(sprintf(
                'Parameter $%s of "%s" is nullable. A resource parameter must be required: no implicit null fallback.',
                $name,
                $testId,
            ));
        }

        $className = Type::className($type, $scope);

        if (strcasecmp($className, ContainerInterface::class) === 0) {
            throw new PlanningError(sprintf(
                'Parameter $%s of "%s" requests the container itself. Injecting ContainerInterface is refused.',
                $name,
                $testId,
            ));
        }

        if (!$this->resources->has($className) && !$this->isRuntimeContext($className)) {
            throw new PlanningError(sprintf(
                'Parameter $%s of "%s" has type %s, which is not a registered resource.',
                $name,
                $testId,
                $className,
            ));
        }

        return $className;
    }

    /**
     * @param array<string, true> $visiting
     * @param array<string, true> $allowed
     * @param array<string, true> $tags
     */
    private function collectResource(
        string $id,
        array &$visiting,
        array &$allowed,
        array &$tags,
        string $testId,
    ): void {
        if (isset($visiting[$id])) {
            throw new PlanningError(sprintf(
                'Circular resource dependency in "%s": %s -> %s.',
                $testId,
                implode(' -> ', array_keys($visiting)),
                $id,
            ));
        }

        if (isset($allowed[$id])) {
            return;
        }

        if ($this->isRuntimeContext($id)) {
            $allowed[$id] = true;

            return;
        }

        if (!$this->resources->has($id)) {
            throw new PlanningError(sprintf('Resource "%s" is not registered.', $id));
        }

        $visiting[$id] = true;
        $factory = $this->resources->factoryFor($id);
        $reflection = new ReflectionFunction($factory);
        $scope = $reflection->getClosureScopeClass();

        foreach ($reflection->getParameters() as $parameter) {
            if ($parameter->isVariadic()) {
                throw new PlanningError(sprintf(
                    'Factory for resource "%s" declares a variadic parameter $%s; variadics are not supported.',
                    $id,
                    $parameter->getName(),
                ));
            }

            if ($parameter->isPassedByReference()) {
                throw new PlanningError(sprintf(
                    'Factory for resource "%s" declares a by-reference parameter $%s; by-reference parameters are not supported.',
                    $id,
                    $parameter->getName(),
                ));
            }

            $dependency = $this->resourceClassFor($parameter, $scope, 'resource ' . $id);

            if (!$this->isRuntimeContext($dependency)
                && $this->resources->scopeFor($id) === Scope::Worker
                && $this->resources->scopeFor($dependency) === Scope::Test
            ) {
                throw new PlanningError(sprintf(
                    'Worker resource "%s" depends on test-scope resource "%s" in "%s". '
                    . 'A worker resource cannot depend on a test resource.',
                    $id,
                    $dependency,
                    $testId,
                ));
            }

            $this->collectResource($dependency, $visiting, $allowed, $tags, $testId);
        }

        unset($visiting[$id]);
        $allowed[$id] = true;

        foreach ($this->resources->tagsFor($id) as $tag) {
            $tags[$tag] = true;
        }
    }

    private function isRuntimeContext(string $className): bool
    {
        return $className === WorkerContext::class || $className === RunContext::class;
    }

    /** @param ReflectionClass<object>|null $scope */
    private function singleClassName(?ReflectionType $type, ?ReflectionClass $scope): ?string
    {
        if (!$type instanceof ReflectionNamedType || $type->isBuiltin()) {
            return null;
        }

        return Type::className($type, $scope);
    }
}
