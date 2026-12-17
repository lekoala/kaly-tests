# Release process

Publishing a package is distinct from recommending it as a replacement for
existing runners. Obtain explicit maintainer approval for merges that require
approval, tags and publication. This repository has no automatic release
workflow. During `0.x`, every minor release remains experimental.

## Repeatable release checklist

Use this checklist for the next minor release. Do not accumulate unchecked
version-specific gates here; record the result in the release notes or PR.

### Before the release PR

- [ ] Public API, changelog and migration notes are synchronized with the diff.
- [ ] Documentation distinguishes implemented functionality, experimental
      functionality, explicit non-goals and historical research.
- [ ] `php tests/run.php`, `php bin/kaly-tests --tests=tests/unit` and their
      `zend.assertions=-1` variants pass with the minimum supported Kaly DI
      0.7.0 release and with the latest releases of both 0.7.x and 0.8.x.
- [ ] `php bin/kaly-tests --tests=examples/resources` passes.
- [ ] `cd examples/catalog && php ../../bin/kaly-tests catalog` and the
      strict `--require-complete` variant return the documented exit codes.
- [ ] `php vendor/bin/mago analyze src`, `php vendor/bin/mago lint` and
      `composer validate --strict` exit without errors; remaining warnings are
      reviewed as deliberate.
- [ ] The CI matrix is green on the integration commit, including Windows,
      PostgreSQL and static analysis.
- [ ] Relevant examples and installation instructions have been executed in a
      clean consumer, including the currently published Packagist package.

### Release commit and tag

- [ ] The changelog section names the version and date.
- [ ] Installation documentation still uses the published-package command and
      contains no stale version constraint or pre-publication repository setup.
- [ ] Maintainer approval for the tag is explicit.
- [ ] Tag the exact release commit; never rewrite or silently replace a tag.

### After publication

- [ ] CI is green on the tag.
- [ ] Install the tagged release in a clean Composer consumer with
      `composer require --dev lekoala/kaly-tests`, run the binary and a
      representative test sequentially and in parallel, inspect the catalog
      example when the release contains catalog support, and inspect the
      installed archive for unintended `vendor`, tests or development files.
- [ ] Record actual verification results in the release notes or PR. Do not
      claim checks that were not run.

## Clean consumer verification recipe

After publication, verify the package exactly as a consuming project installs
it:

```sh
composer require --dev lekoala/kaly-tests
php vendor/bin/kaly-tests
```

Run the command in a clean directory containing a representative test. For a
pre-release checkout, contributor-only local path installation is documented in
[CONTRIBUTING.md](../CONTRIBUTING.md); it does not replace post-publication
Packagist verification.

## Historical release records

The following records are historical evidence, not current checklists:

- `0.1.x`: initial package identity, contracts, distribution archive and clean
  path/VCS consumer verification; PHP 8.3-8.6 and Kaly DI 0.4/0.6 matrix.
- `0.2.0`: persistent worker pool, parallel harness, PostgreSQL multiprocess
  validation, pilot measurements and published distribution verification.
- `0.3.0`: machine-readable plan documents, resource lifetimes and output-path
  collision protection.
- `0.4.0` through `0.7.0`: incremental public API, resource, reporting,
  selection, validation evidence, observability and addressability improvements
  recorded in [CHANGELOG.md](../CHANGELOG.md).

Exact commit SHAs, counts and run identifiers belong to those historical
records and release notes. They are not prerequisites to repeat verbatim for
later minors; use the repeatable checklist above.
