# Public API and compatibility

Kaly Tests is experimental (`0.x`). Keep the public surface deliberately small.
Everything not listed here is an implementation detail, even when PHP
visibility must be `public`; implementation classes carry an `@internal` marker.

Breaking-change migration notes live in the [upgrade guide](../UPGRADE.md).

## Functions

```php
namespace Kaly\Tests;

function test(string $name, Closure $callback): TestDefinition;
/**
 * @template TActual
 * @param TActual $actual
 * @return Expectation<TActual>
 */
function expect(mixed $actual, string $context = ''): Expectation;
function expectResponse(\Psr\Http\Message\ResponseInterface $response, string $context = ''): ResponseExpectation;
/**
 * @phpstan-assert true $condition
 */
function ensure(bool $condition, string $message = ''): void;
function check(string $description, Closure $callback): void;
function skip(string $reason): never;

/**
 * @param list<TestDefinition> $tests
 * @return list<TestDefinition>
 */
function skipIf(bool $condition, string $reason, array $tests): array;
```

`src/functions.php` and `src/Assertion/functions.php` are loaded through Composer
`autoload.files`.

`ensure()` guarantees a plain PHP predicate the rest of the test relies on. It
counts as one assertion, behaves identically under every `zend.assertions`
setting and throws the ordinary assertion failure: the default reason is
`Expected condition to be true.`, replaced by `$message` when given, and the
location is the calling test line. The `@phpstan-assert` postcondition lets
supporting analyzers narrow the variables used in the condition, like a native
`assert()`; the engine itself never inspects the expression.

## Types

| Contract | Namespace | Signature |
| --- | --- | --- |
| `TestDefinition` | `Kaly\Tests\Definition` | `with(array ...$rows): self`, `withNamed(string $name, array $arguments = []): self`, `withDataset(iterable $cases): self`, `skip(string $reason): self` |
| `TestCase` | `Kaly\Tests` | abstract base class for class-based tests; no assertion, setup or teardown API |
| `Test` | `Kaly\Tests` | method attribute, `__construct(?string $name = null)` |
| `Dataset` | `Kaly\Tests` | method attribute, `__construct(array $cases)` |
| `Skip` | `Kaly\Tests` | class or method attribute, `__construct(string $reason)` |
| `ResponseExpectation` | `Kaly\Tests\Assertion` | `toHaveStatus(int $expected)`, `toHaveHeader(string $name, string $expected)`, `notToHaveHeader(string $name)`, `toHaveLocation(string $expected)`, `toHaveBody(string $expected)`, `toHaveBodyContaining(string $expected)`, `toHaveJson(mixed $expected)`, `toHaveJsonSubset(mixed $expected)` |
| `Expectation<TActual>` | `Kaly\Tests\Assertion` | `toBe`, `notToBe`, `toEqual`, `notToEqual`, `toBeTrue`, `toBeFalse`, `toBeNull`, `notToBeNull`, `toBeInstanceOf(string $class)`, `toBeEmpty()`, `notToBeEmpty()`, `toHaveCount(int $expected)`, `toContain(mixed $needle)`, `notToContain(mixed $needle)`, `toHaveKey(int\|string $key)`, `notToHaveKey(int\|string $key)`, `toMatch(string $pattern)`, `toStartWith(string $prefix)`, `toEndWith(string $suffix)`, `toBeGreaterThan`, `toBeGreaterThanOrEqual`, `toBeLessThan`, `toBeLessThanOrEqual` (`int\|float`), `toBeString`, `toBeInt`, `toBeFloat`, `toBeArray`, `toBeBool`, `toBeFile`, `toBeDirectory`, `toThrow(string $expectedClass, ?string $messageContains = null)`, `value()` |
| `ResourceDefinitions` | `Kaly\Tests\Resource` | `create(): self`, `factory(string $id, Closure $factory, ?Closure $release = null, Scope $scope = Scope::Test): self`, `tag(string $id, string ...$tags): self` |
| `Scope` | `Kaly\Tests\Resource` | Enum cases `Test` (`test`) and `Worker` (`worker`) |
| `RunContext` | `Kaly\Tests\Resource` | `final readonly class`: `string $id`, `string $composition`, `int $workerCount` |
| `WorkerContext` | `Kaly\Tests\Resource` | `final readonly class`: `RunContext $run`, `int $id`, `int $pid` |
| `Runtime` | `Kaly\Tests` | `__construct(ResourceDefinitions $resources)`, `invoke(Closure $callback): mixed` |
| `SelectionConfig` | `Kaly\Tests\Selection` | `create(): self`, `tests(string ...$directories): self`, `map(string $source, string $target): self`, `invalidateOn(string ...$paths): self`, `moduleRoot(string $root): self`, `module(string $module, string ...$dependsOn): self` |
| `WebClient` | `Kaly\Tests\Web` | `__construct(RequestHandlerInterface $handler, ServerRequestFactoryInterface $serverRequestFactory, StreamFactoryInterface $streamFactory, array $server = [], array $allowedOrigins = [])`, `visit(string $uri): self`, `request(string $method, string $uri, array $parameters = [], ?string $content = null, array $server = []): self`, `followRedirect(): self`, `followLink(string $selector): self`, `response(): ResponseInterface`, `currentUrl(): string`, `document(): WebDocument`, `form(string $identifier): WebForm`, `formSelector(string $selector): WebForm` |
| `MeasuredRequestHandler` | `Kaly\Tests\Web` | `MeasuredRequestHandler<T>`, `__construct(RequestHandlerInterface $handler, Closure(ServerRequestInterface): T $open, Closure(T, ServerRequestInterface, ?ResponseInterface, ?Throwable): void $close)`, `handle(ServerRequestInterface $request): ResponseInterface` |
| `WebDocument` | `Kaly\Tests\Web` | `count(string $selector): int`, `has(string $selector): bool`, `attribute(string $selector, string $attribute): ?string`, `text(string $selector): string`, `form(string $identifier): WebForm`, `formSelector(string $selector): WebForm` |
| `WebForm` | `Kaly\Tests\Web` | `values(): array`, `value(string $name): mixed`, `hasField(string $name): bool`, `isDisabled(string $name): bool`, `attribute(string $name, string $attribute): ?string`, `submit(array $values = [], ?string $submitter = null): WebClient` |

`TestDefinition` is returned by a functional test file or produced by discovery
for a class-based test method. `TestCase` is deliberately empty and optional:
extending it enables the `test*` method convention, while ordinary classes are
discovered when their methods carry `#[Test]`. Both forms use the same
`expect()` functions, typed resource parameters, planning, lifecycle, selection
and reporting as functional tests. The canonical identity of a class-based test
is the fully qualified executing `Class::method` without any file component;
the declaration class of an inherited method is exposed separately as
`declaringClass` metadata. `#[Test('name')]` replaces the default
`Class::method` display name; display names are description metadata and never
part of the identity, while `--filter` matches them alongside case identities.
`#[Dataset]` uses the same row shape as `withDataset()` and is
limited to attribute constant expressions. `#[Skip]` marks one method or a
concrete test class as statically skipped. A fresh test-class instance is
created for every executed case. Constructor injection is not supported.
Inherited test methods are supported. A shared parent contract must either be
kept in the same `*Test.php` file or live in a support file outside that
convention and be loaded by the project autoloader or an explicit
`require_once`; discovery rejects parents shared through another `*Test.php`
file and abstract-only `*Test.php` files. Class-based files are loaded with
`require_once`, so discovery also supports a class file already loaded by the
project bootstrap or autoloader.

`ResponseExpectation` is optional PSR-7 support: `psr/http-message` is a Composer suggestion rather than a mandatory dependency, and its exact semantics are documented in [PSR-7 response expectations](http-assertions.md). `Expectation` accepts the exact
method list above; there is no `__call()` and no generated assertion. Its
covariant `TActual` template is static-analysis metadata for the expected value.
Every assertion method returns the same instance. Positive type assertions
publish `@phpstan-this-out` intersection postconditions, so a supporting
analyzer narrows the expectation object and its continuing chain
without widening an existing input refinement; this does not mutate the value
or narrow the original variable passed to `expect()`. Strict identity and
loose equality, behavioral preconditions and negative forms do not currently
publish a positive type, and `notToBeNull()` cannot currently subtract `null`
from an arbitrary static union. `value()` performs no assertion and returns
the encapsulated value as `TActual`; assigning it is the supported way to
receive a value typed by the successful chain.

`map()` takes directories or exact files on both sides, matched on a path boundary.
A `ResourceDefinitions` factory declares dependencies through typed parameters
resolved as other resources; it does not receive the application container as an
implicit argument.

The `Kaly\Tests\Web` types are optional support. They require the
PSR-7/PSR-15/PSR-17 interfaces plus Symfony BrowserKit, DomCrawler and
CssSelector as Composer suggestions rather than mandatory dependencies. Their
exact navigation, document, form, request-measurement and unsupported-operation
semantics are in [Semantic web testing](web-testing.md). `WebDocument` and
`WebForm` instances are obtained through `WebClient`; their constructors and
the internal PSR-15 browser transport are implementation details.

`skip()` is only meaningful in the body of a scenario: it runs the normal
cleanup and produces a `skipped` case. A resource factory that calls it is an
error, and a cleanup failure takes precedence over the skip.

`skipIf()` composes a list of definitions before acquisition. A false condition
returns the original definitions. A true condition returns copies marked with
the supplied reason. The source definitions, test identities and datasets are
preserved.

The assertion message is human text and may change between versions. The
machine-readable parts are the case status, the context, and the caller file and
line reported as `location` in the JSON report.

`Runtime::invoke()` rethrows the callable or acquisition exception unchanged
when cleanup succeeds. When cleanup also fails, it throws a `ResourceException`
whose message starts with the primary error and lists every cleanup failure;
the primary error is available as `getPrevious()`.

An invalid callback signature is also reported as a `ResourceException`. This
keeps the internal planning error out of the public contract while preserving
its message.

## Documented exceptions

| Exception | Namespace | Meaning |
| --- | --- | --- |
| `AssertionFailure` | `Kaly\Tests\Assertion` | An assertion failed; extends `RuntimeException` |
| `CheckFailure` | `Kaly\Tests\Assertion` | An external check reported by `check()` did not hold; extends `RuntimeException` |
| `ResourceException` | `Kaly\Tests\Resource` | Resource definition, acquisition or cleanup failure, or an invalid `Runtime` signature |
| `SelectionError` | `Kaly\Tests\Selection` | Invalid selection configuration or Git context |
| `WebException` | `Kaly\Tests\Web` | Navigation, document or form operation cannot be performed faithfully |

`DiscoveryError`, `PlanningError` and `PlanningResult` are internal. Functional and
class-based test files must not produce output; discovery reports unexpected output separately from
PHP warnings, notices and deprecations, preserving file and line details and
restoring the error handler. Discovery failures reach the CLI with exit `2`, except an inventory without any test file,
which is reported as `no_tests_found` with exit `1`. Planning failures are
reported per test with exit `1`. Callers that use those internals directly are
relying on an internal contract.

## CLI

Binary: `vendor/bin/kaly-tests`, package source `bin/kaly-tests`. Direct
invocation is the canonical execution path; `php vendor/bin/kaly-tests` is the
portable explicit-PHP equivalent, particularly useful on Windows.

| Command | Meaning |
| --- | --- |
| `run` or no command | Execute the selected validation scope |
| `plan` | Inspect composition, scope, planned cases and resources without execution |
| `catalog` | Inspect catalog implementation completeness without execution |
| `mutate FILE:LINE` / `mutate FILE:START-END` | Run a targeted lexical mutation proof |

| Option | Default | Meaning |
| --- | --- | --- |
| `--tests=DIR` | from `SelectionConfig::tests()`, else `tests` | Restrict the inventory to this directory; maps and modules still come from the selection file |
| `--resources=FILE` | `<tests>/resources.php` | Resource definitions |
| `--selection=FILE` | `<tests>/selection.php` | Selection configuration |
| `--changed[=REF]` | off | Select from working-tree changes, optionally since a Git reference |
| `--filter=REGEX` | none | Case-id scope over the selected inventory; a bare value is a literal substring; no match in a nonempty inventory is an invocation error |
| `--without=TAG[,TAG]` | none | Skip plans using any listed resource tag; repeatable, values accumulate |
| `--requires=TAG[,TAG]` | none | Keep only plans using all listed tags; repeatable, values accumulate |
| `--catalog=FILE` | `tests/catalog.md` when present | Load a Markdown test catalog |
| `--no-catalog` | off | Disable test catalog loading |
| `--require-complete` | off | Fail catalog inspection when documented scenarios are missing |
| `--require-detected` | off | With the `mutate` command, exit `1` when any generated mutation survives |
| `--mutation-timeout=SEC` | `30` | Bound every isolated mutation-proof execution |
| `--workers=N` | `1` | Run up to `N` persistent worker processes (`1` stays sequential in-process) |
| `--worker-timeout=SEC` | `600` | Worker inactivity watchdog in seconds (`0` disables) |
| `--json=FILE` | none | Write a JSON report; with the `plan` command, a plan document |
| `--junit=FILE` | none | Write a JUnit XML report grouped by composition and file/class suites; execution-only, rejected by `plan` |
| `--events=FILE` | none | Write streaming public NDJSON execution events |
| `--progress` | off | Write throttled human-readable execution progress to stderr |
| `--slowest=N` | `5` | Display up to `N` slowest executed cases and costliest resources in the final text report (`0` disables these sections) |
| `--slowest-ms=N` | `100` | Minimum duration shown in the slow-case and resource-cost sections (`0` disables the threshold) |
| `--bootstrap=FILE` | none | Load a project bootstrap after the package autoloader and before discovery |
| `--id=ID` | none | Run one exact test or dataset case identity, or, with an active catalog, the definition implementing a catalog scenario (`--id=Q04`); no regex or substring matching |
| `--help`, `-h` | | Print usage |

Exit codes: `0` success, help, or an empty selection explained by a reason;
`1` test failures, an incomplete run, `no_tests_found`, risky tests, or planning
errors; `2` invalid invocation, configuration, discovery or Git context.

One positional `FILE` or `FILE:LINE` argument selects a single `.test.php` or
`*Test.php` file inside the configured inventory. `FILE` runs every definition in that file;
`FILE:LINE` runs the definition whose declaration line matches exactly, or whose
callback source range contains the line. It is an error when the line resolves to
zero or several definitions. `--id=ID` instead selects one exact final identity: a
test identity selects all its dataset cases, while an exact case identity selects
only that case. Class-based tests are targeted by their canonical symbolic
identity `Class::method`; file-prefixed forms are not identities and are
rejected. Functional tests keep their file-prefixed `FILE::NAME` identities.
If the final case identity can be produced by several definitions, exact
selection is ambiguous and exits with `2` rather than choosing one producer.
With an active catalog, a bare scenario identifier such as `Q04`
resolves to the identity of its one implementing definition; see
[catalog.md](catalog.md#targeting-a-scenario). Neither form is a substring or regular-expression match. Targeted
selection cannot be combined with `--changed`, `--filter` or each other. It may
be combined with `--tests` inventory restriction and `--without`/`--requires`
composition constraints; if those constraints remove the exact target, the
invocation fails explicitly instead of becoming a successful empty run. Explicit
unknown targets, lines and identities exit with `2` rather than widening to the
full suite.

A targeted run is a restricted run. It never claims full inventory validation.
Its `scope.selection` is `targeted` and `inventoryRestricted` is `true`.

`--filter` is the case-id scope constructor over the selected inventory. It may
be combined with `--tests` because inventory restriction is a separate dimension,
but not with `--changed` or targeted selection because those are competing scope
constructors. `--without` and `--requires` remain composable because they
constrain the resource composition being validated rather than constructing
another validation scope. A complete miss in a nonempty inventory is an
invocation error; an inventory with no test file at all remains
`no_tests_found` with exit `1`.

### Targeted mutation proof

The `mutate FILE:LINE` or `mutate FILE:START-END` command runs a targeted
mutation proof. Ordinary test selection arguments after the mutation target are
forwarded to each execution; for example
`php vendor/bin/kaly-tests mutate src/Price.php:42 tests/Price.test.php` mutates
supported operators on line 42 and runs that test file after a passing baseline.
`--require-detected` is optional strict regression validation: the command exits
`1` when any generated mutation survives. Without it, survivors are reported as
evidence but do not by themselves fail a mechanically valid proof. Explicit test
targeting is required through a positional file, `--id`, `--filter` or `--tests`.

Mutation mode uses PHP's native tokenizer, requires no additional dependency,
applies one independent token replacement at a time, checks PHP syntax before
execution, executes every mutation sequentially in a fresh CLI process bounded
by `--mutation-timeout` (default `30` seconds), terminates the direct runner
and the visible timed-out process tree on a best-effort basis, restores the original
source byte for byte and finishes with another baseline on the successful path. A run containing no
passing behavioral case or a risky assertion-free case is invalid proof
evidence. It acquires a proof lock in
`.kaly-tests/proof` and journals enough state to recover an interrupted
mutation on the next invocation. A concurrent source modification is never
overwritten silently when the conflict is detected. Because unrelated tools do
not acquire the proof lock, use mutation mode only with exclusive local access
to the workspace.

Nested executions always use fresh validation. `--changed`, the `plan` and
`catalog` commands, `--junit`, `--events` and the hidden worker mode are rejected in mutation mode. In this mode `--json=FILE` writes a `schemaVersion: 1`,
`kind: "mutation-proof"` document rather than an ordinary run document. Exit `0`
means valid proof mechanics (plus no survivors in strict mode), exit `1` means
invalid proof mechanics or a failed strict detection requirement, and exit `2`
means an invalid invocation or unsafe workspace state. See
[Targeted mutation proof](mutation-proof.md).

By default, a full run discovers every directory declared by
`SelectionConfig::tests()`. When no selection file exists, that is `tests`. An
explicit `--tests=DIR` restricts the inventory for the current invocation in
every mode. A nested path inherits the nearest `selection.php` and
`resources.php`, so module conventions keep working. Without a selection file,
the built-in `tests` root is used; declare a custom root in `selection.php`.

The CLI writes the final report, the plan and an empty-selection outcome to
stdout. Selection diagnostics, warnings and configuration
errors go to stderr. No diagnostic is printed to stdout before the tests run.
Final human-readable case lines use symbolic status prefixes (`✓`, `✗`, `-` or
`!`) while preserving the textual status. Class-based cases are grouped once
under their executing class. A method label keeps dataset suffixes and hides a
camel-case `test` prefix only when another uppercase letter follows it; if that
normalization would merge distinct methods, the exact method spellings are kept.
Functional cases keep their file-prefixed identity on the case line. Failed,
error and risky cases print their exact canonical identity on an indented `id:`
line so ordinary visible identities can be reused with `--id`. This is
otherwise a display transformation only: exact identities still govern
selection, machine-readable reports and events. Planning, runtime and
missing-result diagnostics are red when color is enabled. ANSI colors are emitted when stdout
is a terminal or when `FORCE_COLOR` has a truthy value such as `1`; `NO_COLOR`
takes precedence. Redirected output remains uncolored by default. The explicit
force is useful when a process launcher runs the PHP child process through a
pipe on Windows while still displaying that output in a terminal. Composer
scripts are one such launcher, although direct invocation is the recommended
task interface.

Dynamic text in human-readable reports renders C0 control characters and DEL as
visible `\u{XXXX}` sequences, so test data cannot erase or recolor the rest of
the output through a terminal control sequence. Line feeds inside failure
messages remain report line breaks, while control characters within each line
stay visible. Rendered labels are display text rather than a reversible
selector encoding; unsuccessful cases print their exact identity in that
visible form. For a control-containing case, copy the raw identity from a JSON
or event document instead of the terminal escape sequence. JSON and event
documents keep the original values and rely on their machine-readable encoding.

The final text report includes compact current-run performance visibility. By
default, `Slowest cases` lists up to five executed cases ranked by total
measured duration and displays acquisition, test and cleanup durations
separately. Exact case identities are preserved, including dataset suffixes;
duration ties use identity order, so sequential and parallel reports remain
deterministic. Cases with no measured execution duration are excluded.
`Resource costs` uses the existing aggregate
`resourceStats` to list the resources with the highest acquisition plus cleanup
time, including their scope and acquisition counts. Resource acquisition timings
are inclusive of dependency acquisition, may overlap across cases or workers,
and must not be interpreted as additive exclusive costs or total wall-clock
time. Rows must take at least 100 ms by default; `--slowest-ms=N` changes that
threshold for both sections and `--slowest-ms=0` disables it. `--slowest=N`
changes the row limit for both sections and `--slowest=0` omits them. Each
section is omitted when it has no eligible row. This reporting reuses
measurements from the current run only and never changes selection, scheduling,
assertions, statuses or exit codes.

`--json`, `--junit` and `--events` must use distinct files. Final JSON and
JUnit reports are written through an exclusively created temporary file and then
published; `--events` remains progressive because partial events are part of its
contract.

`tests/catalog.md` is loaded automatically when present, unless `--no-catalog`
is used. `--catalog=FILE` overrides that conventional path and must be readable.
Catalog parsing is supervisor-only. The `catalog` command requires an available
catalog and the unrestricted inventory; selection, targeting, filtering,
execution and worker options are rejected, including `--worker-timeout` when
explicitly supplied. It discovers and plans the inventory without acquiring
resources, executing callbacks or starting workers. `--require-complete` changes only the treatment
of missing implementations. See [Test catalogs](catalog.md).

`--bootstrap` is optional. Its path is resolved relative to the current working
directory unless absolute. The CLI loads it after argument validation and
before the resource and selection definitions, so a project autoloader is
available to both. It does not replace the Composer autoloader. A normal
Composer installation does not need it. `--help` is answered before the
bootstrap. A bootstrap that throws is reported as a configuration error and
exits with `2`. A changed bootstrap inside the workspace invalidates
`--changed`, as does a project file first included while loading the
bootstrap/resource/selection composition.

## JSON and JUnit reports

`--json=FILE` writes the authoritative machine-readable run document with
`schemaVersion: 1`, `kind: "run"`, `runId` (the current invocation),
`composition`, `workerCount`, `complete`, `successful`, `totals`, `phases`,
`planningErrors`, `runtimeErrors`, `missing`, `emptyReason`, `scope`,
`workerResources`, `workers`, `resourceStats`, `selection` (or `null` without
`--changed`) and `tests`.
`complete` is false when a planned id is missing or a terminal result id is
duplicated. `successful` is the consolidated run verdict: it requires
completeness, no planning/runtime errors and no failed, error or risky result;
`no_tests_found` is never successful. `totals.expected` counts the planned
cases and `missing` lists the planned ids that produced no terminal result;
the text report prints a `MISSING` line for each one and the run exits with
`1`. Use `successful` together with `scope`: a successful restricted or
filtered scope is not successful full-project validation.

`workers` lists per-worker summaries (`id`, `pid`, `cases`, `durationMs`,
`busyMs`, `idleMs`, `status`, `exitCode`, `started`). `started` means the worker completed its protocol hello; compare it with `workerCount` when diagnosing startup failures. `resourceStats` aggregates per
resource (`scope`, `acquisitions`, `acquisitionMs`, `cleanupMs`). Resource
`acquisitionMs` is inclusive of dependency acquisition; aggregated rows may
overlap and are not additive exclusive costs or total wall-clock time. Each test
exposes `id`, `status`, `message`, `location`, `failureKind` (`test-assertion`,
`resource-assertion` or `null`), `assertions`, `durationMs`,
`acquisitionMs`, `testMs`, `cleanupMs`, `resources`, `workerId`,
`definitionLocation` and `callbackLocation`. `test-assertion` belongs to the
scenario body, `resource-assertion` to resource acquisition, and `null` covers
non-assertion failures as well as construction-time assertions outside
resource acquisition and the scenario body. Every result also exposes
`declarationKind` (`closure` or `method`), `class`, `declaringClass`, `method`
and `name`. For a
functional definition, `class`, `declaringClass` and `method` are `null`; for a
class-based method, `class` is the concrete executed test class while
`declaringClass` is the class that declares the method, which differs for an
inherited method. `name` is the definition name after a custom `#[Test]`
rename. These fields are instrumentation metadata and never change execution
identity. When a test catalog is active, each result also exposes `catalog` as
`{id, title}` or `null`; the field is omitted when no catalog is active.
Dataset cases inherit their parent definition metadata. Catalog metadata is
presentation metadata only and never changes execution identity.

`--junit=FILE` writes JUnit XML generated from the consolidated supervisor
result. `<testsuites>` is named after the composition and `<testsuite>` elements
are grouped by the first identity component: the logical test file for
functional definitions or the fully qualified class name for class-based methods
(never by worker process), so CI test identities remain stable across sequential
and parallel runs.

`emptyReason` is `no_workspace_changes`, `no_relevant_changes`,
`excluded_by_filters` or `no_tests_found`, or `null` for a non-empty run.
`no_tests_found` uses one canonical empty-run verdict in JSON, JUnit and event
reporting: a synthetic `<discovery>` runtime error makes the run unsuccessful,
while the other empty reasons remain vacuously successful empty scopes.
`definitionLocation` exposes the logical declaration `file` and `line`;
`callbackLocation` exposes the executable closure `file`, `startLine` and
`endLine` when reflection can determine them. Files inside the project are
project-relative; unknown values remain explicit `null` values. These locations
are navigation metadata, never part of the test identity. The existing failure
`location` is unchanged and remains assertion-specific.

## Execution events and progress

`--events=FILE` opts in to one newline-delimited JSON event stream for that
invocation. The file is appended and flushed as events are emitted;
it is not generated from the final report. In parallel mode the supervisor owns
the public stream: workers never append to it directly. The event path is
independent from the internal worker protocol and does not change stdout or
stderr. The parent directory must already exist. If the file cannot be opened,
the invocation fails before execution. If encoding, writing or flushing fails
after the stream was opened, the first failure is remembered, the stream is
disabled, execution and cleanup continue normally, and the CLI exits with `2`
after reporting the consolidated result.
Because no later `run:finish` is written, the partial stream is never advertised
as complete.

Every line is a JSON object with `schemaVersion: 1`, the invocation `runId`, a
contiguous monotonic `seq`, an `event` type and non-negative `elapsedMs`. Event
types are:

- `run:start`: workers requested and whether this is a plan-only invocation.
- `selection:complete`: selected path count plus the existing selection scope (`selection`, `inventoryRestricted`, `filtered`).
- `plan:complete`: definition and case counts, planning-error count and worker count.
- `case:start`: logical case `id` and `workerId`.
- `case:result`: logical case `id`, terminal `status`, `workerId`, assertion and duration information, failure `message`, assertion `location`, `definitionLocation` and `callbackLocation` using the same normalization as the JSON report.
- `worker:error`: worker or supervisor diagnostic identity, message and optional `workerId`.
- `run:finish`: exit code, success flag, consolidated outcome counters, assertion count, missing-case count, planning/runtime error counts, `emptyReason` and planned case count. Empty selections use zero counters plus their non-null `emptyReason`; plan-only runs use zero outcome counters because no case execution was requested.

A terminal `case:result` is emitted only when the supervisor accepts the result.
`case:start` means that the runner started processing a planned case. A
declaratively skipped case can therefore have both events without executing its
callback. A terminal error synthesized after a worker crash does not prove
that the callback completed. Worker crashes, timeouts and protocol failures produce
`worker:error` diagnostics; unfinished assigned cases receive terminal error
results when the supervisor can account for them.

The final `--json` report remains the authoritative consolidated result. Event
ordering reflects execution/observation order, especially under parallel
workers, while report ordering remains deterministic. `workers` is the requested
worker count, not proof that every worker started. Catchable configuration or
execution errors after `run:start` can also leave a partial stream. A hard
process termination can leave the stream without `run:finish`; consumers must
treat every stream without that event as incomplete and must not wait for a
final event after an uncatchable failure. A successful plan-only or restricted
run is not evidence of full successful validation; consumers must use the
scope, empty reason, counts and planning errors.

`--progress` writes human-readable progress to stderr only. It starts with the
planned case and worker counts, then writes at most one counter line per second
plus the completion line. Lines distinguish passed, failed, errored, skipped,
risky cases. If a run finishes incomplete, a final progress line shows
the actual completed count and missing cases without pretending that 100% was
reached. It has no terminal-UI dependency, does not estimate completion time,
does not use persistent duration history and does not change the final report.

`scope` reports `selection` (`full`, `changed` or `targeted`), `inventoryRestricted` and
`filtered`, so an agent can tell a full run from a selected or filtered one.
This schema is an experimental output for tooling, not a frozen format; changes
are recorded in the changelog.

### Plan documents

With the `plan` command, `--json=FILE` writes a plan document instead of an execution
report. Both documents carry `kind` (`run` or `plan`) and the same `selection`
representation. A plan never acquires resources or produces a JUnit report.

```json
{
    "schemaVersion": 1,
    "kind": "plan",
    "runId": "17405ecc31e2fa4d",
    "composition": "examples/invitations/resources.php",
    "phases": {
        "selectionMs": 0,
        "discoveryMs": 1.4849,
        "planningMs": 1.8714,
        "executionMs": 0,
        "acquisitionMs": 0,
        "testMs": 0,
        "cleanupMs": 0
    },
    "selection": null,
    "scope": {
        "selection": "full",
        "inventoryRestricted": false,
        "filtered": false
    },
    "resourceScopes": {
        "Kaly\\Tests\\Examples\\InvitationRepository": "test",
        "Kaly\\Tests\\Examples\\Clock": "worker",
        "Kaly\\Tests\\Examples\\InvitationService": "test"
    },
    "totals": {
        "definitions": 20,
        "cases": 20,
        "planningErrors": 0
    },
    "tests": [
        {
            "id": "ServiceTest::testEachScenarioStartsWithAnEmptyInvitationStore",
            "file": "examples/invitations/ServiceTest.php",
            "resources": [
                "Kaly\\Tests\\Examples\\InvitationRepository",
                "Kaly\\Tests\\Examples\\Clock",
                "Kaly\\Tests\\Examples\\InvitationService"
            ],
            "tags": [],
            "cases": 1,
            "caseIds": [
                "ServiceTest::testEachScenarioStartsWithAnEmptyInvitationStore"
            ],
            "line": 33,
            "declarationLocation": {
                "file": "examples/invitations/ServiceTest.php",
                "line": 33
            },
            "callbackLocation": {
                "file": "examples/invitations/ServiceTest.php",
                "startLine": 33,
                "endLine": 36
            },
            "skip": null,
            "declarationKind": "method",
            "class": "ServiceTest",
            "declaringClass": "ServiceTest",
            "method": "testEachScenarioStartsWithAnEmptyInvitationStore",
            "name": "ServiceTest::testEachScenarioStartsWithAnEmptyInvitationStore"
        }
    ],
    "planningErrors": [],
    "emptyReason": null
}
```

The example above is an excerpt of the output of
`php bin/kaly-tests plan --tests=examples/invitations --json=plan.json`
from a development checkout.
Timings and the run id vary between runs.

`runId` identifies the current invocation; a plan and the execution that follows
it get different ids. `phases` keeps the selection, discovery and planning
timings; the execution, acquisition, test and cleanup phases are `0` because a
plan runs nothing.

`totals` counts planned definitions, planned cases and planning errors.
`tests` lists each planned definition with its file, declaration line,
`declarationLocation`, `callbackLocation`, the union of its case
resources, its tags, its case count and ids, and an optional skip reason. The
same `declarationKind`, `class`, `declaringClass`, `method` and `name`
instrumentation fields as the run report identify whether the definition came
from a closure or a class-based method.
`planningErrors` keeps the per-test `id` and `message`; a plan with errors exits
with `1` and still writes the document.

`resourceScopes` maps every registered resource referenced by the planned cases
to its lifetime (`worker` or `test`), transitive dependencies included. It covers
the filtered plan, not the whole inventory. A plan with no planned test writes
`{}`; runtime contexts are provided by the runtime, not by the composition, so
they are absent from the table.

`resourceFactories` maps every registered resource id to the static provenance
of its factory: `file` and `line` of the declaration, `kind` (`closure`,
`function` or `method`), `method` and `declaringClass` when the factory is a
first-class callable targeting a named method or function, and `dependencies`
as the ordered list of typed parameter class names. `error` is `null` for a
valid factory; a factory whose signature fails validation exposes
`dependencies: null` and the validation message in `error`, so an invalid
factory can never be mistaken for a valid one with zero dependencies. Note
that only factories consumed by planned tests are validated during planning:
a registered but unused invalid factory still produces a plan, which is why
the metadata carries the distinction. This is reflection over
already loaded declarations, never invocation: external analysis tools can
reconstruct the resource dependency graph statically from this table alone.

An empty selection writes a plan document too, with `tests: []`, an
`emptyReason` and the selection that produced it (`no_workspace_changes`,
`no_relevant_changes`, `excluded_by_filters` or `no_tests_found`). With an
active catalog, each planned definition also exposes `catalog` as `{id, title}`
or `null`; without a catalog the field is omitted.

### Catalog reports

With the `catalog` command, `--json=FILE` writes a distinct document with
`schemaVersion: 1` and `kind: "catalog"`. Its top-level fields are `catalog`
(`path` and content `sha256`), `inventoryComplete`, `inventoryStatus`,
`totals`, `scenarios`, `uncataloged` and `diagnostics`. Totals count
`documented`, `implemented`, `missing`, `unknownPrefixes`, `unknownScenarios`,
`invalidReferences`, `duplicateImplementations` and `uncataloged` definitions.
Scenario entries use implementation-inventory statuses (`implemented`,
`missing` or `unknown` for an invalid inventory), never execution statuses,
and list implementation ids plus source file and line. Implementations and
uncataloged entries carry the same `declarationKind`, `class`, `declaringClass`,
`method` and `name` instrumentation fields as plan and run JSON. Diagnostics are objects
with `type`, `message`, `file` and `line`.

When discovery or planning fails, `inventoryComplete` is `false`,
`inventoryStatus` is `"invalid"`, implementation/missing/uncataloged totals and
`uncataloged` are `null`, unproven scenarios are `unknown`, and no missing
conclusion is emitted. Actionable `invalid-inventory` diagnostics are included
where available. A strict completeness failure still writes the report.
Catalog inspection exits `0` for a valid report-only inspection, `1` for
missing implementations in strict mode or invalid discovery/planning, and `2`
for an invalid catalog, invalid references, duplicate implementations or
invalid option combinations.

Report and event paths are validated canonically before the output is opened:
dot and parent segments are collapsed, relative aliases are detected, and
existing files or symlinked parent directories are resolved when possible. The
CLI exits with `2` rather than overwriting the active catalog, the resolved
bootstrap/resource/selection definitions, an existing test definition file in
the inventory, or a Git-tracked workspace file. Machine-readable outputs also
refuse test-convention paths even before they exist and any existing PHP file.
This is protection against operator mistakes, not a security sandbox: a report
path may still replace an existing untracked non-PHP report from a previous run.

## Compatibility

- Minimum PHP: 8.3. There is no mandatory dependency beyond PHP itself:
  resource resolution and invocation are engine-owned, with a single
  interpretation of factory signatures shared by planning and acquisition.
  Application containers remain a consumer-side composition choice inside
  factories (see [resources.md](resources.md)); Kaly DI, Symfony DI or any
  PSR-11 container can be used there without being an engine dependency.
- Default execution is sequential (`--workers=1`). Explicit parallelism via
  `--workers=N` uses a supervisor and persistent child workers communicating
  over per-run NDJSON files. Under `--workers > 1`, each test case is treated
  as independent: definitions from the same file may execute in different worker
  processes, execution order is not guaranteed (report order remains
  deterministic), and `Scope::Worker` resources belong to each worker process
  rather than to a test file. Unit granularity and batching are internal
  scheduling details and are not part of the public contract. There is no
  automatic retry and no fail-fast: crashes, timeouts and protocol violations
  fail the run explicitly, while unaffected workers finish their assigned units.
- Cleanup guarantees: on normal completion and cooperative shutdown, worker
  resources are released in reverse acquisition order and the engine removes its
  IPC temp directory. On a hard kill (`SIGKILL`, crash, timeout kill), the
  engine guarantees process termination and IPC temp cleanup, not application
  resource cleanup (such as external database schemas). Use `RunContext::$id`
  and `WorkerContext::$id` to namespace external state so concurrent runs do not
  collide.
- Coverage, native mocking, PHPUnit compatibility, distributed workers and a
  plugin system remain explicit non-goals.
- Internals are not public contracts: discovery, planner, container, runner,
  worker pool/protocol, selectors, Git changes, reporters,
  `Assertions`, `Export` and the CLI application are all `@internal`.

During `0.x`, breaking changes are possible. Record them explicitly in the
changelog and keep migration guidance proportional. Do not claim 1.0-style
stability before it is agreed.
