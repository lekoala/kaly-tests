# Release process

The first release is experimental (`0.1.0`). Publishing a package is distinct
from recommending it as a replacement for existing runners. Obtain explicit
maintainer approval for remote pushes, merges that require approval, tags and
publication. This repository contains no automatic release workflow.

## Gate before tagging

- [x] Package identity, namespace, binary and MIT copyright recorded. Provenance
      is documented in [design.md](design.md) with the full source SHA.
- [x] Contract suite imported independently; 220 engine and 218 selection checks
      pass with assertions enabled and with `zend.assertions=-1`.
- [x] CI matrix executed on PHP 8.3/8.4/8.5/8.6 with Kaly DI 0.4 and 0.6 for the
      0.1.0 tag. The 0.1.1 matrix runs after the release commit; local results
      are not a substitute.
- [x] Disposable PostgreSQL 19 verification executed locally (rollback,
      constraint error, commit visibility, reset, sequence, worker invalidation).
      The example provider refuses a missing DSN and a non-disposable database
      name before its first write.
- [x] Workspace selection covered by the contract harness: mappings with
      multiple targets (including Markdown assets), repeated module
      declarations, invalidation priority, stray test files, custom test
      directories, full-run inventory from `SelectionConfig`, planning-error
      history, unknown changes, previous failures, deletes/renames and combined
      changes.
- [x] Public surface and `@internal` annotations reviewed; CLI options, exit
      codes and JSON schema documented.
- [x] `composer.json` validated strictly; executable mode, autoload files and
      `bin` verified.
- [x] Mago tooling artifacts fixed (vendor symbols resolved, harnesses
      namespaced, `Closure` imported). Remaining findings are genuine complexity
      and type/flow diagnostics in the imported engine; Mago is not a 0.1.0
      gate.
- [x] Clean Composer consumer verified through a path repository, including the
      binary, a real test, `--plan` and `--bootstrap`. The distribution archive
      was created, inspected and installed in a second consumer.
- [x] README commands and the complete resource example executed in a fresh
      Composer consumer with `composer update` and `vendor/bin/kaly-tests`.
- [x] Changelog, limitations, examples and agent guide reviewed.
- [x] Explicit maintainer approval for `v0.1.0`.

## 0.1.1 gate

- [x] Selection regressions covered: mapped Markdown deletion/rename,
      cross-project rename, declared module conventions with a nested `--tests`
      path, and full/changed/plan inventory parity.
- [x] Incomplete-run history covered: worker lifecycle failure, missing result,
      restricted and filtered runs that cannot clear the marker, and a stale
      concurrent run that cannot clear a newer marker.
- [x] Empty outcomes carry `emptyReason`; a full run without tests exits with
      `1`. Selection diagnostics stay on stderr.
- [x] Contract suite: 195 engine and 196 selection checks with assertions on and
      off.
- [x] PHP 8.3.6, 8.4.1, 8.5.13 and 8.6.0; Kaly DI 0.4.0 and 0.6.1.
- [x] PostgreSQL 19 checks and PostgreSQL examples.
- [x] Mago 1.61: `composer lint` and `composer analyze` exit with zero errors;
      `analyze` gates `src` in CI.
- [x] Distribution archive (73 files) inspected, `.temp/` excluded and installed
      in a clean consumer; `--tests` restriction, bootstrap, JSON scope and
      `no_tests_found` verified.
- [ ] CI matrix for 0.1.1 after the release commit is pushed.
- [ ] Maintainer approval and tag `0.1.1`.

## 0.1.2 gate

- [x] Assertion surface and diagnostics covered by the engine harness: negations
      share the positive type check, comparisons, types, files, context,
      caller location, `toThrow(messageContains:)` and its refusal to capture a
      skip or an assertion failure.
- [x] Dynamic skip covered: body only, cleanup guaranteed, cleanup failure wins,
      acquisition skip is an error.
- [x] Selection covered: exact-file maps on both sides, path boundary, nested
      resources file diagnostic, iterable datasets.
- [x] Failure history partitioned by the resolved resources file, including the
      implicit/explicit equivalence and a nested file.
- [x] Contract suite: 220 engine and 218 selection checks with assertions on and
      off.
- [x] Mago 1.61: `composer lint` and `composer analyze` exit with zero errors.
- [x] Two real repositories replayed as integration harnesses: existing ports
      stay green, flat-file mapping narrows to the declared consumers, and the
      same contract file yields `skipped` on SQLite and `passed` on PostgreSQL.
- [ ] CI matrix for 0.1.2 after the release commit is pushed.
- [ ] Maintainer approval and tag `0.1.2`.

## 0.2 gate

- [x] Persistent worker pool, definition-level scheduling and per-file worker
      cache validated by the independent parallel harness (180 checks).
- [x] Contract suite: 220 engine, 218 selection and 180 parallel checks with
      assertions enabled and with `zend.assertions=-1`.
- [x] CI matrix green on the 0.2 merge commit `c2e785b`: PHP 8.3/8.4/8.5/8.6,
      Kaly DI 0.4 and 0.6, Windows, PostgreSQL and static analysis.
- [x] PostgreSQL multiprocess gate: 98 checks, four workers behind a bounded
      barrier, two concurrent runs with eight distinct schemas, zero residual
      schemas, rollback and committed reset, cleanup after an assertion failure.
- [x] Real kaly-tasks pilot: 80 PostgreSQL cases, 79 passed + 1 SQLite-specific
      skip, 2.20x at four workers, identical ids/statuses/assertions at 1/2/4.
- [x] Mutualization and parallelism measured separately: 1.65x from worker
      preparation alone; 2.1-2.7x from parallelism; rollback 9-12% cheaper than
      reset where semantics allow.
- [x] Distribution archive (82 files) inspected: `.temp`, `.git`, `vendor`,
      `tests`, `AGENTS.md` and `composer.lock` excluded; installed from the zip
      in a clean consumer, 2/2 cases, no nested `vendor`.
- [x] CI matrix for 0.2 on the release commit `5fd48a8` (run `46418656023`).
- [x] Maintainer approval and tag `0.2.0` (published on `92f47af`).
- [x] CI on the tag `0.2.0` (run `46419504500`) is green.
- [x] Published distribution verified: clean Composer install from the tag
      through a VCS repository, 2/2 cases sequential and with `--workers=2`, no
      nested `vendor` and no tests in the package. Packagist is not configured.

After publication, verify a clean installation from the published distribution.
Record actual results. Do not rewrite or silently replace a published tag.

## 0.3 gate

- [x] `--plan --json` covered by the selection contract harness: `kind: "plan"`,
      empty selections write a plan, planning errors keep the document and exit
      `1`, the run report carries `kind: "run"`, dataset `::#N` ids, tags, skip
      reasons, transitive resources and resource lifetimes.
- [x] A plan provably acquires no resource: a factory that writes a marker is
      never reached, and no failure history or JUnit report is produced.
- [x] `resourceScopes` covers the filtered plan, transitive dependencies
      included, writes `{}` for an empty plan and excludes runtime contexts.
- [x] Contract suite: 220 engine, 274 selection and 180 parallel checks with
      assertions enabled and with `zend.assertions=-1`.
- [x] `composer lint`, `composer analyze` and
      `composer validate --no-check-publish` exit with zero errors. Mago still
      reports style warnings in the new plan code (literal positional
      arguments, `elseif`) and `excessive-parameter-list` on
      `JsonPlanReporter::document()`; the explicit signature is kept for
      clarity. No error-level diagnostic remains.
- [x] A `--json` or `--junit` path that resolves to the failure history is
      rejected with exit `2` before anything is written, so a plan cannot
      replace the store and lose the failures reselected by `--changed`.
- [x] Adoption documentation reviewed: container composition with both
      environment resources in Worker scope, the Test scope caveat for
      container-held state, probe locations and the real plan example.
- [ ] CI matrix for 0.3.0 after the release commit is pushed.
- [ ] Maintainer approval and tag `0.3.0`.

## Follow-up

Use a focused real application tranche to evaluate larger resources and
selection economics. Do not make a full suite migration or parallel runner a
release prerequisite for the experimental package.
