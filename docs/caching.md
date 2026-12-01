# Explicit success cache (experimental spike)

The success cache is an opt-in spike under economic evaluation. It is not a
release commitment and remains disabled unless `--cache` or `--refresh-cache`
is passed. The uncached run remains the default local behavior and the CI gate.

## Declaring a cacheable test

```php
return [
    test('adds one day across a month boundary', function (): void {
        expect(CivilDate::parse('2026-01-31')->addDays(1)->toString())->toBe('2026-02-01');
    })->cacheable(CivilDate::class),
];
```

`cacheable()` is a contract written by the test author. It means: a successful
case may be reused while its fingerprint is unchanged. The engine does not
prove purity, does not analyze the call graph and does not discover transitive
dependencies. If `CivilDate` delegates behavior to another mutable or
application-specific implementation detail, that dependency belongs in the
declaration too.

The declaration is not limited to strictly pure functions. It also means that
not replaying the test body's effects is acceptable. If a test creates a file,
writes to a socket or mutates shared state, a cache hit does not reproduce
those effects.

## Eligibility

Caching is per `CasePlan`, not per file or definition. A case is eligible only
when all of these hold:

- the definition declares `cacheable()`;
- the case injects no resource, including `RunContext` or `WorkerContext`;
- the dataset contains only scalars and arrays, recursively;
- every declared dependency resolves through a registered Composer
  `ClassLoader::findFile()` without autoloading or executing the class file;
  when the symbol is already loaded, its actual file must be the same file;
- the test is not declaratively skipped.

Only a `passed` result is written. Failures, errors, skips and risky cases are
never cached. Dataset values are encoded into an incremental canonical hash
after validation, preserving types and array order without materializing a
second dataset tree. Objects, closures, resources and recursive structures make the
case ineligible.

Empty `cacheable()` means the author declares no external class dependency;
the test file and environment still participate in the fingerprint.

## Fingerprint inputs

A case key combines:

- the cache schema version;
- the case id and normalized dataset values;
- the execution mode (sequential or parallel), so supervisor fingerprints never
  reuse a result across process-isolation boundaries;
- the test file path and content;
- every declared dependency file path and content;
- the bootstrap path and content, when one is loaded;
- the resources file path and content, when one is loaded;
- `composer.json`, `composer.lock` and `vendor/composer/installed.json` when
  present;
- a conservative execution-environment fingerprint: PHP version and binary,
  OS, SAPI, machine architecture, loaded extension versions, all local ini
  values, the installed kaly-tests version when Composer knows it and the
  kaly-tests source files themselves. Hashing the engine sources keeps path
  repositories and development checkouts honest when their Composer version
  does not change.

The common file/environment part is computed once per definition and shared by
its dataset cases. After execution, input files are hashed again; a success is
not recorded when an input changed during the run.

Files are not watched continuously. If an input changes after it was loaded but
before fingerprinting, the spike cannot reconstruct which content defined the
already-loaded behavior; concurrent modification during startup is outside the
spike contract. Changes after fingerprinting are detected by the post-run hash
check and prevent recording.

Internal or otherwise unresolvable classes make the case ineligible. Helpers,
functions, data files and transitive implementation dependencies are not
discovered. In this spike, a cacheable test must therefore be self-contained
apart from the classes it declares, or the author must accept the contract
risk explicitly.

## CLI behavior

```sh
vendor/bin/kaly-tests --cache
vendor/bin/kaly-tests --refresh-cache
```

- `--cache` reads existing entries and writes new ones for eligible passes.
- `--refresh-cache` ignores existing entries, executes eligible cases and
  renews them.
- Neither option affects `--plan`.
- No option changes the worker protocol, scheduler, `Runtime` or selection.

Entries live in `.kaly-tests/success-cache/` as local immutable JSON files
written through a temporary file and atomic rename. A corrupt, unreadable or
schema-incompatible entry is a miss, never a fatal error. The cache is local
trust state, not a remote or shared artifact. There is no eviction policy in
the spike; remove `.kaly-tests/success-cache/` to reset it completely.

Previous failures are always re-executed, even if reverting the code makes an
old successful fingerprint available again. A cache hit does not clear an
existing failure either: reuse is not fresh execution evidence, so only a real
passing execution can remove that failure. An incomplete failure-history
marker disables reuse for the whole run; fresh executions may still renew
entries, and only a later clean unrestricted run can clear the marker.

## Reporting and measurements

A reused case is printed as `CACHED` rather than `PASSED`. Its current
assertions and durations are zero: historical assertions and historical time
are not mixed into the current run. JSON keeps them separate as
`cachedAssertions` and `cacheAvoidedMs`, with `cacheStatus: "hit"` on the case.

The top-level `cache` object reports hits, misses, forced executions,
ineligible cases, writes, corruption, instability, fingerprinting time, cache
read/write time and estimated avoided execution time. Together with the
existing discovery and planning phases, this is the measurement surface for
deciding whether the mechanism pays for itself.

JUnit has no standard cache concept. A reused passed case carries a
`<system-out>cache hit</system-out>` marker.

## Synthetic economics measured for the spike

These are median values from three local runs of a generated 100-case dataset,
not a performance guarantee. Each costly case slept for 5 ms; each fast case
performed only the assertion. Discovery and planning are intentionally unchanged
by caching. Write time is paid when entries are created or renewed, not on a
hit.

Costly cases (ms):

| Mode | Discovery | Planning | Execution | Fingerprint | Cache read | Cache write | Avoided |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| uncached | 0.5 | 0.9 | 510.7 | 0.0 | 0.0 | 0.0 | 0.0 |
| first `--cache` | 0.5 | 1.0 | 510.2 | 4.3 | 0.2 | 6.5 | 0.0 |
| cache hit | 0.5 | 1.0 | 0.9 | 4.2 | 2.3 | 0.0 | 509.1 |

Fast cases (ms):

| Mode | Discovery | Planning | Execution | Fingerprint | Cache read | Cache write | Avoided |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| uncached | 0.5 | 1.0 | 2.7 | 0.0 | 0.0 | 0.0 | 0.0 |
| first `--cache` | 0.5 | 1.0 | 2.6 | 4.3 | 0.2 | 9.5 | 0.0 |
| cache hit | 0.5 | 1.0 | 0.9 | 4.2 | 2.3 | 0.0 | 1.7 |

The mechanism is economically useful for cacheable cases whose execution cost
clearly exceeds the per-run fingerprint/read cost. It is not a universal speedup:
for very fast tests the cache overhead can exceed the avoided execution. Any
release decision should use these metrics on real application suites.
