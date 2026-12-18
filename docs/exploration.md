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
resource example's definitions. Run it from a development checkout:

```sh
php examples/exploration/runtime.php
```

## Where probes live

A probe is a PHP script, not a test. Keep the layout explicit:

```text
tests/          permanent tests, resources.php, selection.php (versioned)
tools/explore/  reusable exploration scripts (versioned)
.temp/          throwaway probes and probe output (gitignored)
```

A probe imports the test composition, so it uses the same resources and the
same lifecycle:

```php
/** @var ResourceDefinitions $resources */
$resources = require __DIR__ . '/../../tests/resources.php';
$runtime = new Runtime($resources);
```

Temporary probes belong outside the test directory. A changed file under a
configured test directory that is neither a `.test.php` nor a `*Test.php` file
forces a full `--changed` run, because support files are not analyzed. A versioned probe
under `tools/explore/` is outside the inventory, but a change there is still an
unclassified change that widens selection to a full run, unless the selection
configuration maps it. That is the conservative selection working as intended:
do not add exclusions for scripts that may influence tests.

Use `.temp/` for an investigation that will not survive the session (add it to
your `.gitignore`); use `tools/explore/` for a probe worth keeping. Probe output
written inside the repository must be gitignored too, or it counts as an
unclassified change on the next `--changed` run.

## Protect what the probe found

Use a probe when investigating a behavior, comparing outputs or understanding a
refactoring. The workflow is:

```text
Explore -> Discover -> Fix -> Protect
```

Promote the result to a regression in whichever runner your project already
trusts, such as PHPUnit, Pest or another existing runner. Kaly Tests only needs
to keep the composition. A successful probe is evidence about that input and
environment, not proof about all behavior.

The contract harness verifies that resources are released after both a normal
return and a thrown exception. There is no separate exploration CLI.
