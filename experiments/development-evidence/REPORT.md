# Minimal development evidence prototype report

Date: 2026-12-05  
Status: experimental prototype; no production behavior changed and no new public API introduced

## Verdict

The prototype demonstrates that a much simpler development-evidence workflow is technically feasible on a real consuming application. It reuses project-level compatibility, existing selection mappings, test-file scopes and one local JSON store. It does not require per-case reusable declarations, exact class dependency lists, worker environment attestation, Git Notes transport, exact vendor fingerprints or automatic resource attestation.

On `lekoala/kaly-demo-app`, the lifecycle behaved as required: a fresh successful run persisted 13 test-file records; unchanged and unrelated-change runs reused all 13; a relevant `Pages` module change executed only the 7 affected files while carrying 6 compatible records; forced fresh execution and epoch invalidation both executed all 13; a later failure invalidated the 7 affected records; an interrupted forced run invalidated all records.

The economic result needs an important qualification. Compared with running the full application suite every time, no-change reuse reduced end-to-end wall time from about 2.68 s to 0.20 s in the reference replay. However, the existing `--changed` workflow already avoids executing tests when there are no workspace changes and selects the same 7 files for the relevant module change. Therefore this prototype should not be sold as faster than selection. Its marginal value is explicit validation continuity: unchanged scopes remain reported as previously validated rather than merely omitted, and records can survive compatible unrelated edits with provenance.

This means the simplified model is promising as a replacement direction, but it is not yet proven as a production replacement. The next decision should be made after integrating the model into one runner path and comparing real developer workflows, not by maintaining two parallel production evidence implementations.

## Representative application

The workload was the real `lekoala/kaly-demo-app` integration suite, not a synthetic delayed benchmark:

- PostgreSQL 18 through Docker Compose;
- application-level HTTP and JSON API tests;
- OpenAPI contract validation;
- Doctrine migrations and seed data;
- transactional task-queue/worker scenarios;
- module composition across `Pages`, `Docs` and `Api`;
- 74 executed cases, 341 assertions, 13 included test files.

The optional Buggregator scenario was outside the measured composition, matching the application's normal `--without=buggregator` development suite.

## Prototype model

### Validation scopes

Records are keyed by test file. This is intentionally coarser than the current per-case evidence implementation. It avoids requiring test authors to annotate every case and aligns with the runner's existing file-level selection unit.

### Input boundary

The prototype scans non-vendor project files and compares a content snapshot with the snapshot stored after the last reconciled run. Changed paths are passed to the consuming project's own `ChangedSelector` and `tests/selection.php`. If selection says a file is affected, that file executes freshly; otherwise its successful record may be carried.

This directly tests whether selection mappings can double as evidence input boundaries. It avoids maintaining two independent dependency descriptions. It also inherits the risk of an incomplete selection mapping, so the mapping must be treated as a project-owned correctness contract rather than merely a performance hint.

Vendor contents are excluded. `composer.lock` remains part of the project snapshot, while exact vendor trees are not fingerprinted.

### Compatibility policy and provenance

The demo replay used a small project contract:

```php
return [
    'php' => '8.4',
    'serviceContracts' => ['postgresql' => '18'],
    'policyVersion' => 1,
];
```

Observed PHP and PostgreSQL versions are recorded in record provenance. Both the producing and consuming environment must satisfy the contract. Exact operating system, architecture, Docker image digest, extension patch versions and vendor contents are not part of the default compatibility boundary.

The epoch is deliberately broad. A runtime upgrade, major service upgrade or fundamental project composition change can move the epoch and invalidate every record without needing a complex environment-equivalence engine.

### Storage and lifecycle

The store is `.kaly-tests/development-evidence.json` in the consuming project. A reused record preserves its original run id, execution time, duration, assertion count and environment. Reuse updates only reuse metadata; it does not transform the record into a fresh execution record.

A failed or interrupted affected scope is removed from the reusable set. The prototype does not claim that a failed run invalidates unrelated scopes; it conservatively invalidates the scopes selected for that run and leaves prior baseline state untouched.

## Lifecycle measurements

The raw reference replay is in [`measurements.json`](measurements.json). It was one ordered lifecycle replay, not a statistically robust benchmark. Later database-backed runs slowed down on the shared VM, so absolute fresh-run times vary; the lifecycle decisions are the primary evidence.

| Scenario | Decision | Executed files | Reused files | Evidence verification | Runner execution | Wall time |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| Fresh baseline | full fresh production | 13 | 0 | 24.4 ms | 2,475.7 ms | 2.68 s |
| No change | reuse all compatible records | 0 | 13 | 23.4 ms | 0 ms | 0.20 s |
| Unrelated documentation edit | reuse all compatible records | 0 | 13 | 55.1 ms | 0 ms | 0.25 s |
| Relevant `Pages` edit | execute affected files, carry others | 7 | 6 | 24.2 ms | 1,909.6 ms | 2.12 s |
| Forced fresh | execute all | 13 | 0 | 60.2 ms | 4,840.0 ms | 5.19 s |
| Epoch change | execute all | 13 | 0 | 28.2 ms | 5,741.6 ms | 6.02 s |
| Subsequent failure | execute affected; invalidate them | 7 | 6 | 25.0 ms | 1,994.8 ms | 2.21 s |
| Fixed relevant input | execute affected because failure invalidated them | 7 | 6 | 22.8 ms | 1,998.3 ms | 2.19 s |
| Interrupted forced run | timeout; invalidate all attempted scopes | 0 completed | 0 | 45.4 ms | 1,011.2 ms before termination | 1.33 s |
| Recovery | full fresh production | 13 | 0 | 25.4 ms | 4,175.4 ms | 4.39 s |

The failure scenario invalidated exactly the 7 affected scopes. The interrupted scenario exited through `timeout` with code 124 and left 0 reusable records because the forced full scope was incomplete.

## Comparison with existing selection

A native `kaly-tests --changed` measurement in the same application produced:

- no workspace changes: 0 selected files, 0 executed cases, about 0.26 s wall time;
- the same relevant `Pages` module edit: 7 selected files, 56 executed cases, 2,247.5 ms runner time, about 2.42 s wall time.

Those are the same impact decisions used by the prototype. Consequently:

1. **Evidence reuse does not beat selection at avoiding execution.** Correct selection already avoids the affected/unaffected execution work.
2. **Evidence adds a different kind of value.** It can report unaffected scopes as still validated with original provenance instead of simply omitting them from a partial run.
3. **Evidence is most useful when a developer or policy wants suite-level assurance.** Without evidence, a partial green run says only what executed. With records, the run can distinguish freshly validated, compatibly reused and missing scopes.
4. **Resource sharing remains separate and often dominates.** In the relevant-change run, resource acquisition was about 830.6 ms of 1,731.6 ms runner test time. Evidence must not be used as a substitute for prepared-resource reuse.

## Comparison with current production evidence

| Aspect | Current production mechanism | Prototype |
| --- | --- | --- |
| Scope | individual cases | test files / project-level validation scopes |
| Dependency declaration | `reusable()`, classes, exact files | existing selection mappings plus coarse project snapshot |
| Resources | injected resources ineligible | resource-dependent scopes allowed under project-owned assumptions |
| Environment | detailed runtime/engine/worker fingerprints | small project compatibility contract plus provenance |
| Transport | local artifact plus Git Notes workflows | local JSON only |
| Parallel execution | homogeneous worker attestation | outside prototype scope |
| Vendor inputs | Composer metadata/engine source depending on fingerprint | lockfile/project snapshot; no vendor tree scan |
| Implementation size | 1,711 lines in `src/Validation`, plus parallel integration points | 502 lines of prototype runner/core, plus replay script |

The reduction in evidence-specific complexity is substantial, but not a like-for-like production implementation comparison: the prototype does not implement parallel execution, reporting integration, manifests, trust policies or dataset semantics. Those omissions are intentional for the experiment, but they are also the remaining integration cost.

## Limitations and risks

- The prototype is an external orchestrator. It discovers and executes through the existing CLI; it is not integrated into the runner's reporting or resource lifecycle.
- The filter-based partial execution mechanism is a prototype bridge, not a proposed public API.
- Selection mappings are now part of the correctness boundary. An incomplete mapping can create incorrect reuse, not merely a missing test selection.
- The full-project snapshot is simple and conservative but may become expensive on very large source trees. It excludes vendor and local state, but no broad benchmark on a large application has been performed.
- PostgreSQL service observation is minimal and specific to the demo's `DATABASE_URL`; a real design needs explicit application-owned service probes or contracts.
- Parallel workers, distributed execution, cryptographic trust and release certification are intentionally out of scope.
- The prototype does not prove that reused records should affect CI or release decisions. They are development records only.

## Recommendation

Continue with the simplified direction, but as a **replacement experiment**, not as a second production evidence system:

1. Do not expand the current per-case evidence architecture unchanged.
2. Prototype integration inside the runner behind an experimental/internal flag only after the external workflow is accepted; do not add a public API yet.
3. Reuse the existing selection configuration as the default evidence boundary, with an explicit project acknowledgement that it is a correctness contract.
4. Keep resource preparation reuse independent from verdict reuse.
5. If integrated, remove or retire the case-level reusable/class dependency machinery, worker attestation and Git Notes transport rather than maintaining both models.
6. Evaluate next on a larger application suite where full validation is substantially more expensive. The demo proves lifecycle mechanics, but its suite is only a few seconds long; it cannot establish broad economic significance by itself.

The prototype validates the minimal lifecycle and the simplification hypothesis. It does not yet justify production adoption because the marginal benefit over existing selection is assurance semantics, not additional execution avoidance in the measured workflow.
