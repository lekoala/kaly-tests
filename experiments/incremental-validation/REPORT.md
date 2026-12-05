# Incremental validation replay

Date: 2026-12-05  
Workload: `lekoala/kaly-demo-app`, PostgreSQL-backed composition, excluding the
separate Buggregator composition (`--without=buggregator`).  
Harness: [replay.py](replay.py); raw data: [measurements.json](measurements.json).

This is a single realistic development-session replay, not a median benchmark.
Database preparation timings vary. The important comparison is the workflow
shape: incremental validation compares the workspace with the last validated
state, while `--changed` compares the workspace with Git and has no memory of
what has already been validated.

## Replay results

| Scenario | Wall | Runner | Fresh assertions | Reused cases | Result |
| --- | ---: | ---: | ---: | ---: | --- |
| Ordinary fresh reference | 2717.6 ms | 2531.5 ms | 341 | 0 | 74 passed |
| Initial incremental validation | 4323.7 ms | 4044.4 ms | 341 | 0 | 74 passed, 13 file scopes recorded |
| Uncommitted Docs module change | 4346.3 ms | 3917.7 ms | 253 | 22 | affected scopes revalidated |
| Repeat without new changes | 437.2 ms | 0.8 ms | 0 | 74 | all eligible cases reused |
| Independent test-scope change with dirty tree | 443.8 ms | 10.5 ms | 18 | 69 | only the independent scope revalidated |
| After committing validated changes | 449.9 ms | 0.9 ms | 0 | 74 | no additional validation needed |
| New commit made without validation | 4845.6 ms | 4402.0 ms | 253 | 22 | incremental validation identified the unvalidated work |
| Ordinary `--changed` after that commit | 289.5 ms | 0.0 ms | 0 | 0 | selected nothing because the worktree was clean |

Wall time includes process startup, inventory, planning and snapshot verification;
runner time is the execution engine duration reported by Kaly Tests.

The central semantic difference is visible in the last two rows: once the change
is committed, ordinary `--changed` correctly reports no workspace changes, but
it cannot know that the committed work was never validated. Incremental
validation still compares against the last validated snapshot and revalidates
the affected scopes.

## Lifecycle checks

| Check | Observed result |
| --- | --- |
| Failure lifecycle | Run failed with exit 1; `tests/Application/Env.test.php` was removed from reusable state while unaffected scopes remained |
| Failure recovery | Restoring the input revalidated only that file: 4 fresh assertions, 72 reused cases |
| Interrupted execution | `timeout` exited 124; the attempted Notifications scope was not reusable afterward |
| Interruption recovery | Recovery executed 18 fresh assertions and reused 69 cases |
| Input mutation during execution | Run exited 1 even though the test outcomes were green; no new successful state was published |
| Validation epoch | Changing `tests/incremental.php` from `replay-epoch-1` to `replay-epoch-2` forced all 341 assertions to execute freshly |

## Comparison with ordinary `--changed`

The same first three development steps were replayed with `--changed` on a
separate clean copy:

| Step | Incremental wall | `--changed` wall | Difference |
| --- | ---: | ---: | --- |
| Docs module change | 4346.3 ms | 1968.5 ms | incremental run included reuse verification and state publication; database timing varied |
| Repeat without new changes | 437.2 ms | 0.8 ms | 1838.8 ms | `--changed` still saw the uncommitted change and re-executed it |
| Independent scope with dirty tree | 443.8 ms | 1989.2 ms | `--changed` re-executed the whole dirty selection; incremental revalidated only the new independent scope |
| Total | 5227.3 ms | 5796.5 ms | modest measured saving in this single run, with a much larger structural saving when dirty work remains uncommitted |

The initial and module-change incremental runs are outliers compared with nearby
executions of the same affected set; the PostgreSQL worker database preparation
dominates those cases. This report therefore does not claim a universal percentage speedup.
The demonstrated saving is that validated work remains validated across dirty
and committed workspace transitions without requiring a second dependency
mapping or a separate runner.

## Complexity comparison

Measured against `origin/main` before the replacement:

| Surface | Before | After |
| --- | ---: | ---: |
| `src/Validation/` implementation | 15 files / 1711 lines | removed |
| Incremental implementation | — | 2 files / 496 lines |
| `src/Cli/Application.php` | 2846 lines | 2549 lines |
| `src/Execution/Runner.php` | 120 lines | 67 lines |
| `src/Execution/Parallel/WorkerPool.php` | 1343 lines | 1193 lines |
| `src/Execution/Parallel/WorkerRunner.php` | 643 lines | 600 lines |
| `src/Definition/TestDefinition.php` | 240 lines | 163 lines |
| Total `src/` lines | 16420 | 14571 |

Public API reduction:

- `TestDefinition::reusable()` and `TestDefinition::dependsOnFiles()` removed.
- `--reuse-from`, `--write-evidence`, `--evidence-producer`, `--trust-producer`
  and `--environment-fingerprint` removed.
- `--incremental` added.
- Git Notes transport, producer trust and evidence-specific worker attestation
  removed.

## Conclusion

The replacement satisfies the intended development-loop model: remember what
has been validated, revalidate what the project's ordinary selection boundary
marks as affected, and never confuse reused provenance with fresh execution.
Its value is not merely raw speed versus `--changed`; it is continuity across
uncommitted and committed development states. Full fresh validation remains the
independent integration safety net.
