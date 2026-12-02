# Portable validation evidence (experimental spike)

This spike explores durable validation evidence rather than a traditional success cache. A cache is disposable local state; evidence is the record that a precise behavior was really executed successfully under identifiable inputs and conditions. The objective is complete validation with the minimum necessary execution, not merely faster selection.

The model is deliberately small:

- **Fingerprint**: the effective inputs and execution conditions that determine whether evidence remains valid.
- **Evidence**: the result of a real passing execution, with its original provenance.
- **Verification**: the decision to accept compatible evidence or execute the case again.

Git Notes is only the first transport mechanism. It is not the product model, and the runner never fetches, writes or pushes Git notes automatically.

## Author contract

```php
test('normalizes a name', function (): void {
    // ...
})->reusable(NameNormalizer::class);
```

`reusable()` means:

> The author permits reuse of a successful validation when its relevant inputs and execution conditions remain equivalent.

The engine does not prove purity and does not discover transitive dependencies, helper functions or side effects. Today the validation boundary is the test file, bootstrap/resources inputs, Composer metadata, the declared classes, the dataset and the execution environment. Future versions may derive part of that boundary from broader application-level dependency declarations; `reusable()` is not intended to freeze an exhaustive class list as the permanent model.

The author also guarantees that the result does not depend on the absolute checkout path or on inputs not represented in the fingerprint.

## Producing evidence

```sh
vendor/bin/kaly-tests --write-evidence=evidence.json --evidence-producer=ci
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

Explicit CI automation may attach and publish it:

```sh
git notes --ref=kaly-tests add -F evidence.json HEAD
git push origin refs/notes/kaly-tests
```

Publication must remain restricted to trusted CI. A pull request must never be able to publish the evidence it will later consume. There is no cryptographic trust infrastructure in this spike; `producer` is explicit metadata and `--trust-producer` is an operational guard, not a signature.

## Verifying evidence

Fetch the notes explicitly outside the runner when needed:

```sh
git fetch origin refs/notes/kaly-tests:refs/notes/kaly-tests
```

Then verify against a trusted reference:

```sh
vendor/bin/kaly-tests --reuse-from=origin/main
```

The reference is resolved once to a commit before execution. Missing, corrupt, incompatible or untrusted evidence means real execution. Sequential and parallel execution modes use distinct evidence keys. Previous failures are really re-executed, and an incomplete-history marker disables reuse for that run.

The commands may be combined:

```sh
vendor/bin/kaly-tests --reuse-from=origin/main --write-evidence=evidence.json --trust-producer=ci --evidence-producer=ci
```

Reused evidence is carried forward with its original provenance. Only cases actually executed in the current run receive the current provenance. The resulting validation may be complete without claiming that every case executed in that run.

## Fingerprint boundaries

Fingerprints include the test file, declared class files resolved through Composer `findFile()` without autoloading, bootstrap and resources files, Composer metadata when present, engine source, scalar/array dataset identity with types and order, PHP/platform/extension/ini conditions, and sequential/parallel mode. Paths are project-relative or logical class identities, so evidence can move across clean checkouts.

Cases with injected resources or runtime contexts, non-scalar datasets, missing declared dependencies, declarative skips, failures, errors and risky results are not attested. If inputs mutate during execution, the success is not recorded.

## Reporting and evidence status

Reused cases are reported as `REUSED`. Their current assertions and durations remain zero; original assertion counts and provenance are exposed separately. JSON uses `evidenceStatus: "validation-reuse"`, `evidenceAssertions`, `evidenceCommit`, `evidenceProducer` and a top-level `verification` object. JUnit marks a reused pass with `<system-out>validation reuse</system-out>`.

Evidence reuse is not fresh execution evidence and does not erase failure-history entries.

## Evidence from the abandoned local-cache spike

The earlier local success-cache spike demonstrated conditional economic value. In its synthetic measurement of 100 cases, a hit run avoided 509.1 ms of execution for roughly 6.5 ms of fingerprinting plus reads when each case cost 5 ms; for very fast cases only 1.7 ms was avoided and the overhead was economically negative. That result justifies evidence reuse as a mechanism, but the local `.kaly-tests/success-cache/` store has been removed from the main path because portable durable evidence is the more useful model.

## Verified acceptance properties

The independent contract harness demonstrates reuse between independent Git checkouts after explicit notes fetch, reuse across an unrelated commit, invalidation on dependency/dataset/environment changes, missing/corrupt/untrusted evidence fallback, previous-failure and incomplete-marker execution, producer trust filtering, parallel-mode separation, resource ineligibility, no local cache volume and no Git writes during verification. A disposable Alpine Docker container also reused evidence from a separate checkout without a shared cache volume.

## Current limitations

- Notes are not fetched by a standard clone; CI must fetch `refs/notes/kaly-tests` explicitly.
- Git Notes writes are mutable and hosting-provider protection for notes refs must be verified operationally.
- Concurrent matrix jobs should not write the same note independently. Prefer one trusted aggregation job that collects matrix artifacts and publishes once.
- The environment fingerprint is deliberately conservative and may miss across different PHP installations; a miss is safe, a false reuse is not.
- Helper functions, transitive dependencies and side effects outside the declared boundary remain the author's responsibility.
- Evidence for expensive external-service tests is out of scope until their service/version/data inputs are representable.
