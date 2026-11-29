# Release process

The first release is experimental (`0.1.0`). Publishing a package is distinct
from recommending it as a replacement for existing runners. Obtain explicit
maintainer approval for remote pushes, merges that require approval, tags and
publication. This repository contains no automatic release workflow.

## Gate before tagging

- [x] Package identity, namespace, binary and MIT copyright recorded. Provenance
      is documented in [design.md](design.md) with the full source SHA.
- [x] Contract suite imported independently; 131 engine and 76 selection checks
      pass with assertions enabled and with `zend.assertions=-1`.
- [ ] CI matrix executed on PHP 8.3/8.4/8.5/8.6 with Kaly DI 0.4 and 0.6. The
      workflow is configured; local results are not a substitute.
- [x] Disposable PostgreSQL 19 verification executed locally (rollback,
      constraint error, commit visibility, reset, sequence, worker invalidation).
- [x] Workspace selection covered by the contract harness: mappings, module
      propagation, unknown changes, previous failures, deletes/renames and
      combined changes.
- [x] Public surface and `@internal` annotations reviewed; CLI options, exit
      codes and JSON schema documented.
- [x] `composer.json` validated strictly; executable mode, autoload files and
      `bin` verified.
- [x] Clean Composer consumer verified through a path repository, including the
      binary, a real test, `--plan` and `--bootstrap`. The distribution archive
      was created, inspected and installed in a second consumer.
- [ ] README commands and code samples re-checked against the final package.
- [ ] Changelog, limitations, examples and agent guide reviewed.
- [ ] Explicit maintainer approval for `v0.1.0`.

After publication, verify a clean installation from the published distribution.
Record actual results. Do not rewrite or silently replace a published tag.

## Follow-up

Use a focused real application tranche to evaluate larger resources and
selection economics. Do not make a full suite migration or parallel runner a
release prerequisite for the experimental package.
