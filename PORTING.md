# Initial port — maintainer handoff

This is a temporary migration brief, not product documentation. The original spike remains the historical record. Import only the validated product, not its Git history or abandoned alternatives.

## 1. Establish provenance

- Work in the new repository only. Locate the historical checkout and verify the actual source commit (the last reported baseline is `db1c016` on `spike/dependency-driven`). Record its repository identity and full SHA in the import commit message or a concise research note. Do not assume that this short SHA is the latest.
- Inspect its actual Composer manifest, namespace, public signatures, executable, test harness, Mago configuration and license. The starter assumes `lekoala/kaly-test`, binary `kaly-tests`, namespace `Kaly\Test\`, PHP `^8.3` and MIT. Confirm all five against the source and maintainer intent. Preserve existing namespace and license unless a deliberate decision says otherwise. Replace the draft LICENSE with the source license and notices; do not publish placeholders.
- Record the source test results and reproduce them if the environment permits. Last reported baseline: 131 motor checks and 76 selection checks, plus application trials. These counts are reference evidence, not a target for inflating tests.

## 2. Port code without redesign

| From historical spike | Into new repository |
| --- | --- |
| Validated runtime under `spike/src/` | `src/` |
| Validated CLI under `spike/bin/` | `bin/kaly-tests` |
| Independent motor and selection contract checks | `tests/`, with a `tests/run.php` entry point |
| Useful generic examples | `examples/` (remove private application code) |
| Validated analysis/lint config | Root config and relevant Composer scripts |
| Final public-surface decisions | `docs/public-api.md` and code annotations |
| Research conclusions | A short evidence summary with source provenance, not 30 sequential reports |

Keep behavior unchanged during import; do not run a broad reformat or rename APIs at the same time. Use separate commits for import, path/packaging adaptation, then documentation and deliberate fixes. Preserve executable permissions on the CLI. Do not copy the old runner generations, exploratory tools, duplicate assertions, private app harness, historical CI, generated artifacts, cached histories or the old lockfile.

The starter has no runtime, test harness or executable. Add actual `autoload.files` entries and `bin` to Composer only when the corresponding files exist. Verify the namespace and actual configuration defaults. The `test` script intentionally points at the required future `tests/run.php`: CI will fail until the real contract harness has been ported. Do not satisfy it with a dummy green test. Adapt the proposed test entry point if needed, keeping scripts and CI consistent.

## 3. Verify parity and packaging

- Run `composer validate --strict`, install dependencies, run the independent contract checks with normal assertions and `zend.assertions=-1`. Test both supported Kaly DI series with a single Composer autoloader. Verify PHP 8.3 as well as newer versions in CI.
- Confirm discovery, strict argument planning, datasets, lazy resource acquisition, cleanup/partial acquisition, Worker invalidation, independent pure cases, Runtime invocation, Git changes, mapped module propagation and failed-history semantics. Preserve regression tests for the previously found mapping and invalidation defects.
- Verify a real PostgreSQL example (rollback after constraint error, commit visibility from a second connection, reset, sequence caveat, explicit cleanup failure) with explicit local test DSN. No live app credentials; no destructive operation against an arbitrary database. Pure tests must not connect to an unavailable database.
- Create a temporary Composer consumer, require the package from the new source using a path repository, install normally, run the binary and a real test. Then verify the archived package as well. Do not rely on the old checkout, double autoloading, or an undocumented `--bootstrap`.
- Port a small set of examples and test every documented command, import, signature and option. Replace the pre-release notice and provisional documentation with verified information when the port is complete. Do not imply Packagist availability before publication.

## 4. Documentation and review

Rewrite documentation by topic in English, using the draft pages here. Keep the research repository separate. Include a short, sourced evidence note only if useful; state differences in methodology, sample size, and remaining gaps. Do not claim sound TIA or general performance superiority. No need to translate the historical reports.

Before release, review [docs/release-process.md](docs/release-process.md). Remove or archive this handoff once it is no longer needed. No remote push, merge into a protected branch, version tag or publication without explicit maintainer approval.
