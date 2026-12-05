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
| Ordinary fresh reference | 2864.2 ms | 2679.1 ms | 341 | 0 | 74 passed |
| Initial incremental validation | 2842.2 ms | 2633.7 ms | 341 | 0 | 74 passed, 13 file scopes recorded |
| Uncommitted Docs module change | 1853.3 ms | 1649.5 ms | 253 | 22 | affected scopes revalidated |
| Repeat without new changes | 264.8 ms | 0.8 ms | 0 | 74 | all eligible cases reused |
| Independent test-scope change with dirty tree | 220.5 ms | 7.7 ms | 18 | 69 | only the independent scope revalidated |
| After committing validated changes | 252.3 ms | 0.8 ms | 0 | 74 | no additional validation needed |
| New commit made without validation | 1862.5 ms | 1656.2 ms | 253 | 22 | incremental validation identified the unvalidated work |
| Ordinary `--changed` after that commit | 163.2 ms | 0.0 ms | 0 | 0 | selected nothing because the worktree was clean |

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
| Docs module change | 1853.3 ms | 1982.1 ms | comparable affected execution; incremental additionally verifies and publishes validation state |
| Repeat without new changes | 264.8 ms | 1877.4 ms | `--changed` still saw the uncommitted change and re-executed it |
| Independent scope with dirty tree | 220.5 ms | 1915.2 ms | `--changed` re-executed the whole dirty selection; incremental revalidated only the new independent scope |
| Total | 2338.6 ms | 5774.7 ms | measured saving in this single run, with a larger structural saving when dirty work remains uncommitted |

These are single-run timings, not a benchmark claim; database preparation dominates
the affected executions. The demonstrated saving is that validated work remains
validated across dirty and committed workspace transitions without requiring a
second dependency mapping or a separate runner.


## Snapshot boundary cost

The Git-owned boundary was compared with the previous recursive scanning
implementation on this machine (median of five process-local measurements):

| Project | Git inventory snapshot | Recursive scan snapshot | Files in snapshot |
| --- | ---: | ---: | ---: |
| `lekoala/kaly-tests` | 9.26 ms | 7.54 ms | 163 |
| `lekoala/kaly-demo-app` | 7.65 ms | 4.75 ms | 138 versus 134 |

The Git inventory adds roughly two to three milliseconds of process overhead here, while the
recursive scanner hashed four ignored demo artifacts that are outside the
project-owned validation boundary. These are single-machine cost measurements,
not a benchmark claim; the replay above measures the user-visible workflow.

## Complexity comparison

Measured against `origin/main` before the replacement:

| Surface | Before | After |
| --- | ---: | ---: |
| `src/Validation/` implementation | 15 files / 1711 lines | removed |
| Incremental implementation | — | 2 files / 532 lines |
| `src/Cli/Application.php` | 2846 lines | 2644 lines |
| `src/Execution/Runner.php` | 120 lines | 67 lines |
| `src/Execution/Parallel/WorkerPool.php` | 1343 lines | 1193 lines |
| `src/Execution/Parallel/WorkerRunner.php` | 643 lines | 600 lines |
| `src/Definition/TestDefinition.php` | 240 lines | 163 lines |
| Total `src/` lines | 16420 | 14736 |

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
