# Portable validation evidence (experimental)

This experimental feature provides durable validation evidence rather than a traditional success cache. A cache is disposable local state; evidence is the record that a precise behavior was really executed successfully under identifiable inputs and conditions. The objective is complete validation with the minimum necessary execution, not merely faster selection.

The model is deliberately small:

- **Fingerprint**: the effective inputs and execution conditions that determine whether evidence remains valid.
- **Evidence**: the result of a real passing execution, with its original provenance.
- **Verification**: the decision to accept compatible evidence or execute the case again.

Git Notes is only the first transport mechanism. It is not the product model, and the runner never fetches, writes or pushes Git notes automatically.

## Parallel implementation findings

The pre-parallel implementation fingerprinted evidence in the supervisor before dispatch. That was sufficient for sequential execution because the supervisor process was the execution process, but it could not attest parallel execution conditions: workers are separate PHP processes, the worker command cannot reproduce every arbitrary PHP `-d` option or runtime INI mutation, bootstrap code may alter process state, and tests or bootstrap code may vary behavior by worker. A supervisor-side fingerprint therefore described the supervisor, not the process that actually executed the case.

The implementation chooses the smallest safe architecture: workers measure their own effective validation environment after bootstrap/resource loading and report it before receiving work; the supervisor barriers evidence-enabled dispatch until startup settles; reuse and production proceed only for one homogeneous worker environment. This avoids speculative per-worker scheduling and avoids pretending that sequential and parallel execution are equivalent. Heterogeneous or unverifiable workers are a safe miss, not a failure of validation: cases execute and no evidence is written.

Environment measurement is split into immutable process conditions and mutable PHP configuration. The expensive immutable measurement (including engine files) happens once at worker startup and only when evidence is enabled; ordinary parallel execution does not scan or hash engine sources. Around every case the worker rechecks only the mutable configuration component. Drift before or during a case is a runtime error for evidence-enabled execution, disables publication and prevents previously accepted reuse from making that invocation successful. This does not prove test purity: a test can change hidden external state or mutate and restore configuration inside one case. It only closes the process-local mutable-environment gap that can be observed by PHP configuration.

Before workers start, the supervisor records the validation input fingerprint. When worker environments are known, it fingerprints those inputs again. A mismatch disables reuse and production because a worker may already have loaded an earlier version while the supervisor would otherwise attest the later one. This narrows the startup mutation window; it is not a transactional filesystem snapshot and cannot detect a change that is reverted inside the window or a racing write after the second read.

## Author contract

```php
test('normalizes a name', function (): void {
    // ...
})
    ->reusable(NameNormalizer::class)
    ->dependsOnFiles(
        'templates/name.php',
        'fixtures/names.json',
    );
```

`dependsOnFiles()` is optional and declares exact project-relative file inputs. It never implies reuse eligibility by itself; `reusable()` remains the explicit opt-in. Arbitrary strings passed to `reusable()` remain class names only, so dependency types stay unambiguous.

`reusable()` means:

> The author permits reuse of a successful validation when its relevant inputs and execution conditions remain equivalent.

The engine does not prove purity and does not discover transitive dependencies, helper functions or side effects. Today the validation boundary is the test file, bootstrap/resources inputs, Composer metadata, the declared classes, the dataset and the execution environment. Future versions may derive part of that boundary from broader application-level dependency declarations; `reusable()` is not intended to freeze an exhaustive class list as the permanent model.

The author also guarantees that the result does not depend on the absolute checkout path or on inputs not represented in the fingerprint.

In this first restrictive parallel contract, reusable dataset construction must be deterministic and independent of process identity, execution order, concurrently executing scenarios, mutable worker state and supervisor/worker bootstrap differences. Workers report the dataset fingerprint of the arguments they actually reconstructed; freshly produced evidence is rejected when it differs from the supervisor fingerprint. Reused cases are not sent to workers, so reuse relies on this documented deterministic-construction contract rather than general distributed planning. If an application cannot guarantee that property, its cases must not be marked reusable in parallel evidence runs.

## Producing evidence

```sh
vendor/bin/kaly-tests --write-evidence=evidence.json --evidence-producer=ci
```

Parallel production uses the same artifact format:

```sh
vendor/bin/kaly-tests --workers=4 --write-evidence=evidence.json --evidence-producer=ci
```

This performs real execution and writes a compact deterministic JSON artifact. Only passed, stable, eligible cases become evidence. A failed run writes no evidence artifact. Reused cases are never rewritten as fresh executions. Evidence cannot be written in `--plan` mode. A successful but empty selection writes an empty manifest, so automation never confuses a stale artifact with the current result; a failed inventory writes nothing.

The manifest schema is experimental (currently version 2):

```json
{
  "schemaVersion": 2,
  "commit": "<commit-that-contextualizes-the-run>",
  "producer": "ci",
  "cases": {
    "tests/date.test.php::adds days": {
      "<evidence-key>": {
        "assertions": 1,
        "provenance": {"commit": "<original-execution-commit>", "producer": "<original-producer>"}
      }
    }
  }
}
```

The contextual commit lets Git transport and discover the manifest. It is **not** part of the case fingerprint: an unrelated new commit does not invalidate evidence. Volatile durations and timestamps are excluded so repeating the same validation produces the same document.

### Producer and publisher are distinct

The top-level `producer` identifies the writer/publisher of the manifest. Each record's `provenance.producer` identifies the producer of the original execution. `--trust-producer` filters **every record by its original producer**. In a mixed manifest, approved records may be reused while records originating from another producer execute again; rewriting or republishing a manifest does not launder evidence origin.

Publisher trust still matters operationally: control who may run the aggregation job and who may write the notes ref. There is no cryptographic trust infrastructure in this spike; both producer values are explicit metadata, not signatures.

### Safe publication

Explicit CI automation may attach and publish evidence:

```sh
git notes --ref=kaly-tests add -F evidence.json HEAD
git push origin refs/notes/kaly-tests
```

Safe publication rules:

- Publish only after the evidence-producing command exits successfully and writes the artifact in the same run. A failed, risky, incomplete or unstable run writes no evidence; never publish an artifact left by an earlier run.
- Prefer a clean checkout. Covered file contents are fingerprinted even in a dirty tree, but the contextual commit no longer describes the whole workspace. Treat evidence produced in a dirty workspace as local-only unless the dirty state is itself part of a controlled experiment. The runner checks that `HEAD` does not change during the run; it does not prove that the workspace was clean.
- Matrix jobs should upload evidence artifacts, not write notes concurrently. A single trusted aggregation job should collect them, complete validation if needed, and publish once. Concurrent writers for the same commit create avoidable notes conflicts.
- Do not force-push notes. If publication is rejected, fetch and reconcile intentionally; independent commits can coexist as separate notes, while competing manifests for one commit require an explicit operational decision.
- Pull requests or untrusted jobs must never be able to publish evidence they will later consume.

## Verifying evidence

Fetch the notes explicitly outside the runner when needed:

```sh
git fetch origin refs/notes/kaly-tests:refs/notes/kaly-tests
```

Then verify against a trusted reference:

```sh
vendor/bin/kaly-tests --reuse-from=origin/main
```

The reference is resolved once to a commit before execution. Missing, corrupt, incompatible or untrusted evidence means real execution. Parallel reuse uses the same reference syntax:

```sh
vendor/bin/kaly-tests --workers=4 --reuse-from=origin/main
```

A parallel evidence run first starts its persistent workers. Each worker measures its effective PHP/platform/extension/ini environment after loading the bootstrap and resource composition, then reports that validation-environment fingerprint in its protocol hello. When evidence is enabled, the supervisor does not dispatch a case before worker startup has settled. It uses the measured worker fingerprint, rather than its own process fingerprint, to build case keys. In this conservative design all workers must report one identical non-empty environment. If they differ, or if a worker crashes before its environment can be established, reuse is rejected and evidence production is disabled; the affected cases still execute when a surviving worker can run them, and no evidence artifact is overwritten or published.

Mutable environment drift before or during a case invalidates evidence-enabled execution. Input mutation between the pre-start fingerprint and verification also disables evidence. Worker-reconstructed dataset fingerprints are compared before fresh evidence is recorded. A missing or malformed worker environment is a worker protocol failure when evidence is enabled; it is ignored in ordinary parallel execution because evidence measurement is not performed there.

Previous failures are really re-executed, and an incomplete-history marker disables reuse for that run. Execution mode remains part of the case key: sequential and parallel evidence are not assumed to be interchangeable. This is deliberate because isolation context, worker count and process behavior can be semantically visible to a test even when its declared inputs are unchanged. A future cross-mode compatibility rule would need a separate proof and contract tests.

An explicit reproducible environment identity may be supplied by the execution recipe:

```sh
vendor/bin/kaly-tests --reuse-from=origin/main --environment-fingerprint='container-image@sha256:<digest>'
```

The value is mixed into the environment fingerprint in addition to the implicit PHP/platform fingerprint. In a container recipe, use the pinned image digest or a hash of the exact recipe and relevant lockfiles. Do not use mutable labels such as `ci` or `latest`. This is not an attestation system: the runner does not verify that the supplied value is correct, it only makes divergent explicit identities incompatible. Incorrectly reusing the same value remains an operational trust failure.

The commands may be combined:

```sh
vendor/bin/kaly-tests --reuse-from=origin/main --write-evidence=evidence.json --trust-producer=ci --evidence-producer=ci
```

or in parallel:

```sh
vendor/bin/kaly-tests   --workers=4   --reuse-from=origin/main   --write-evidence=evidence.json   --trust-producer=ci   --evidence-producer=ci
```

Reused evidence is carried forward with its original provenance. Only cases actually executed in the current run receive the current provenance. The resulting validation may be complete without claiming that every case executed in that run.

## Fingerprint boundaries

Fingerprints include the test file, declared class files resolved through Composer `findFile()` without autoloading, files declared with `dependsOnFiles()`, bootstrap and resources files, Composer metadata when present, engine source, scalar/array dataset identity with types and order, PHP/platform/extension/ini conditions, any explicit `--environment-fingerprint`, and execution mode. Paths are project-relative or logical class/file identities, so evidence can move across clean checkouts. Incidental process ids and absolute checkout paths are not portable evidence inputs. In parallel mode the environment component is the value measured inside the worker process after composition loading, not a supervisor-side guess.

File dependencies are exact files only; there are no globs or recursive directory inputs. They are written relative to the project root and normalized across path separators, repeated separators and `.` segments. Parent (`..`) segments are rejected rather than lexically collapsed because collapsing them through a symlinked directory could change the actual filesystem input. Absolute paths are ineligible. Symlinks are conservatively ineligible in every project path component, even when their target stays inside the project; the evidence boundary names exact regular files only. Verification rechecks both contents and the logical-to-physical resolution after execution, so replacing an intermediate directory with a symlink or another directory is unstable even if the originally fingerprinted file still exists. Missing, unreadable or unverifiable files are safe evidence misses and cause real execution. Merely reading a file in a callback does not add it to the evidence boundary; it must be declared explicitly.

These declarations currently belong to evidence verification only. They do not affect `--changed` selection: selection answers which tests should be considered for a workspace change, while evidence verification decides whether an already selected validation must execute again. `SelectionConfig::map()` is not treated as proof of a complete evidence dependency boundary.

Cases with injected resources or runtime contexts, non-scalar datasets, missing declared dependencies, declarative skips, failures, errors and risky results are not attested. If inputs mutate during execution, the success is not recorded.

## Reporting and evidence status

Reused cases are reported as `REUSED`. Their current assertions and durations remain zero; original assertion counts and provenance are exposed separately. JSON uses `evidenceStatus: "validation-reuse"`, `evidenceAssertions`, `evidenceCommit`, `evidenceProducer` and a top-level `verification` object. JUnit marks a reused pass with `<system-out>validation reuse</system-out>`.

The `verification` object is machine-readable. `missingEvidence` represents unavailable evidence, `ineligible` represents incompatible cases, `reused` represents accepted evidence and `written` represents freshly produced evidence records. When the homogeneous parallel boundary cannot be established, `disabledReason` is explicit (currently `worker-environment-heterogeneous-or-unverifiable`, `input-mutated-before-verification` or `worker-environment-drift`). `manifestStatus` is `written`, `not-written` or `not-requested`, and `manifestPublished` is the corresponding boolean or null. This allows automation to distinguish the current invocation from an artifact preserved from an earlier run. Parallel worker summaries also expose `started`, so a requested worker count can be compared with workers that completed startup.

Evidence reuse is not fresh execution evidence and does not erase failure-history entries.

## Evidence from the abandoned local-cache spike

The earlier local success-cache spike demonstrated conditional economic value. In its synthetic measurement of 100 cases, a hit run avoided 509.1 ms of execution for roughly 6.5 ms of fingerprinting plus reads when each case cost 5 ms; for very fast cases only 1.7 ms was avoided and the overhead was economically negative. That result justifies evidence reuse as a mechanism, but the local `.kaly-tests/success-cache/` store has been removed from the main path because portable durable evidence is the more useful model.

## Verified acceptance properties

The independent contract harness demonstrates reuse between independent Git checkouts after explicit notes fetch, reuse across an unrelated commit, invalidation on dependency/dataset/environment/template/JSON-fixture changes, selective invalidation while unrelated file evidence remains reusable, missing/escaping/parent-segment file dependency fallback, file mutation during execution, intermediate symlink and logical-resolution boundary behavior, non-implicit undeclared file reads, matching and mismatching explicit environment identities, missing/corrupt/untrusted evidence fallback, previous-failure and incomplete-marker execution in sequential and parallel verification, per-record original-producer trust filtering in sequential and parallel verification, parallel evidence production and reuse with multiple persistent workers, rejection of cross-mode equivalence, homogeneous/heterogeneous worker handling, worker mutable-environment drift, supervisor/worker dataset mismatch rejection, dependency mutation during worker startup, input mutation during parallel execution, worker cleanup failure publication prevention, explicit disabled-evidence and manifest-publication reporting, requested versus started worker reporting, failed-run publication prevention, mixed reused/executed event and assertion reporting, duplicate-result preservation, resource ineligibility, no local cache volume and no Git writes during verification. A disposable Alpine Docker container also reused evidence from a separate checkout without a shared cache volume.

## Parallel cost measurement

A disposable synthetic benchmark compared the base commit before this phase (`4d719fb`) with the hardened branch on the development container. Each configuration used 40 reusable pure cases in 8 files with 4 workers. Every case optionally slept for the stated cost; medians are wall-clock milliseconds for the full CLI process, so persistent-worker startup and file-based IPC are included. Trivial and 5/20 ms rows used three repetitions; the 50 ms row used two.

| case cost | base, no evidence | branch, no evidence | branch, evidence production | branch, evidence reuse |
| --- | ---: | ---: | ---: | ---: |
| trivial | 383 | 359 | 456 | 406 |
| 5 ms | 421 | 414 | 500 | 435 |
| 20 ms | 612 | 620 | 688 | 410 |
| 50 ms | 937 | 948 | 1089 | 462 |

The branch does not materially regress ordinary parallel execution, which is important because worker environment measurement is conditional and ordinary runs do not scan engine sources. Evidence production adds roughly 90-140 ms in this small fixture because inputs are fingerprinted before worker startup, verified again after startup, rechecked before publication and worker environments are measured. Evidence reuse does not help trivial cases because worker startup/IPC dominates; it becomes economically useful when individual cases cost tens of milliseconds. This mirrors the earlier cache-spike finding: evidence minimizes necessary revalidation, but it is not a promise that tiny synthetic cases finish faster.

## Current limitations

- Notes are not fetched by a standard clone; CI must fetch `refs/notes/kaly-tests` explicitly.
- Git Notes writes are mutable and hosting-provider protection for notes refs must be verified operationally.
- Concurrent matrix jobs should not write the same note independently. Prefer one trusted aggregation job that collects matrix artifacts and publishes once.
- The implicit environment fingerprint is deliberately conservative and may miss across different PHP installations; a miss is safe, a false reuse is not. `--environment-fingerprint` improves reproducible container identity but is not independently verified.
- Parallel evidence is homogeneous-only. If worker environments differ, the runner does not yet assign reuse decisions per worker; it rejects reuse and executes instead. This conservative fallback is intentional.
- Parallel dataset reuse requires the documented deterministic-construction contract. Fresh production compares worker-reconstructed dataset fingerprints, but reuse does not rediscover every dataset in every worker; implementing that would be general distributed planning and is intentionally out of scope for the current experimental contract.
- Input fingerprints are read before worker startup and again before verification, but filesystem access is not transactional. A concurrent mutation after the second read, or a mutation reverted inside the window, cannot be proven absent.
- Worker environment measurement is a correctness boundary inside one trusted runner invocation, not a cryptographic attestation. A compromised worker or bootstrap can lie about its environment, just as it can lie about test outcomes. Hidden external side effects and transient mutation/restoration inside one case remain outside the engine's proof boundary.
- Helper functions, transitive dependencies, undeclared file reads and side effects outside the declared boundary remain the author's responsibility.
- Evidence for expensive external-service tests is out of scope until their service/version/data inputs are representable.
