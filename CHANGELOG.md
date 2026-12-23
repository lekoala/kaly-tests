# Changelog

## Unreleased

### Added

- A self-updating status line on an interactive stderr shows progress, failure
  counts and, in sequential runs, the case being executed. It is erased before
  the report, unless a test wrote directly to the terminal, and is never
  written to a redirected or piped stderr.

### Changed

- The end of the text report is now sufficient on its own. Failed, error and
  risky cases move after the passing ones, under their exact identity, which
  replaces the separate `id:` line; missing results, planning errors and
  runtime errors follow. The last line is an `OK` or `FAILED` verdict that
  omits zero counters and names what narrowed the run, such as
  `(partial: --filter)`. Tools that parsed the `Tests: ...` line should use
  `--json`.
- The `Phases` line is printed only with the `Slowest cases` or
  `Resource costs` sections. The JSON document still contains every timing.
- Mutation proof details show the first failing case instead of the beginning
  of the runner output.

### Removed

- `--progress`. The live status line replaces it on a terminal, and
  `--events=FILE` remains the way to follow a run whose output is redirected.

### Fixed

- The closing line now counts missing results, planning errors and runtime
  errors. It previously could show only passing tests for a run that exited
  with `1`.

## 0.18.0 - 2026-12-23

### Changed

- PHP 8.4 is now the minimum supported version. The 0.17 release remains the
  last PHP 8.3-compatible line, so Composer can continue to select it for
  projects that have not upgraded. CI now covers PHP 8.4, 8.5 and 8.6, with
  lowest dependencies also validated on PHP 8.4.

- Terminal state accessors now use PHP 8.4 properties instead of methods:
  `$web->response`, `$web->document` and `$web->currentUrl` are computed on
  demand; `Expectation::$value` and the `AssertionFailure` metadata properties
  are read-only outside their owning class; `TestDefinition` state uses
  `private(set)` internally. Equivalent small loops now use `array_any()`.

### Removed

- The direct development constraint and installation instructions for
  `masterminds/html5`. On PHP 8.4, the supported Symfony DomCrawler lines use
  PHP's native HTML5 parser, so the parser floor that avoided PHP 8.3
  deprecations is no longer relevant.

## 0.17.0 - 2026-12-23

### Added

- `Kaly\Tests\Resource\TestClock`, a frozen PSR-20 clock for deterministic
  temporal tests with exactly `set()`, `advance()` and `now()`. `psr/clock` is
  an optional Composer suggestion for projects using it. The invitation
  examples now inject `Psr\Clock\ClockInterface` into the service while the
  test manipulates the same Test-scope `TestClock` instance, and the temporal
  testing guide documents composition, scoping and the unchanged real-time
  behavior of runner measurements and timeouts.

### Fixed

- Symbolic `--id=Class::method` selection now composes resources and selection
  from the test root instead of treating the class name as a file path.
- Mutation report paths now refuse test-convention names, including aliases
  to support loaders, and any existing PHP file, even when custom selection
  hides it from the lexically scanned inventory; baseline source-location
  metadata also protects executed definition and callback files.
- Recursive `stdClass` expected JSON values are rejected as non-JSON structures
  before deep normalization, so the bounded assertion failure no longer depends
  on Xdebug nesting behavior.
- Normal JSON, JUnit and event outputs now apply the mutation-report path
  protections: they refuse test-convention paths and existing PHP files instead
  of overwriting untracked source files.
- Experimental probes under `experiments/` are excluded from Composer and Git
  distribution archives.

### Changed

- The final text report groups class-based cases once under their executing
  class instead of repeating `Class::` on every line. Method labels keep
  dataset suffixes and hide only the conventional camel-case `test` prefix;
  exact canonical identities, selection, JSON/JUnit reports and events are
  unchanged. Failed, error and risky cases also print their exact canonical
  identity on an indented `id:` line for direct `--id` reuse.

- `mutate` now relies on Git instead of a private recovery journal: the target
  file must be recoverable byte for byte from the Git index, without
  `assume-unchanged` or `skip-worktree` hiding its state (`git add` is enough
  for ordinary text files; other files may be dirty). The original stays in
  memory and is restored after every mutation, and Ctrl-C both restores it and
  terminates the active test process when `pcntl` is available. After a hard
  interruption, `git diff` shows the leftover mutation and `git restore`
  removes it. Projects without Git can no longer use `mutate`.

- Development static analysis tooling now requires Mago `^1.66.3` instead of
  pinning exactly 1.63.2, while `mago.toml` declares only major-version
  compatibility so later compatible Mago releases do not drift from the project
  configuration.

### Removed

- Markdown test catalogs: the `catalog` command, `--catalog`, `--no-catalog`,
  `--require-complete`, scenario targeting with `--id=Q04`, automatic loading
  of `tests/catalog.md` and the `catalog` field of plan and run JSON. Class-based
  tests already state the expected behavior in their identity, and a planned
  scenario can be a method marked `#[Skip]`. See the migration notes in
  [UPGRADE.md](UPGRADE.md).

## 0.16.0 - 2026-12-19

### Added

- `TestCase` is optional: ordinary classes in `*Test.php` files are
  discovered when their methods carry `#[Test]`. Extending `TestCase` remains
  the way to enable the `test*` method convention. Both forms share the same
  instance-per-scenario, datasets, `#[Skip]`, inheritance and execution
  model; helper classes without attributed methods stay plain support code.

- Plan JSON now exposes `resourceFactories`: for every registered resource,
  the static provenance of its factory (declaration file and line, kind,
  target method and declaring class for first-class callables) and the
  ordered list of its typed dependencies, so external analysis tools can
  reconstruct the resource graph without invoking anything. An `error` field
  distinguishes validity: `null` for valid factories, or the validation
  message with `dependencies` set to `null` when the factory signature is
  invalid, so an invalid factory can never be mistaken for a valid
  zero-dependency one.

### Changed

- Documentation repositioning, without engine change: the class form is now
  the reference form for durable suites and is presented first in the README,
  while the functional form is recommended for small, self-contained scenarios
  and rapid exploration. A general convention accompanies the move — name
  what structures, leave anonymous what is local — including guidance to
  prefer named factories (first-class callables) for structural composition
  without discouraging trivial anonymous factories. The invitations example
  service suite is now class-based.

- Class-based tests now carry a canonical symbolic identity: the fully
  qualified executing `Class::method`, without any file component. The file
  is location metadata only. Three dimensions are explicit: execution
  identity (the concrete executed class and method), declaration identity
  (`declaringClass` in the instrumentation metadata, which differs for
  inherited methods) and source location. Functional tests keep their
  file-prefixed identities because closures are anonymous. File-prefixed
  class identities passed to `--id` are rejected instead of silently aliased.
  See the migration notes in [UPGRADE.md](UPGRADE.md).

- Custom `#[Test]` names are display metadata and no longer participate in
  the identity of class-based tests. They can no longer collide across
  methods, and `--filter` now matches display names alongside case
  identities so scenario text remains selectable.

### Removed

- `lekoala/kaly-di` and `psr/container` are no longer dependencies of the
  engine: the package now has zero mandatory dependencies beyond PHP 8.3.
  Resource resolution and invocation are engine-owned, with
  `ResourceDefinitions::factoryDependencies()` as the single authoritative
  interpretation of factory signatures shared by planning and acquisition.
  The public resource API and its behavioral contracts are unchanged;
  application containers (Kaly DI, Symfony DI, any PSR-11) remain
  consumer-side composition choices inside factories, not engine
  dependencies. One observable validation-order nuance: when a factory
  declares several invalid parameters, the whole signature is now validated
  before dependency recursion, so the precedence of the error reported for
  combined defects can differ from before; every individual message and the
  set of rejected signatures are identical in both `zend.assertions` modes.
  See the migration notes in [UPGRADE.md](UPGRADE.md).

## 0.15.0 - 2026-12-19

### Added

- `ensure($condition, $message = '')` guarantees a plain PHP predicate the
  rest of the test relies on. It counts as one assertion, behaves identically
  under every `zend.assertions` setting and reports the calling test line.
  Its `@phpstan-assert true $condition` postcondition lets supporting
  analyzers narrow the variables used in the condition, like a native
  `assert()` — including `instanceof`, null exclusion, type functions,
  `isset()`, unions and conjunctions.

- Class-based test declarations in files ending in `*Test.php`. A concrete
  `TestCase` subclass can expose public instance methods named `test*` or
  marked with `#[Test]`, use `#[Dataset]` rows and static `#[Skip]` metadata,
  and inherit test methods from abstract contract classes. Shared contracts
  belong in the same file or in autoloaded/explicitly required support files
  outside the `*Test.php` convention; cross-file parents declared in another
  `*Test.php` file and abstract-only test files are rejected so file-level
  selection and worker reconstruction stay honest. The object form produces ordinary
  `TestDefinition` objects, preserves original method signatures for planning,
  injects typed resources in method parameters and creates one fresh class
  instance for every executed case. Construction is setup rather than test
  body for assertion accounting and dynamic skips. Functional `.test.php`
  files remain supported unchanged. Projects with pre-existing files matching
  the `*Test.php` suffix must review the migration notes in
  [UPGRADE.md](UPGRADE.md) before upgrading.

- Exact identity selection accepts the file-prefixed `Class::method` alias of
  a class-based test, including dataset case suffixes. An alias or exact case
  identity resolving to a final identity produced by several definitions is
  rejected as ambiguous. Positional `FILE` and
  `FILE:LINE` targeting, changed-file selection, parallel workers, JSON/JUnit
  reporting and report-path protection recognize both declaration forms.
  Class-based files use `require_once`, making discovery safe when the project
  autoloader or bootstrap already loaded the same file.

- Plan, run and catalog JSON expose declaration instrumentation:
  `declarationKind` (`closure` or `method`), `class`, `method` and `name`.
  These fields make class-based implementations inspectable without parsing
  execution identities and never participate in test identity.

- `expect()` and `Expectation` publish covariant `TActual` template metadata.
  Every assertion method documents that it returns the same instance, and
  positive type assertions publish `@phpstan-this-out` intersection
  postconditions. Supporting analyzers can therefore narrow
  `Expectation<TActual>` through assignment and continuing chains without
  widening an existing input refinement. This metadata narrows the expectation
  object, not the original variable passed to `expect()`; runtime behavior is
  unchanged.

- `Expectation::value()` returns the encapsulated value as `TActual` without
  performing an assertion. Assigning it after successful type assertions lets
  supporting analyzers type the validated value directly, while the source
  expression is evaluated only once.

### Fixed

- Changed-file selection no longer treats every `*Test.php` path outside the
  test inventory as an ignorable test file. A lexical concrete-`TestCase`
  declaration with a local test marker keeps the external-test ignore rule,
  while an ordinary source or support class with the same suffix retains its
  normal module, map or conservative impact.

- Object discovery keeps function-scoped helper classes excluded when string
  interpolation occurs earlier in the function body.

- Changed-file selection now invalidates on project files first included while
  loading the bootstrap, resource or selection composition, not only on those
  three entry files.

- A mutation-proof execution timeout terminates the direct runner even when the
  external signaling utility is unavailable, and makes a best-effort attempt to
  terminate the visible process tree started by that runner, including child
  processes spawned by the mutated code.

- Human-readable terminal, plan, selection, catalog and mutation output renders
  C0 control characters and DEL as visible `\u{XXXX}` sequences instead of
  forwarding them to the terminal. Failure-message line feeds remain report
  layout. Machine-readable JSON keeps the original values.

## 0.14.1 - 2026-12-17

### Added

- Support Kaly DI 0.8 alongside 0.7 with contract and unit coverage on both lines.

- Optional PSR-15 `MeasuredRequestHandler` decorates an in-process application
  handler with caller-owned per-request measurement scopes. The close callback
  runs outside the application, receives the response or primary failure and
  can reject measured facts through ordinary test assertions. `WebClient`
  propagates those assertion failures instead of rewriting them as transport
  errors. The documented close contract requires measurement resources to be
  released before assertions run.

### Documentation

- `writing-tests.md` and the skill describe how a test exposes the rule,
  initial state, operation, result and side effects, and how named dataset
  cases cover deadline, interval and timezone-transition boundaries.

## 0.14.0 - 2026-12-13

### Added

- `--slowest-ms=N` sets the minimum duration shown in slow-case and
  resource-cost sections. The default threshold is 100 ms and `0` removes
  that duration threshold without removing the `--slowest` row limit.
- `FORCE_COLOR=1` forces ANSI colors when automatic terminal detection is
  unavailable, including PHP child processes launched through Composer on
  Windows. `NO_COLOR` keeps precedence.

### Documentation

- Documented direct `php vendor/bin/kaly-tests` invocation as the preferred
  consumer execution path. Repository development and CI commands now use
  direct PHP and Mago invocations rather than Composer scripts or a replacement
  task runner; consuming projects may keep Composer scripts, but they are no
  longer the recommended orchestration layer. Contributor documentation records
  semantic validation recipes, measured Composer-versus-direct validation cost
  and an optional Bun contributor experiment excluded from distribution
  archives.
- Corrected the semantic web composition example to use a real booted Kaly
  application handler and documented how resource factory parameters differ
  from kaly-di container factories.

### Changed

- Raised the supported Kaly DI dependency range to `^0.7`; the engine continues
  to use only `Kaly\Di\Injector` and adds no compatibility layer for 0.6.
- Final human-readable test results use compact `✓`/`✗` status prefixes and red
  planning/runtime diagnostics. ANSI colors are used when stdout is a terminal
  and `NO_COLOR` is absent, or when `FORCE_COLOR=1` overrides detection;
  without forced colors, redirected output remains uncolored.

## 0.13.1 - 2026-12-09

### Fixed

- Corrected final fresh-validation selection and planning edges: validation of a
  deleted module root is allowed, unrelated nested maps stay out of module
  impact, and filtered exact targets report planning errors instead of being
  treated as successful empty scopes.

## 0.13.0 - 2026-12-09

### Added

- `skipIf()` applies a static skip to several test definitions while preserving
  their individual identities and datasets.

### Removed

- Experimental simplification prototype: removed automatic failure history,
  `tests/config.php`, `--incremental`, portable validation evidence and
  `--allow-risky` from the validation model. A run verdict is derived only from
  the current execution scope and result; interrupted or incomplete runs remain
  failures for that invocation and do not widen later selections implicitly.
  JSON, JUnit, text and event outputs no longer expose validation-reuse
  provenance because every reported case is part of the current run.

### Documentation

- Documented how to include Kaly Tests in Mago analysis.
- Added a concise upgrade guide for the command-oriented CLI and removal of
  validation memory.

### Changed

- Unified changed-file selection around additive impact edges: explicit maps no
  longer replace conventional module impact, documentation remains inert unless
  explicitly mapped (including inside the test inventory), and module/path matching uses one
  case-sensitive Git-path contract on every platform. Unknown or differently
  cased module references are configuration errors instead of silently narrower
  impact, dependency propagation includes file-level and directory-level maps
  nested inside consumer modules, additions, modifications,
  deletions and renames now use one path-impact union rule, and deletion and rename
  no longer carry a blanket full-run exception when their impact is known.
- Machine-readable run reports now expose authoritative top-level `complete`
  and `successful` verdicts. A restricted or filtered scope can be successful
  without implying successful full-project validation, and `no_tests_found` is
  never successful. Empty-run verdicts now share one canonical representation
  across JSON, JUnit, CLI exits and events.
- Consolidated CLI orchestration around explicit `run`, `plan`, `catalog` and
  `mutate` commands. Bare `kaly-tests` remains equivalent to `run`; the former
  `--plan`, `--catalog-check` and `--mutate` mode flags are removed. `plan`
  rejects execution-only reports, events, progress and worker configuration.
  `--filter` is the single case-id scope constructor: it composes with
  inventory restriction and resource-composition constraints, but not with
  changed or exact targeting. Exact targets may also compose with inventory
  and resource constraints, while a resource constraint that removes the exact
  target is an explicit invocation error rather than a successful empty run.
- Semantic web testing and targeted mutation proof are documented as supported,
  narrowly scoped features rather than feature-level experiments. The project
  remains `0.x`.
- Hardened filesystem integrity for reports and mutation proofs: interrupted
  mutation recovery uses a minimal versioned journal with runner-owned backup
  locations and conservative workspace-canonical restoration, while report
  outputs refuse known input files and Git-tracked workspace files through
  canonical symlink-aware comparisons. Final JSON and JUnit reports are written
  through exclusively created temporary files; event streams remain progressive.
- Hardened validation integrity: selection configuration paths use one lexical
  canonical form without requiring file existence, paths outside the workspace
  and invalid module names are explicit configuration errors, invalid UTF-8 no
  longer breaks JSON reports or event streams, Git selection commands are
  bounded and insensitive to pager, filesystem-monitor and external-diff
  configuration, explicit consumer module targets without tests widen
  conservatively, deleted tests keep conventional and explicitly mapped sibling
  coverage, and independent contract harnesses must complete with an explicit
  positive-check marker or an explicitly authorized skip.

## 0.12.0 - 2026-12-06

### Added

- Automatic current-run performance visibility in the final text report:
  `Slowest cases` ranks executed cases by total measured duration with separate
  acquisition, test and cleanup timings, while `Resource costs` summarizes the
  costliest resources and their scopes from existing aggregate resource
  statistics. The default row count is five, `--slowest=N` configures it and
  `--slowest=0` disables both compact sections. Validation-reused and
  never-executed cases are excluded, ties use exact identity order, and the reporting has no effect on execution,
  reuse or exit codes.

## 0.11.0 - 2026-12-06

### Added

- Experimental semantic web testing: an optional in-process PSR-15 `WebClient`,
  lazy strict `WebDocument` inspection and actual rendered `WebForm` submission.
  BrowserKit owns cookies, history, URL resolution and redirect state; Kaly adds
  the PSR transport, explicit redirects, unambiguous lookups, stale snapshot
  protection and explicit errors for unsupported form semantics. Symfony
  BrowserKit, DomCrawler and CssSelector remain Composer suggestions rather than
  mandatory dependencies, with `^7.4 || ^8.0` support so PHP 8.3 consumers can use
  Symfony 7.4 while PHP 8.4+ applications can use Symfony 8.x. The optional
  Symfony 7.4 installation floors `masterminds/html5` at 2.8 because earlier
  parser releases trigger a PHP 8.3 deprecation in lowest-dependency installs.

### Changed

- CI now includes a PHP 8.3 `--prefer-lowest` job covering the minimum declared
  dependency set, including the optional Symfony 7.4 web-client stack.

## 0.10.0 - 2026-12-05

### Added

- Experimental targeted mutation proof: `--mutate=FILE:LINE` or
  `--mutate=FILE:START-END` generates independent lexical operator mutations
  with PHP's native tokenizer, applies them one at a time around isolated test
  executions, verifies byte-exact restoration and reports detected, undetected
  and invalid mutations. `--require-detected` provides strict opt-in regression
  validation, explicit test targeting is required, isolated executions are
  bounded by `--mutation-timeout` and `--json=FILE` writes a machine-readable
  mutation-proof report. JSON test entries now expose `failureKind` to distinguish
  assertion failures in test bodies from resource-acquisition assertions.

### Changed

- Replaced the experimental case-level portable validation evidence workflow
  with opt-in file-level incremental validation: `--incremental` reuses only
  complete successful test-file validation from a local store, uses Git's
  tracked/non-ignored workspace inventory as its snapshot boundary, uses the ordinary
  selection configuration as its impact boundary, invalidates attempted scopes
  before execution, serializes local state updates and rechecks workspace inputs
  before publishing new records. The default unrestricted invocation remains
  fresh execution. Incremental validation requires a usable Git worktree and
  treats behavioral configuration as project-owned rather than dependent on
  ignored personal environment files.

### Removed

- Removed the obsolete experimental per-case evidence annotations
  (`reusable()` and `dependsOnFiles()`), Git Notes evidence transport,
  producer-trust options, environment fingerprint options and evidence-specific
  worker attestation. There is now one experimental validation-continuity
  mechanism, not two parallel evidence systems.

## 0.9.0 - 2026-12-04

### Added

- With an active catalog, `--id` accepts a scenario identifier (`--id=Q04`) and
  runs or plans the one definition implementing it, all dataset cases included.
  Resolution discovers the configured inventory without acquiring resources;
  unknown, unimplemented and ambiguous scenarios are explicit errors.
  Execution identities, failure history, evidence, reports and worker dispatch
  are unchanged, and so is `--id` without a catalog.
- A Composer-distributed agent skill that consuming projects can adapt to
  their testing practices.
- A per-worker PostgreSQL database recipe covering naming, connection options,
  ownership and cleanup.

### Changed

- Repository verification now runs independent contract harnesses before a
  small native self-test inventory for component-level catalog parsing and
  selection behavior. Shared procedural harness support is consolidated
  without moving foundational runner, CLI, worker or evidence checks onto the
  runner being verified.

### Fixed

- A test that calls `exit()` during sequential execution can no longer mask an
  already failing run with process exit code `0`; the supervisor shutdown guard
  reports the incomplete execution and exits nonzero.
- Composition-specific failure-history filenames include a path hash, so
  `config/db/one.php` and `config/db-one.php` cannot overwrite one another.
- `--changed=REF` disables Git `diff.relative` for repository diffs, preserving
  monorepo subdirectory paths before project-prefix normalization.
- Sequential validation evidence measures mutable PHP configuration around
  executed cases, refuses evidence written across INI drift and uses a new
  fingerprint schema so older potentially contaminated evidence is not reused.
- A source mapping that selects tests no longer hides another matched mapping
  whose target has no tests; the selection widens conservatively.
- `--changed` treats renaming a source file to `*.test.php` as a source removal
  requiring a full run instead of selecting only the new test file.
- Failure-history reintegration now honors the explicit `--tests=DIR` inventory
  restriction; entries outside that inventory remain stored but are not selected.
- An explicitly mapped documentation asset whose target contains no test widens
  to the configured inventory instead of producing a successful empty selection.
- A failed Worker acquisition now poisons later acquisitions without closing
  already acquired Worker resources before active Test resources are cleaned up.

## 0.8.0 - 2026-12-04

### Added

- Optional Markdown test catalogs and lightweight specifications: a conventional
  or explicit catalog declares application-owned scenario prefixes, `### ID — Title`
  scenarios and canonical titles; exact identifier-named definitions resolve to
  those scenarios without changing execution identities. `--catalog-check`
  inspects complete implementation inventory without executing tests or acquiring
  resources, `--require-complete` enforces implementation presence, and
  `--json=FILE` can write a machine-readable `kind: "catalog"` completeness
  report. Human-readable, plan and run reports gain additive catalog metadata;
  uncataloged ordinary tests remain valid.
- A small runnable catalog example in `examples/catalog` demonstrates implemented,
  intentionally missing and uncataloged definitions plus report-only and strict
  completeness inspection.

### Fixed

- Catalog inspection reports invalid discovery or planning as an explicitly
  invalid inventory instead of deriving authoritative missing-implementation
  totals from it.
- Catalog parsing now recognizes identifier-like scenario headings before strict
  grammar validation, so malformed lowercase identifiers such as `q04` produce
  actionable diagnostics instead of being silently ignored. Valid identifiers are
  not normalized or rewritten.
- `--catalog-check` explicitly rejects execution-only options: `--allow-risky`,
  `--failed-history`, `--evidence-producer`, `--trust-producer`,
  `--environment-fingerprint` and `--worker-timeout`.
- The active catalog is protected from resolved failure-history output
  collisions, catalog prefix-table rows are validated strictly, fenced examples
  use CommonMark-compatible fence closing rules, and catalog hashes use the exact
  loaded bytes.
- Catalog metadata is resolved through actual definition ownership rather than
  case-id prefix scanning, preserving exact execution identities and dataset
  behavior.

### Changed

- Development static analysis tooling uses Mago 1.63.2.
- Catalog documentation now states invalid-inventory semantics, parser limits,
  incompatible inspection options, duplicate-implementation counting and the
  separation between selection, execution evidence and specification metadata.

### Application validation evidence

A downstream application replay against catalog implementation commit `2336940`
(the same tree later merged as `2df0ce4`) reached exact parity with its
application-specific comparator: 49 documented scenarios, 46 implemented
scenarios, three intentionally missing implementations, zero unknown, invalid or
duplicate references, seven uncataloged definitions and all 53 execution
identities preserved. The full application suite passed with 384 assertions, and
its benchmark reported no measurable planning overhead. These results are
application-specific observations, not general performance guarantees.

## 0.7.0 - 2026-12-04

### Added

- Explicit non-PHP validation dependencies: `TestDefinition::dependsOnFiles()`
  declares exact project-relative file inputs for portable evidence. Templates,
  fixtures and other deterministic files are content-fingerprinted before and
  after execution, portable across checkouts, and conservatively ineligible
  when missing, unreadable, absolute, containing parent segments or symlinked
  in any path component. Logical-to-physical resolution is rechecked after
  execution. File dependencies never imply reuse eligibility by themselves.
- Parallel portable validation evidence: workers report their effective
  post-bootstrap validation environment, evidence-enabled parallel dispatch is
  gated on that measurement, homogeneous workers can produce and reuse evidence,
  and heterogeneous or unverifiable workers safely fall back to execution without
  overwriting evidence output. Evidence-enabled workers measure mutable PHP
  configuration around cases, compare reconstructed dataset fingerprints before
  fresh evidence is recorded, and recheck validation inputs across the worker
  startup window; drift, mutation or mismatch fails closed or falls back
  conservatively. JSON verification output exposes the disabled reason,
  manifest publication status and worker startup state. Sequential and parallel
  evidence remain distinct; no cross-mode equivalence is claimed.
- Optional execution observability: `--events=FILE` writes an incremental,
  supervisor-owned NDJSON stream with run, selection, planning, case, worker
  error and finish events; reused validations are explicit terminal results
  without fabricated starts. `--progress` writes throttled outcome counters to
  stderr without changing reports. Event outputs are collision-checked against
  reports, evidence manifests and failure history.
- Test addressability: plan and run JSON expose declaration and callback source
  locations, positional `FILE[:LINE]` selection runs one inventory file or one
  source-resolved definition, and `--id` selects one exact test or dataset-case
  identity without regex or substring matching. Explicit targets are restricted
  runs and preserve unrelated failure-history entries and incomplete-run
  markers.

### Changed

- Raised the minimum supported Kaly DI release to 0.6.0 and removed the
  historical 0.4 compatibility axis; no compatibility layer is added.
- Agent and project documentation now distinguishes implemented features,
  experimental validation evidence, explicit non-goals and historical research;
  documents economical regression workflow, application-owned verification
  recipes and simultaneous agent execution with run/worker-scoped resources;
  updates installation guidance for the published Packagist package and
  presents the README as a concise product introduction.

## 0.6.0 - 2026-12-02

### Added

- `ResponseExpectation::toHaveJsonSubset()`: recursive object subset matching
  with extra actual properties allowed, strict lists (length and order), and
  strictly typed scalars and null. An empty JSON object and an empty JSON array
  remain distinct. `toHaveJson()` is unchanged; no JSONPath or new assertion
  abstraction is introduced.

## 0.5.1 - 2026-12-02

### Fixed

- Corrected the `CheckFailure` example to pass the previous exception as the
  named `previous:` argument. No behavior change.

## 0.5.0 - 2026-12-02

### Added

- `Kaly\Tests\check()` integrates assertions owned by another library. A check
  counts as one assertion, its `CheckFailure` is reported as a failed case with
  the description as context and the test line as location, and any other
  throwable stays an execution error. `Assertions::increment()` remains
  internal; applications no longer need a placeholder assertion to avoid a
  risky case.

## 0.4.0 - 2026-12-02

### Changed

- Replaced the experimental local success-cache spike with portable validation evidence: `reusable()`, `--write-evidence`, `--reuse-from`, Git Notes transport, explicit provenance and producer trust.
- Added a configurable module root for changed-file selection and improved discovery diagnostics so PHP warnings/notices and unexpected output are reported separately with file and line details.

### Added

- Optional PSR-7 response expectations through `expectResponse()` and `ResponseExpectation`, with exact status/header/body checks, strict structural JSON comparison, seekable-stream preservation, `psr/http-message` as a Composer suggestion rather than a runtime dependency, and framework-independent/Kaly TestClient documentation.
- Experimental opt-in explicit success cache spike: `TestDefinition::cacheable()`,
  `--cache`, `--refresh-cache`, local atomic success entries, explicit cached
  reporting and cache timing metrics. The spike is disabled by default and is
  not a release commitment.

## 0.3.0 - 2026-11-30

### Added

- `--plan --json=FILE` writes a plan document (`kind: "plan"`): schema version,
  run id and composition, phases, the shared selection representation, scope,
  resource lifetimes (`resourceScopes`, transitive dependencies included),
  planned definitions and cases, per-test resources and case ids, planning
  errors and an empty reason. A plan never acquires resources, writes failure
  history or produces a JUnit report.
- The execution report now carries `kind: "run"`. The plan and run documents
  reuse the same selection representation.
- Documentation for adopting Kaly Tests alongside an existing runner, reusing an
  application container from resource definitions, and a conventional layout
  for temporary probes.

### Changed

- `--plan --json` writes a plan document for empty selections too, instead of
  the execution report. The plan document is also written when planning fails,
  with the per-test errors; the exit code stays `1`.
- A `--json` or `--junit` path that resolves to the failure history is rejected
  before anything is written, with exit `2`. A plan would otherwise replace the
  store with a planning document, and the next `--changed` run would silently
  lose the failures it should reselect.

## 0.2.0 - 2026-11-30

Parallel worker pool, runtime isolation contexts and CI reporting. Default
execution remains sequential (`--workers=1`).

### Added

- Persistent worker pool via `--workers=N` (default `1`), compatible with
  `--changed` and failure history. Workers reconstruct assigned test files
  locally from serializable manifests without serializing closures, reuse
  `Scope::Worker` resources across units, and report results over versioned
  per-run NDJSON files.
- Worker inactivity watchdog via `--worker-timeout=SECONDS` (default `600`,
  `0` disables). Crashes, timeouts, protocol errors and worker cleanup errors
  fail the run explicitly without automatic retries or fail-fast, preserving
  valid results received before a crash and marking failure history incomplete.
- Public `RunContext` (`id`, `composition`, `workerCount`) and `WorkerContext`
  (`run`, `id`, `pid`) automatically injectable in resource factories, tests
  and `Runtime::invoke()` for per-run and per-worker resource isolation.
- JUnit XML reporter via `--junit=FILE`, generated from the consolidated
  supervisor result and grouped by composition and logical test file.
- Additive JSON report fields (`runId`, `composition`, `workerCount`,
  `workers`, `resourceStats`, per-test `workerId`) and per-worker summary lines
  in text output when `workerCount > 1`.
- Independent parallel contract harness (`tests/contracts/parallel.php`) with
  fake-worker fault injection, concurrent isolation checks, and a Windows CI
  job.
- PostgreSQL multiprocess contract coverage in `tests/postgres.php`: real CLI
  runs with four persistent workers, a bounded synchronization barrier, one
  schema per run and worker, resource reuse across units, transactional and
  committed isolation, cleanup after an assertion failure, two concurrent
  four-worker runs, and an independent check that no schema remains. The
  per-worker schema recipe is documented in `docs/resources.md`; no engine
  support for PostgreSQL was added.

### Changed

- Parallel scheduling (`--workers > 1`) now dispatches test definitions in
  small same-file batches instead of whole files, and each worker caches
  per-file discovery and planning for its lifetime (including load/planning
  failures, without eviction) so files are never required twice. Under
  `--workers > 1`, definitions from the same file may execute in different
  worker processes, each with its own `Scope::Worker` resource instances.

### Fixed

- The Windows contract harness no longer deadlocks when a harness writes more
  than the pipe buffer to stderr, and it removes read-only Git object files
  before deleting its temporary directories. CI jobs are time-bounded.
- Parallel protocol violations fail the run explicitly: duplicate `hello`,
  results outside the active unit or with a mismatched `unitId`, early
  `worker:done`, and `unit:done` with missing results. Duplicate results are
  protocol errors and never enter counters or reports.
- NDJSON appends complete partial writes and reports a flush failure instead of
  silently truncating an IPC message.
## 0.1.2

Ergonomics pass, driven by two real repositories. No behaviour change for an
existing test file.

### Added

- Assertions: `notToBe`, `notToEqual`, `notToBeNull`, `notToContain`,
  `notToHaveKey`, `notToBeEmpty`, `toBeEmpty`, `toStartWith`, `toEndWith`,
  `toBeGreaterThan`, `toBeGreaterThanOrEqual`, `toBeLessThan`,
  `toBeLessThanOrEqual`, `toBeString`, `toBeInt`, `toBeFloat`, `toBeArray`,
  `toBeBool`, `toBeFile`, `toBeDirectory`.
- `toThrow()` accepts `messageContains:` and refuses to capture the runner's own
  control signals: an inner assertion failure stays a failure and a dynamic skip
  stays a skip.
- `expect($value, $context)` prefixes every failure of the chain with a context.
- A failure carries the calling file and line. The text report prints `at
  path:line`; the JSON report exposes `location`.
- `skip(string $reason)` skips at execution time, after acquisition, with the
  normal cleanup. A skip during acquisition is an error, and a cleanup failure
  wins over a skip.
- `TestDefinition::withDataset(iterable)` accepts any iterable of argument rows;
  a string key names the case.
- `SelectionConfig::map()` accepts exact files as well as directories, on both
  sides. Paths match on a boundary, so `src/Foo.php` never matches
  `src/FooBar.php`.
- The failure history is partitioned by the resources file actually resolved:
  `tests/resources.php` keeps the shared store, any other file gets
  `.kaly-tests/compositions/<path>.json`. `--failed-history` still wins.
- A planning error for an unregistered resource points at a `resources.php`
  found next to the failing test file.

### Changed

- A dynamic skip is a distinct status from the declarative one but shares its
  history semantics: it never clears a previous failure.
- The assertion message text is not a compatibility surface; the structured
  data is.

## 0.1.1

Reliability release for the selection gate and the failure history.

### Fixed

- `--tests=DIR` restricts the inventory in full, `--changed` and `--plan` runs.
  A nested path such as `tests/Booking` inherits the nearest
  `selection.php` and `resources.php`, so module conventions keep working.
  Without a selection file, the built-in `tests` root is the convention; a
  custom root must declare itself in `selection.php`.
- A mapped Markdown source deletion or rename forces a full run. Both paths of
  a rename are inspected before the documentation exclusion.
- A rename that crosses the project boundary becomes a deletion or an addition
  instead of being dropped.
- The project bootstrap is loaded by the CLI after option validation and before
  the resource and selection definitions. `--help` no longer executes it.
  Changes to the bootstrap, an explicit `--resources` file or an explicit
  `--selection` file invalidate `--changed`.
- The failure history is written atomically under a lock. An incomplete run,
  caused by a worker lifecycle error or a missing result, is recorded. The next
  `--changed` run widens to the full inventory, and only a complete, successful,
  unrestricted full run clears the marker. Concurrent runs cannot clear a newer
  marker. A restricted `--tests` run without a selection file cannot clear it.
- Renaming an invalidation file into documentation, such as `composer.lock` to
  `docs/composer.md`, forces a full run. Both paths of a rename are checked.
- A planned case without a terminal result is reported as `MISSING`, makes the
  run incomplete and exits with `1`.
- An empty outcome carries `emptyReason` and `scope` in the JSON report. A full
  run without any test file exits with `1`; no changes, documentation-only
  changes and filter exclusions exit with `0` and their reason.
- The selection report, warnings and CLI diagnostics go to stderr. stdout only
  carries the plan or the test report.
- Empty path options and a missing `--tests` directory are rejected explicitly.

### Changed

- The failure history file is version 2. Version 1 files remain readable.
- `--tests` no longer uses different inventories for full and `--changed` runs.
- Mago is pinned to 1.61.0. `mago analyze src` is a CI gate; maintainability
  lint metrics are warnings, and the contract harness is excluded from the
  analyzer.

## 0.1.0

First experimental release.

### Included

- PHP test definitions returning `TestDefinition` values, with positional and
  named datasets and skip reasons.
- Typed assertions through `expect()`; no dynamic call forwarding.
- Explicit resources with `Scope::Test` and `Scope::Worker`, lazy acquisition,
  dependency planning and ordered cleanup.
- Dependency-driven planning that refuses partial datasets, untyped or
  unsupported parameters, container injection, circular dependencies and
  Worker-to-Test dependencies.
- Worker invalidation after a failed acquisition or a Test cleanup failure.
- `Runtime::invoke()` for using the same composition outside the runner.
- `kaly-tests` CLI with full runs, `--changed[=REF]`, `--plan`, filters, tags,
  failure history, bootstrap loading and JSON reports.
- Convention-based selection with directory maps, transitive module dependency
  propagation, invalidation paths and conservative fallback to a full run.
- Independent engine and selection contract harness.
- Opt-in PostgreSQL contract check.

### Known limits

- Sequential execution only; no parallelism, success cache or coverage.
- Selection is convention-based, not sound impact analysis.
- No PHPUnit compatibility layer, native mocking or framework adapter.
- Silent resource corruption cannot be detected by the engine.
- The JSON report uses `schemaVersion: 1` and is not a frozen compatibility
  promise during `0.x`.
