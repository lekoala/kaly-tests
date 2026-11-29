# Release process

The first release is experimental (`0.1.0`). Publishing a package is distinct from recommending it as a replacement for existing runners. Obtain explicit maintainer approval for remote pushes, merges that require approval, tags and publication. This repository contains no automatic release workflow.

## Gate before tagging

- [ ] Verify the source provenance, original license/copyright notices, package name, namespace and binary.
- [ ] Import the complete contract suite; preserve previously fixed defects. Full tests pass with assertions enabled and disabled.
- [ ] CI covers PHP 8.3 and the declared Kaly DI ranges; newer supported PHP versions are checked. Record any incompatible combination and adjust promises, not just the matrix.
- [ ] Run the real disposable PostgreSQL integration examples; confirm rollback, real commit, reset, invalidation and no-DB selection. Document any skipped case.
- [ ] Verify workspace selection including mapped module propagation, unknown changes, previous failures, deletes/renames and combined changes. Full runs remain mandatory before integration.
- [ ] Review public surface and `@internal` annotations, exception behavior, exit codes and JSON/report compatibility claims.
- [ ] Validate `composer.json` strictly, executable permissions, autoload files and the `bin` entry. No manual autoloader precedence in the normal installation.
- [ ] Check a clean local Composer consumer and a consumer of the actual distribution archive. Verify `vendor/bin/kaly-tests`, the real first test, `--plan`, and a resource example. Inspect archive contents and exclusions; do not include private fixtures, credentials, development caches or spike generations.
- [ ] Verify every README command and code sample. Remove starter-only notices, provisional markers and placeholders. Keep the README honest about release availability until it is published.
- [ ] Changelog, versioning expectations, limitations and agent guide reviewed. No invented performance claims.
- [ ] Confirm a clean tree, review intended diff and obtain explicit approval before tagging `v0.1.0`.

After publication, verify a clean installation from the published distribution. Record actual results. Do not rewrite or silently replace a published tag.

## Follow-up

Use a focused real MyConsultation Next tranche to evaluate Doctrine, PostgreSQL at scale, more expensive resources, and selection economics. Do not make a full suite migration or parallel runner a release prerequisite for the experimental package.
