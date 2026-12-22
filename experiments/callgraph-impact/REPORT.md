# Callgraph impact-analysis probe

Date: 2026-12-22
Versions compared: callgraph 1.8.0 and 1.9.1, Linux x86_64 release binaries
Harness: [probe.py](probe.py); structured measurements: [measurements.json](measurements.json).

## Goal and boundary

This experiment validates whether callgraph 1.9.1 can act as a richer external
fact producer for impact-aware test selection. It does not make callgraph a
runner dependency and does not test a replacement for discovery, planning or
execution.

The intended boundary remains:

1. callgraph produces static facts: symbols, references, calls, closures,
   attributes and explicit uncertainty markers;
2. kaly-tests owns the executable test inventory, resource composition,
   inheritance expansion, selection widening and execution verdicts;
3. a complete graph traversal is evidence about traversal mechanics only, not
   proof that selection is exhaustive.

## Method

The harness creates a small Git fixture containing:

- `AppointmentService`, `AppointmentRepository` and `ClockInterface` in a
  `Probe\Booking` namespace;
- one named factory (`BookingResources::appointmentService`) and equivalent
  anonymous factories in `resources.php`;
- a first-class callable reference, `BookingResources::appointmentService(...)`;
- one functional `test('functional cancellation', function (...) { ... })` test;
- one attributed class test using `#[Test]` and `#[Dataset(cases: ...)]`;
- one abstract inherited contract plus one concrete child test class;
- one unresolved dynamic dispatch, `$service->{$method}(42)`;
- one ten-level call chain for traversal-limit measurement.

Six mutations are then applied in independent workspaces:

| Scenario | Mutation | Question |
| --- | --- | --- |
| `service_method` | Change `AppointmentService::cancel` | Direct callers, closures, attributes and inherited declarations |
| `repository_method` | Change `AppointmentRepository::find` | Reverse traversal through one application layer |
| `constructor_contract` | Change the service constructor signature | Factory and resource-graph propagation |
| `dynamic_dispatch` | Change `cancel` while a dynamic dispatcher exists | Whether unresolved dynamic calls affect certainty |
| `syntax_error` | Change `cancel` and add a syntactically broken test file | Machine-readable unanalyzed/unmapped input |
| `deep_chain` | Change the root of a ten-level call chain | Explicit truncation at the traversal hop limit |

The same fixture and mutations are analyzed by both versions. A separate smoke
test clones the committed `kaly-tests` repository, inserts one comment in
`Runtime::invoke`, and measures cold and warm `impact` runs.

To reproduce the measurements, install the two release binaries and run the
harness:

```sh
for version in 1.8.0 1.9.1; do
    mkdir -p "$HOME/.cache/callgraph-versions/v$version"
    curl -fsSL -o "/tmp/callgraph-$version.zip" \
        "https://github.com/GeRiY/callgraph/releases/download/v$version/callgraph-linux-x86_64.zip"
    unzip -qo "/tmp/callgraph-$version.zip" -d "$HOME/.cache/callgraph-versions/v$version"
done

python3 experiments/callgraph-impact/probe.py
```

Alternatively set `CALLGRAPH_180` and `CALLGRAPH_191` to existing binaries.
`KALY_CALLGRAPH_WORKDIR` changes the disposable workspace location; a non-empty
workspace must carry the probe ownership marker before any fixture directory is
recreated.

## Capability comparison

| Fact or behavior | 1.8.0 | 1.9.1 | Selection consequence |
| --- | --- | --- | --- |
| Exact functional-test closure identity | No: calls are attributed to `__top__` | Yes: `{closure@12}` plus `test('functional cancellation')` | 1.9.1 can join impact results to exact functional test identities |
| Typed closure parameters | No structured closure node | Yes: `AppointmentService $service` on the closure | Dependency metadata no longer needs a local closure parser |
| Anonymous factory nodes | No | Yes: `factory(AppointmentService::class)` with typed parameters and return type | Anonymous factories can participate in a static resource graph |
| First-class callable references | Not recognized as callers | `BookingResources::appointmentService(...)` is a resolved reference edge | Named factories passed by reference remain visible |
| PHP attributes | Absent | FQN, named arguments and lines for `#[Test]` / `#[Dataset]` | Static test metadata can be joined without a second attribute parser |
| Canonical symbol identity | Absent | `fqn` plus `<file>#<fqn>` ids | Cross-tool joins become much less ambiguous |
| Indirect class-test discovery in the fixture | Misses both class-based tests | Finds both class-based tests at level 2 | 1.9.1 materially improves multi-layer reverse traversal |
| Executable inherited test expansion | No in both versions | No: the declaration class is reported, not the concrete child | kaly-tests must still expand inherited contracts through its inventory |
| Constructor-change test selection | No tests in both versions | No tests, but all three factory-side callers are visible | Resource propagation remains kaly-tests-owned; callgraph does not infer injection consumers |
| Traversal completeness | Absent | Explicit `complete` / `truncated` / `reasons` / `visited` | Truncation can now trigger conservative widening |
| Unanalyzed and unmapped input | No dedicated top-level fields | Explicit `unanalyzed` and `unmapped` arrays | Parse/input uncertainty can trigger conservative widening |
| Dynamic-call uncertainty in `impact` | No field | Field exists, but remains `0` in the dynamic fixture | `traversal.complete` must not treat unresolved dynamic dispatch as safe |

## Scenario results

### 1. Functional tests and closures

For a direct change in `AppointmentService::cancel`, both versions report the
same three files:

- `tests/AppointmentTest.php`;
- `tests/BookingContract.php`;
- `tests/booking.test.php`.

The difference is identity precision. In 1.8.0 the functional test caller is
`__top__`, so the only reliable selector is the file. In 1.9.1 it is:

```text
tests/booking.test.php#Probe\Tests\{closure@12}
label: test('functional cancellation')
role: test
params: AppointmentService $service
```

The outgoing `$service->cancel(42)` call is also attributed to `{closure@12}`
rather than the top level. This is enough to connect a reverse impact result to
one functional test definition instead of selecting the whole file only because
one closure may be affected.

Parameter types are still source-level strings using imported short names. The
outline provides the import map, but a consumer still has to normalize
`AppointmentService` through that map when it needs a canonical type key.

### 2. Factories and transitive resource dependencies

For `AppointmentRepository::find`, the call chain is:

```text
test -> AppointmentService::cancel -> AppointmentRepository::find
```

Version 1.8.0 reports the functional test file at level 2 but misses both
class-based test declarations. Version 1.9.1 reports all three at level 2,
with canonical ids and attributes. This is a fixture result, not a universal
completeness proof, but it is a significant behavioral difference for the exact
shape relevant to kaly-tests.

For the constructor-contract mutation, neither version selects any test. That
is expected: tests receive `AppointmentService` as an injected resource and do
not instantiate it. Version 1.9.1 nevertheless reports three factory-side
callers:

- `resources.php::__top__` through the `AppointmentService::class` resource reference;
- `resources.php::{closure@24}` for the anonymous factory;
- `BookingResources::appointmentService` for the named factory.

Separately, the outline resolves `BookingResources::appointmentService(...)`
as a first-class callable reference to `Probe\Booking\BookingResources::appointmentService`.

The anonymous factory closure carries:

```text
label: factory(AppointmentService::class)
params: AppointmentRepository $repository, ClockInterface $clock
returnType: AppointmentService
```

This is the important 1.9.1 improvement. The resource edge can now be read as
structured static data instead of inferred from formatted call arguments. But
the last propagation step — from the resource type `AppointmentService` to the
tests that consume that resource — is not a callgraph edge. It remains a
kaly-tests resource-inventory decision.

### 3. Inheritance and attributes

Version 1.9.1 exposes the attributes exactly enough for static inventory work:

```text
#[Test]                         fqn: Kaly\Tests\Test
#[Dataset(cases: '...')]        fqn: Kaly\Tests\Dataset, named argument preserved
```

Both versions report the inherited contract at its declaration:

```text
Probe\Tests\BookingContract::cancellationContract
```

Neither version reports the concrete executable child:

```text
Probe\Tests\InheritedAppointmentTest
```

This is not a failure of canonical identification. It is a semantic boundary:
impact analysis finds the method containing the call, while executable test
identity belongs to inheritance-aware discovery. Version 1.9.1 helps because the
child outline records `extends: Probe\Tests\BookingContract`, but the expansion
from declaration to concrete child must remain in the kaly-tests inventory.

Attributes also do not evaluate dataset rows. They preserve static arguments;
interpretation remains runner-owned.

### 4. Uncertainty and fallback

The deep-chain scenario gives the clearest improvement. Version 1.8.0 simply
returns no tests after the first visible caller. Version 1.9.1 returns no tests
as well, but says:

```json
{
  "complete": false,
  "truncated": true,
  "reasons": ["max_hops"],
  "visited": 9,
  "maxHops": 8
}
```

That is directly actionable: selection can widen instead of treating the empty
test set as evidence.

The syntax-error scenario is similarly explicit in 1.9.1:

```json
"unanalyzed": [
  {"file": "tests/broken.test.php", "reason": "syntax_error", "line": 6}
],
"unmapped": [
  {"file": "tests/broken.test.php", "changed": [[1, 6]], "removedAfter": []}
]
```

However, top-level `traversal.complete` remains `true` in that scenario. This
is logically consistent — the traversal itself finished — but it means a
consumer must check `traversal`, `unanalyzed` and `unmapped` together.

The dynamic-dispatch result is the main caution. The outline correctly exposes:

```text
DynamicCancellation::cancel
  dynamic_call $service->{$method}
```

Yet when `AppointmentService::cancel` changes, 1.9.1 reports:

```text
traversal.complete = true
uncertainEdges = 0
tests = only the three certain static callers
```

The dynamic test is absent, as expected from static analysis. More importantly,
the unresolved edge is not encountered during reverse traversal, so it does not
increment `uncertainEdges`. Therefore `uncertainEdges = 0` is not evidence that
no relevant dynamic dispatch exists. A conservative selector must independently
treat relevant `dynamic_call` facts as uncertainty, or widen when it cannot
prove they are irrelevant.

## Real kaly-tests smoke

Changing one line inside `Runtime::invoke` in a clone of this repository made
both versions report the same two callers as tests:

- `tests/contracts/engine.php`;
- `tests/contracts/parallel.php`.

Those are independent contract harnesses, not executable Kaly test definitions.
This is exactly why callgraph's `tests` array cannot be consumed as the test
inventory. It is a useful static candidate set, but kaly-tests must filter it
through executable discovery rules.

Single-run process timings on this VM, not a benchmark:

| Version | Cold impact | Warm impact, identical second run |
| --- | ---: | ---: |
| 1.8.0 | 100.0 ms | 50.0 ms |
| 1.9.1 | 90.6 ms | 49.9 ms |

The warm results are consistent with the previously observed tens-of-ms scale
for this repository. They do not measure CI selection end to end.

## What 1.9.1 can remove from experiment-specific logic

For an external kaly-tests selection prototype, 1.9.1 makes these local
extractors unnecessary:

- closure discovery and source-range assignment;
- functional test labels for `test(...)` closures;
- typed parameter extraction for closures;
- anonymous-factory dependency extraction;
- first-class callable reference detection;
- attribute name, FQN, argument and line extraction;
- ad hoc symbol joining by file, class and method when canonical ids are enough;
- traversal-limit detection based on assumptions or output scraping.

## What must remain kaly-tests-owned

The probe does not justify removing these responsibilities:

- executable test discovery and the distinction between tests, support files
  and independent harnesses;
- expansion of inherited test declarations to concrete executing classes;
- dataset instantiation or interpretation of attribute arguments;
- resource acquisition semantics and factory-to-test dependency propagation;
- canonical type normalization through imports when parameter strings use short
  names;
- conservative widening for dynamic calls, unsupported files, ambiguous maps,
  missing inventory entries or runner-specific uncertainty;
- the final safety verdict. A green selected run remains evidence only for the
  explicit selected scope; full runs remain the CI safety net.

## Conservative selection rule validated by the probe

A consumer should treat impact output as incomplete whenever any of these is
true:

```text
traversal.truncated == true
unanalyzed != []
unmapped != []
a relevant dynamic_call cannot be ruled out
the changed symbol or caller cannot be joined to the executable inventory
```

Only after those checks can certain static callers be mapped to candidate
tests, expanded through inheritance and resources, and executed as a narrowed
selection. Otherwise the correct fallback is wider selection or a full run.

## Conclusion

Callgraph 1.9.1 is a substantial improvement over 1.8.0 for this use case. The
most valuable changes are not only the new machine fields: closure attribution
also changes reverse traversal quality in the fixture, letting indirect class
tests be found where 1.8.0 missed them.

The release is sufficient for a serious selection prototype because it provides
structured facts that previously required fragile local parsing. It is not
sufficient as an autonomous test selector. The decisive architecture remains
the intended one: callgraph supplies static evidence; kaly-tests owns inventory,
resources, uncertainty policy and execution.
