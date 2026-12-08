# Public API and compatibility

Kaly Tests is experimental (`0.x`). Keep the public surface deliberately small.
Everything not listed here is an implementation detail, even when PHP
visibility must be `public`; implementation classes carry an `@internal` marker.

## Functions

```php
namespace Kaly\Tests;

function test(string $name, Closure $callback): TestDefinition;
function expect(mixed $actual, string $context = ''): Expectation;
function expectResponse(\Psr\Http\Message\ResponseInterface $response, string $context = ''): ResponseExpectation;
function check(string $description, Closure $callback): void;
function skip(string $reason): never;

/**
 * @param list<TestDefinition> $tests
 * @return list<TestDefinition>
 */
function skipIf(bool $condition, string $reason, array $tests): array;
```

`src/functions.php` is loaded through Composer `autoload.files`.

## Types

| Contract | Namespace | Signature |
| --- | --- | --- |
| `TestDefinition` | `Kaly\Tests\Definition` | `with(array ...$rows): self`, `withNamed(string $name, array $arguments = []): self`, `withDataset(iterable $cases): self`, `skip(string $reason): self` |
| `ResponseExpectation` | `Kaly\Tests\Assertion` | `toHaveStatus(int $expected)`, `toHaveHeader(string $name, string $expected)`, `notToHaveHeader(string $name)`, `toHaveLocation(string $expected)`, `toHaveBody(string $expected)`, `toHaveBodyContaining(string $expected)`, `toHaveJson(mixed $expected)`, `toHaveJsonSubset(mixed $expected)` |
| `Expectation` | `Kaly\Tests\Assertion` | `toBe`, `notToBe`, `toEqual`, `notToEqual`, `toBeTrue`, `toBeFalse`, `toBeNull`, `notToBeNull`, `toBeInstanceOf(string $class)`, `toBeEmpty()`, `notToBeEmpty()`, `toHaveCount(int $expected)`, `toContain(mixed $needle)`, `notToContain(mixed $needle)`, `toHaveKey(int\|string $key)`, `notToHaveKey(int\|string $key)`, `toMatch(string $pattern)`, `toStartWith(string $prefix)`, `toEndWith(string $suffix)`, `toBeGreaterThan`, `toBeGreaterThanOrEqual`, `toBeLessThan`, `toBeLessThanOrEqual` (`int\|float`), `toBeString`, `toBeInt`, `toBeFloat`, `toBeArray`, `toBeBool`, `toBeFile`, `toBeDirectory`, `toThrow(string $expectedClass, ?string $messageContains = null)` |
| `ResourceDefinitions` | `Kaly\Tests\Resource` | `create(): self`, `factory(string $id, Closure $factory, ?Closure $release = null, Scope $scope = Scope::Test): self`, `tag(string $id, string ...$tags): self` |
| `Scope` | `Kaly\Tests\Resource` | Enum cases `Test` (`test`) and `Worker` (`worker`) |
| `RunContext` | `Kaly\Tests\Resource` | `final readonly class`: `string $id`, `string $composition`, `int $workerCount` |
| `WorkerContext` | `Kaly\Tests\Resource` | `final readonly class`: `RunContext $run`, `int $id`, `int $pid` |
| `Runtime` | `Kaly\Tests` | `__construct(ResourceDefinitions $resources)`, `invoke(Closure $callback): mixed` |
| `SelectionConfig` | `Kaly\Tests\Selection` | `create(): self`, `tests(string ...$directories): self`, `map(string $source, string $target): self`, `invalidateOn(string ...$paths): self`, `moduleRoot(string $root): self`, `module(string $module, string ...$dependsOn): self` |
| `WebClient` | `Kaly\Tests\Web` | `__construct(RequestHandlerInterface $handler, ServerRequestFactoryInterface $serverRequestFactory, StreamFactoryInterface $streamFactory, array $server = [], array $allowedOrigins = [])`, `visit(string $uri): self`, `request(string $method, string $uri, array $parameters = [], ?string $content = null, array $server = []): self`, `followRedirect(): self`, `followLink(string $selector): self`, `response(): ResponseInterface`, `currentUrl(): string`, `document(): WebDocument`, `form(string $identifier): WebForm`, `formSelector(string $selector): WebForm` |
| `WebDocument` | `Kaly\Tests\Web` | `count(string $selector): int`, `has(string $selector): bool`, `attribute(string $selector, string $attribute): ?string`, `text(string $selector): string`, `form(string $identifier): WebForm`, `formSelector(string $selector): WebForm` |
| `WebForm` | `Kaly\Tests\Web` | `values(): array`, `value(string $name): mixed`, `hasField(string $name): bool`, `isDisabled(string $name): bool`, `attribute(string $name, string $attribute): ?string`, `submit(array $values = [], ?string $submitter = null): WebClient` |

`TestDefinition` is returned by a test file. `ResponseExpectation` is optional PSR-7 support: `psr/http-message` is a Composer suggestion rather than a mandatory dependency, and its exact semantics are documented in [PSR-7 response expectations](http-assertions.md). `Expectation` accepts the exact
method list above; there is no `__call()` and no generated assertion. `map()`
takes directories or exact files on both sides, matched on a path boundary.

The `Kaly\Tests\Web` types are optional support. They require the
PSR-7/PSR-15/PSR-17 interfaces plus Symfony BrowserKit, DomCrawler and
CssSelector as Composer suggestions rather than mandatory dependencies. Their
exact navigation, document, form and unsupported-operation semantics are in
[Semantic web testing](web-testing.md). `WebDocument` and `WebForm` instances
are obtained through `WebClient`; their constructors and the PSR-15 transport
are implementation details.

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

`DiscoveryError`, `PlanningError` and `PlanningResult` are internal. Definition files
must not produce output; discovery reports unexpected output separately from
PHP warnings, notices and deprecations, preserving file and line details and
restoring the error handler. Discovery failures reach the CLI with exit `2`, except an inventory without any test file,
which is reported as `no_tests_found` with exit `1`. Planning failures are
reported per test with exit `1`. Callers that use those internals directly are
relying on an internal contract.

## CLI

Binary: `vendor/bin/kaly-tests`, package source `bin/kaly-tests`.

| Option | Default | Meaning |
| --- | --- | --- |
| `--tests=DIR` | from `SelectionConfig::tests()`, else `tests` | Restrict the inventory to this directory; maps and modules still come from the selection file |
| `--resources=FILE` | `<tests>/resources.php` | Resource definitions |
| `--selection=FILE` | `<tests>/selection.php` | Selection configuration |
| `--changed[=REF]` | off | Select from working-tree changes, optionally since a Git reference |
| `--failed-history` | enabled unless disabled in `tests/config.php` | Enable failure history for this invocation |
| `--failed-history=FILE` | per resolved resources file: `.kaly-tests/failed.json` for `tests/resources.php`, `.kaly-tests/compositions/<normalized-path>-<hash>.json` otherwise | Enable failure history and use the given store |
| `--no-failed-history` | off | Do not read or write failure history |
| `--incremental` | off | Experimentally reuse complete file-level validation state from a local store |
| `--filter=REGEX` | none | Keep cases whose id matches; a bare value is a literal substring; no match is an invocation error |
| `--without=TAG[,TAG]` | none | Skip plans using any listed resource tag; repeatable, values accumulate |
| `--requires=TAG[,TAG]` | none | Keep only plans using all listed tags; repeatable, values accumulate |
| `--catalog=FILE` | `tests/catalog.md` when present | Load a Markdown test catalog |
| `--no-catalog` | off | Disable test catalog loading |
| `--catalog-check` | off | Inspect catalog implementation completeness without execution |
| `--require-complete` | off | Fail catalog inspection when documented scenarios are missing |
| `--plan` | off | Print the plan without executing, acquiring resources or writing failure history |
| `--mutate=FILE:LINE` / `--mutate=FILE:START-END` | off | Targeted lexical mutation proof for the selected tests |
| `--require-detected` | off | With `--mutate`, exit `1` when any generated mutation survives |
| `--mutation-timeout=SEC` | `30` | Bound every isolated mutation-proof execution |
| `--workers=N` | `1` | Run up to `N` persistent worker processes (`1` stays sequential in-process) |
| `--worker-timeout=SEC` | `600` | Worker inactivity watchdog in seconds (`0` disables) |
| `--json=FILE` | none | Write a JSON report; with `--plan`, a plan document |
| `--junit=FILE` | none | Write a JUnit XML report grouped by composition and logical test file; ignored with `--plan` |
| `--events=FILE` | none | Write incremental public NDJSON execution events |
| `--progress` | off | Write throttled human-readable execution progress to stderr |
| `--slowest=N` | `5` | Display up to `N` slowest executed cases and costliest resources in the final text report (`0` disables these sections) |
| `--allow-risky` | off | Accept cases that executed no assertion |
| `--bootstrap=FILE` | none | Load a project bootstrap after the package autoloader and before discovery |
| `--id=ID` | none | Run one exact test or dataset case identity, or, with an active catalog, the definition implementing a catalog scenario (`--id=Q04`); no regex or substring matching |
| `--help`, `-h` | | Print usage |

The optional `tests/config.php` at the project root returns an array with one
supported key, `failedHistory` (boolean, default `true`). Explicit history
options override the project preference. The last of `--failed-history` and
`--no-failed-history` determines whether history is enabled when both are given.
`--failed-history=FILE` supplies a path and enables history unless
`--no-failed-history` is in effect. Invalid configuration exits with `2`.

Exit codes: `0` success, help, or an empty selection explained by a reason;
`1` test failures, an incomplete run, `no_tests_found`, risky tests without
`--allow-risky`, or planning errors; `2` invalid invocation, configuration,
discovery or Git context.

One positional `FILE` or `FILE:LINE` argument selects a single `.test.php` file
inside the configured inventory. `FILE` runs every definition in that file;
`FILE:LINE` runs the definition whose declaration line matches exactly, or whose
callback source range contains the line. It is an error when the line resolves to
zero or several definitions. `--id=ID` instead selects one exact final identity: a
test identity selects all its dataset cases, while an exact case identity selects
only that case. With an active catalog, a bare scenario identifier such as `Q04`
resolves to the identity of its one implementing definition; see
[catalog.md](catalog.md#targeting-a-scenario). Neither form is a substring or regular-expression match. Targeted
selection cannot be combined with `--changed`, `--tests`, `--filter`, `--without`,
`--requires`, or each other. Explicit unknown targets, lines and identities exit
with `2` rather than widening to the full suite.

A targeted run is a restricted run. It never prunes failure-history entries from
files it did not discover, never clears the incomplete full-run marker and never
claims full inventory validation. Its `scope.selection` is `targeted` and
`inventoryRestricted` is `true`.

### Targeted mutation proof

`--mutate=FILE:LINE` or `--mutate=FILE:START-END` switches the CLI to a
targeted mutation proof. Ordinary test selection arguments are
forwarded to each execution; for example
`vendor/bin/kaly-tests --mutate=src/Price.php:42 tests/Price.test.php` mutates
supported operators on line 42 and runs that test file after a passing baseline.
`--require-detected` is optional strict regression validation: the command exits
`1` when any generated mutation survives. Without it, survivors are reported as
evidence but do not by themselves fail a mechanically valid proof. Explicit test
targeting is required through a positional file, `--id`, `--filter` or `--tests`.

Mutation mode uses PHP's native tokenizer, requires no additional dependency,
applies one independent token replacement at a time, checks PHP syntax before
execution, executes every mutation sequentially in a fresh CLI process bounded
by `--mutation-timeout` (default `30` seconds), restores the original
source byte for byte and finishes with another baseline on the successful path. A run containing no
passing behavioral case or a risky assertion-free case is invalid proof
evidence even when `--allow-risky` is forwarded. It acquires a proof lock in
`.kaly-tests/proof` and journals enough state to recover an interrupted
mutation on the next invocation. A concurrent source modification is never
overwritten silently when the conflict is detected. Because unrelated tools do
not acquire the proof lock, use mutation mode only with exclusive local access
to the workspace.

Failure history is forced off for nested executions. `--changed`, `--plan`,
`--junit`, `--events`, incremental validation and the hidden worker mode are
rejected in mutation mode. In this mode `--json=FILE` writes a `schemaVersion: 1`,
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
stdout. Selection diagnostics, warnings, history pruning and configuration
errors go to stderr. No diagnostic is printed to stdout before the tests run.

The final text report includes compact current-run performance visibility. By
default, `Slowest cases` lists up to five executed cases ranked by total
measured duration and displays acquisition, test and cleanup durations
separately. Exact case identities are preserved, including dataset suffixes;
duration ties use identity order, so sequential and parallel reports remain
deterministic. Validation-reused results and cases with no measured execution
duration are excluded. `Resource costs` uses the existing aggregate
`resourceStats` to list the resources with the highest acquisition plus cleanup
time, including their scope and acquisition counts. Resource acquisition timings
are inclusive of dependency acquisition, may overlap across cases or workers,
and must not be interpreted as additive exclusive costs or total wall-clock
time. `--slowest=N` changes the row limit for both sections and `--slowest=0` omits them. Each section is omitted when it
has no eligible row. This reporting reuses measurements from the current run
only and never changes selection, scheduling, assertions, validation reuse,
statuses or exit codes.

`--incremental` requires real execution of the resolved inventory and a usable Git worktree. It is rejected before project loading when combined with
`--changed`, `--plan`, `--filter` or targeted execution. Reports identify this mode as `selection: "incremental"`. It records successful
complete test-file validation in local JSON state, uses Git's tracked/non-ignored workspace inventory as the snapshot boundary and the ordinary selection
configuration and failure history to identify affected files on later runs, invalidates attempted
scopes before execution, serializes state updates and rechecks workspace inputs
before publishing new records. Reused cases are explicit provenance, never fresh
execution records, and a run containing them cannot clear the incomplete-run marker. The detailed experimental contract is in
[Incremental validation](incremental-validation.md).
`--json`, `--junit` and `--events` must use distinct files. Final JSON and
JUnit reports are written through an exclusively created temporary file and then
published; `--events` remains progressive because partial events are part of its
contract.

`tests/catalog.md` is loaded automatically when present, unless `--no-catalog`
is used. `--catalog=FILE` overrides that conventional path and must be readable.
Catalog parsing is supervisor-only. `--catalog-check` requires an available
catalog and the unrestricted inventory; selection, targeting, filtering,
execution, failure-history, incremental-validation and worker options are rejected, including
`--allow-risky`, `--failed-history`, `--incremental` and `--worker-timeout` when explicitly supplied.
It discovers and plans the inventory without acquiring resources, executing
callbacks, starting workers or
using failure history or incremental state. `--require-complete` changes only the treatment
of missing implementations. See [Test catalogs](catalog.md).

`--bootstrap` is optional. Its path is resolved relative to the current working
directory unless absolute. The CLI loads it after argument validation and
before the resource and selection definitions, so a project autoloader is
available to both. It does not replace the Composer autoloader. A normal
Composer installation does not need it. `--help` is answered before the
bootstrap. A bootstrap that throws is reported as a configuration error and
exits with `2`. A changed bootstrap inside the workspace invalidates
`--changed`.

## JSON and JUnit reports

`--json=FILE` writes a document with `schemaVersion: 1`, `kind: "run"`,
`runId` (the current invocation), `composition`,
`workerCount`, `totals`, `phases`, `planningErrors`, `runtimeErrors`, `missing`,
`emptyReason`, `scope`, `workerResources`, `workers`, `resourceStats`,
`selection` (or `null` without `--changed`) and `tests`.
`totals.expected` counts the planned cases and `missing` lists the planned ids
that produced no terminal result; the text report prints a `MISSING` line for
each one and the run exits with `1`.

`workers` lists per-worker summaries (`id`, `pid`, `cases`, `durationMs`,
`busyMs`, `idleMs`, `status`, `exitCode`, `started`). `started` means the worker completed its protocol hello; compare it with `workerCount` when diagnosing startup failures. `resourceStats` aggregates per
resource (`scope`, `acquisitions`, `acquisitionMs`, `cleanupMs`). Resource
`acquisitionMs` is inclusive of dependency acquisition; aggregated rows may
overlap and are not additive exclusive costs or total wall-clock time. Each test
exposes `id`, `status`, `message`, `location`, `failureKind` (`test-assertion`,
`resource-assertion` or `null`), `assertions`, `durationMs`,
`acquisitionMs`, `testMs`, `cleanupMs`, `resources`, `workerId`, `evidenceStatus`
(`validation-reuse` or `executed`), `evidenceAssertions`, `evidenceAvoidedMs`, `evidenceSource` and
`evidenceProducer`, `definitionLocation` and `callbackLocation`. When a test
catalog is active, each result also exposes `catalog` as `{id, title}` or `null`;
the field is omitted when no catalog is active. Dataset cases inherit their
parent definition metadata. Catalog metadata is presentation metadata only and
never changes execution identity.

`--junit=FILE` writes JUnit XML generated from the consolidated supervisor
result; a validation-reused passed case carries `<system-out>validation reuse</system-out>`. `<testsuites>` is named after the composition and `<testsuite>` elements
are grouped by logical test file (never by worker process), so CI test
identities remain stable across sequential and parallel runs.

`emptyReason` is `no_workspace_changes`, `no_relevant_changes`,
`excluded_by_filters` or `no_tests_found`, or `null` for a non-empty run.
`definitionLocation` exposes the logical declaration `file` and `line`;
`callbackLocation` exposes the executable closure `file`, `startLine` and
`endLine` when reflection can determine them. Files inside the project are
project-relative; unknown values remain explicit `null` values. These locations
are navigation metadata, never part of the test identity. The existing failure
`location` is unchanged and remains assertion-specific.

## Execution events and progress

`--events=FILE` opts in to one newline-delimited JSON event stream for that
invocation. The file is written incrementally and flushed as events are emitted;
it is not generated from the final report. In parallel mode the supervisor owns
the public stream: workers never append to it directly. The event path is
independent from the internal worker protocol and does not change stdout or
stderr. The parent directory must already exist. If the file cannot be opened,
the invocation fails before execution. If encoding, writing or flushing fails
after the stream was opened, the first failure is remembered, the stream is
disabled, execution and cleanup continue normally, failure history is still
updated, and the CLI exits with `2` after reporting the consolidated result.
Because no later `run:finish` is written, the partial stream is never advertised
as complete.

Every line is a JSON object with `schemaVersion: 1`, the invocation `runId`, a
contiguous monotonic `seq`, an `event` type and non-negative `elapsedMs`. Event
types are:

- `run:start`: workers requested and whether this is a plan-only invocation.
- `selection:complete`: selected path count plus the existing selection scope (`selection`, `inventoryRestricted`, `filtered`).
- `plan:complete`: definition and case counts, planning-error count and worker count.
- `case:start`: logical case `id` and `workerId`.
- `case:result`: logical case `id`, terminal `status`, `workerId`, assertion and duration information, `evidenceStatus`, failure `message`, assertion `location`, `definitionLocation` and `callbackLocation` using the same normalization as the JSON report.
- `worker:error`: worker or supervisor diagnostic identity, message and optional `workerId`.
- `run:finish`: exit code, success flag, consolidated outcome counters, assertion count, missing-case count, planning/runtime error counts, reused-validation count, `emptyReason` and planned case count. Empty selections use zero counters plus their non-null `emptyReason`; plan-only runs use zero outcome counters because no case execution was requested.

A terminal `case:result` is emitted only when the supervisor accepts the result.
`case:start` means that the runner started processing a planned case. A
declaratively skipped case can therefore have both events without executing its
callback. A validation-reused case has `evidenceStatus: "validation-reuse"` and
no `case:start`: it did not execute in this run. Cases without reused evidence
use `evidenceStatus: "executed"`; for a terminal error synthesized after a
worker crash this means "not reused", not proof that the callback completed.
Reused passed cases remain inside the passed totals and are also reported in
`reused`. Worker crashes, timeouts and protocol failures produce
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
reused and risky cases. If a run finishes incomplete, a final progress line shows
the actual completed count and missing cases without pretending that 100% was
reached. It has no terminal-UI dependency, does not estimate completion time,
does not use persistent duration history and does not change the final report.

`scope` reports `selection` (`full`, `changed` or `targeted`), `inventoryRestricted` and
`filtered`, so an agent can tell a full run from a selected or filtered one.
This schema is an experimental output for tooling, not a frozen format; changes
are recorded in the changelog.

### Plan documents

With `--plan`, `--json=FILE` writes a plan document instead of an execution
report. Both documents carry `kind` (`run` or `plan`) and the same `selection`
representation. A plan never acquires resources, writes failure history or
produces a JUnit report.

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
        "filtered": true
    },
    "resourceScopes": {
        "Kaly\\Tests\\Examples\\InvitationRepository": "test",
        "Kaly\\Tests\\Examples\\Clock": "worker",
        "Kaly\\Tests\\Examples\\InvitationService": "test"
    },
    "totals": {
        "definitions": 1,
        "cases": 1,
        "planningErrors": 0
    },
    "tests": [
        {
            "id": "examples/invitations/service.test.php::each scenario starts with an empty invitation store",
            "file": "examples/invitations/service.test.php",
            "resources": [
                "Kaly\\Tests\\Examples\\InvitationRepository",
                "Kaly\\Tests\\Examples\\Clock",
                "Kaly\\Tests\\Examples\\InvitationService"
            ],
            "tags": [],
            "cases": 1,
            "caseIds": [
                "examples/invitations/service.test.php::each scenario starts with an empty invitation store"
            ],
            "line": 30,
            "declarationLocation": {
                "file": "examples/invitations/service.test.php",
                "line": 30
            },
            "callbackLocation": {
                "file": "examples/invitations/service.test.php",
                "startLine": 30,
                "endLine": 32
            },
            "skip": null
        }
    ],
    "planningErrors": [],
    "emptyReason": null
}
```

The example above is the output of
`php bin/kaly-tests --tests=examples/invitations --filter="each scenario" --plan --json=plan.json`
from a development checkout.
Timings and the run id vary between runs.

`runId` identifies the current invocation; a plan and the execution that follows
it get different ids. `phases` keeps the selection, discovery and planning
timings; the execution, acquisition, test and cleanup phases are `0` because a
plan runs nothing.

`totals` counts planned definitions, planned cases and planning errors.
`tests` lists each planned definition with its file, declaration line,
`declarationLocation`, `callbackLocation`, the union of its case
resources, its tags, its case count and ids, and an optional skip reason.
`planningErrors` keeps the per-test `id` and `message`; a plan with errors exits
with `1` and still writes the document.

`resourceScopes` maps every registered resource referenced by the planned cases
to its lifetime (`worker` or `test`), transitive dependencies included. It covers
the filtered plan, not the whole inventory. A plan with no planned test writes
`{}`; runtime contexts are provided by the runtime, not by the composition, so
they are absent from the table.

An empty selection writes a plan document too, with `tests: []`, an
`emptyReason` and the selection that produced it (`no_workspace_changes`,
`no_relevant_changes`, `excluded_by_filters` or `no_tests_found`). With an
active catalog, each planned definition also exposes `catalog` as `{id, title}`
or `null`; without a catalog the field is omitted.

### Catalog reports

With `--catalog-check`, `--json=FILE` writes a distinct document with
`schemaVersion: 1` and `kind: "catalog"`. Its top-level fields are `catalog`
(`path` and content `sha256`), `inventoryComplete`, `inventoryStatus`,
`totals`, `scenarios`, `uncataloged` and `diagnostics`. Totals count
`documented`, `implemented`, `missing`, `unknownPrefixes`, `unknownScenarios`,
`invalidReferences`, `duplicateImplementations` and `uncataloged` definitions.
Scenario entries use implementation-inventory statuses (`implemented`,
`missing` or `unknown` for an invalid inventory), never execution statuses,
and list implementation ids plus source file and line. Diagnostics are objects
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
CLI exits with `2` rather than overwriting the failure history, incremental
validation state, `tests/config.php`, the active catalog, the resolved
bootstrap/resource/selection definitions, an existing test definition file in
the inventory, or a Git-tracked workspace file. This is protection against
operator mistakes, not a security sandbox: a report path may still replace an
existing untracked report from a previous run. The failure-history protection
remains especially important because a plan would otherwise replace the store
with a planning document, and the next `--changed` run would silently lose the
failures it should reselect.

## Experimental incremental validation

`--incremental` is a local development-workflow optimization. It uses test files
as validation scopes, Git's tracked/non-ignored workspace inventory as the snapshot
boundary, the ordinary selection configuration as the impact
boundary and `.kaly-tests/incremental.json` as the default local store. The
optional `tests/incremental.php` project contract can declare a PHP version,
validation epoch and required service versions. Observed environment values are
recorded as provenance.

There are no per-case reuse annotations, class dependency declarations, Git
Notes transport, remote cache or worker evidence attestations. Full fresh
validation remains the independent integration safety net. See
[Incremental validation](incremental-validation.md).

## Compatibility

- Minimum PHP: 8.3.
- Kaly DI: `^0.6` is the supported dependency range. The supported minimum and
  latest 0.6.x releases are verified by the contract suite, not merely by
  callable signatures. The engine uses only `Kaly\Di\Injector`.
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
  plugin system remain explicit non-goals. Incremental validation in
  [Incremental validation](incremental-validation.md) is experimental, not
  production-proven or a release commitment.
- Internals are not public contracts: discovery, planner, container, runner,
  worker pool/protocol, selectors, Git changes, failure history, reporters,
  `Assertions`, `Export` and the CLI application are all `@internal`.

During `0.x`, breaking changes are possible. Record them explicitly in the
changelog and keep migration guidance proportional. Do not claim 1.0-style
stability before it is agreed.
