# Exploration

Not every useful verification belongs in the permanent regression suite. An
agent or developer may want to execute a real service, inspect a rendered
template, inspect an LLM prompt or reproduce a failure with controlled data.

`Runtime::invoke()` is the entry point for using the same resource composition
outside test execution:

```php
use Kaly\Tests\Resource\ResourceDefinitions;
use Kaly\Tests\Runtime;

/** @var ResourceDefinitions $resources */
$resources = require __DIR__ . '/resources.php';

$runtime = new Runtime($resources);

$html = $runtime->invoke(static function (Renderer $view): string {
    return $view->render('users/list', [
        'users' => [new UserView('Alice')],
    ]);
});
```

The callback declares the resources it needs. Each invocation is its own worker:
worker resources are built for the call and released with the test resources
when it returns or throws. The same planner and lifecycle rules apply, so a
resource that is invalid in a test is also invalid here. The callback is not a
sandbox; choose explicit safe boundaries and disposable state.

`examples/exploration/runtime.php` is an executable version that reuses the
resource example's definitions:

```sh
php examples/exploration/runtime.php
```

Use a probe when investigating a behavior, comparing outputs or understanding a
refactoring. Promote it to a regression test if it protects a recurring,
important invariant. A successful probe is evidence about that input and
environment, not proof about all behavior.

The contract harness verifies that resources are released after both a normal
return and a thrown exception. There is no separate exploration CLI in 0.1.
