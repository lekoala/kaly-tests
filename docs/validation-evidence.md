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

The reference is resolved once to a commit before execution. Missing, corrupt, incompatible or untrusted evidence means real execution. Evidence reuse and production currently require `--workers=1`; combining them with parallel execution is rejected because a supervisor fingerprint cannot yet describe the actual worker environments. Previous failures are really re-executed, and an incomplete-history marker disables reuse for that run.

An explicit reproducible environment identity may be supplied by the execution recipe:

```sh
vendor/bin/kaly-tests --reuse-from=origin/main --environment-fingerprint='container-image@sha256:<digest>'
```

The value is mixed into the environment fingerprint in addition to the implicit PHP/platform fingerprint. In a container recipe, use the pinned image digest or a hash of the exact recipe and relevant lockfiles. Do not use mutable labels such as `ci` or `latest`. This is not an attestation system: the runner does not verify that the supplied value is correct, it only makes divergent explicit identities incompatible. Incorrectly reusing the same value remains an operational trust failure.

The commands may be combined:

```sh
vendor/bin/kaly-tests --reuse-from=origin/main --write-evidence=evidence.json --trust-producer=ci --evidence-producer=ci
```

Reused evidence is carried forward with its original provenance. Only cases actually executed in the current run receive the current provenance. The resulting validation may be complete without claiming that every case executed in that run.

## Fingerprint boundaries

Fingerprints include the test file, declared class files resolved through Composer `findFile()` without autoloading, bootstrap and resources files, Composer metadata when present, engine source, scalar/array dataset identity with types and order, PHP/platform/extension/ini conditions, any explicit `--environment-fingerprint`, and execution mode. Paths are project-relative or logical class identities, so evidence can move across clean checkouts.

Cases with injected resources or runtime contexts, non-scalar datasets, missing declared dependencies, declarative skips, failures, errors and risky results are not attested. If inputs mutate during execution, the success is not recorded.

## Reporting and evidence status

Reused cases are reported as `REUSED`. Their current assertions and durations remain zero; original assertion counts and provenance are exposed separately. JSON uses `evidenceStatus: "validation-reuse"`, `evidenceAssertions`, `evidenceCommit`, `evidenceProducer` and a top-level `verification` object. JUnit marks a reused pass with `<system-out>validation reuse</system-out>`.

Evidence reuse is not fresh execution evidence and does not erase failure-history entries.

## Evidence from the abandoned local-cache spike

The earlier local success-cache spike demonstrated conditional economic value. In its synthetic measurement of 100 cases, a hit run avoided 509.1 ms of execution for roughly 6.5 ms of fingerprinting plus reads when each case cost 5 ms; for very fast cases only 1.7 ms was avoided and the overhead was economically negative. That result justifies evidence reuse as a mechanism, but the local `.kaly-tests/success-cache/` store has been removed from the main path because portable durable evidence is the more useful model.

## Verified acceptance properties

The independent contract harness demonstrates reuse between independent Git checkouts after explicit notes fetch, reuse across an unrelated commit, invalidation on dependency/dataset/environment changes, matching and mismatching explicit environment identities, missing/corrupt/untrusted evidence fallback, previous-failure and incomplete-marker execution, per-record original-producer trust filtering, parallel-mode rejection, duplicate-result preservation, resource ineligibility, no local cache volume and no Git writes during verification. A disposable Alpine Docker container also reused evidence from a separate checkout without a shared cache volume.

## Current limitations

- Notes are not fetched by a standard clone; CI must fetch `refs/notes/kaly-tests` explicitly.
- Git Notes writes are mutable and hosting-provider protection for notes refs must be verified operationally.
- Concurrent matrix jobs should not write the same note independently. Prefer one trusted aggregation job that collects matrix artifacts and publishes once.
- The implicit environment fingerprint is deliberately conservative and may miss across different PHP installations; a miss is safe, a false reuse is not. `--environment-fingerprint` improves reproducible container identity but is not independently verified.
- Helper functions, transitive dependencies and side effects outside the declared boundary remain the author's responsibility.
- Evidence for expensive external-service tests is out of scope until their service/version/data inputs are representable.
