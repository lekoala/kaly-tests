# Workspace selection

The default safety net is the full suite. For local iteration, `--changed` uses
working-tree Git changes and project conventions to select candidate test
files before loading definitions or acquiring resources. The unit of selection
is the test file, not individual closure calls. For direct local work,
positional and exact-identity targets can also run one file, one source location or one dataset case without
regex matching.

The workflow is:

```sh
vendor/bin/kaly-tests --changed --plan
vendor/bin/kaly-tests --changed
vendor/bin/kaly-tests --changed=origin/main --plan
```

A plan is an inspection, not an execution:

```text
Changed:
  M src/Booking/Service.php

Selected: 1 test file(s)
  tests/Booking/Service.test.php

Reasons:
  tests/Booking/Service.test.php: module Booking (src/Booking/Service.php)
```

The selection report, its reasons and warnings go to stderr; the plan or the
test report goes to stdout. This keeps stdout clean for tooling and avoids
producing output before the tests run.

`--changed` uses only working-tree status (including untracked files). With a
reference, `--changed=REF` combines that working-tree status with
`git diff --name-status REF...HEAD`. The three-dot form compares the merge
base, so commits already on the reference branch are not treated as new. A
blank reference (`--changed=`) is a configuration error.

## Catalog completeness is separate

Selection still happens before test-file discovery when a catalog is active.
A selected run validates only the catalog references in the files it actually
discovers; it does not load unrelated definitions and a green partial run does
not prove specification completeness. Use the unrestricted
`vendor/bin/kaly-tests --catalog-check` inspection for global missing-scenario
conclusions. If specification edits should widen execution selection, declare
that explicitly with `invalidateOn('tests/catalog.md')` or a project-specific
map. See [Test catalogs](catalog.md).

## Configuration

Selection reads `tests/selection.php` by default, or `--selection=FILE`:

```php
<?php

declare(strict_types=1);

use Kaly\Tests\Selection\SelectionConfig;

return SelectionConfig::create()
    ->tests('tests')
    ->map('templates/', 'tests/View/')
    ->invalidateOn('config/')
    ->moduleRoot('src')
    ->module('Booking', 'Shared')
    ->module('Billing', 'Shared')
    ->module('Reporting', 'Booking', 'Billing');
```

| Method | Effect |
| --- | --- |
| `tests(...$directories)` | Test directories for the inventory and a default full run; defaults to `tests` |
| `map($source, $target)` | A change at `$source` selects `$target`; every matching map contributes |
| `invalidateOn(...$paths)` | A change under any path forces a full run, before documentation exclusion |
| `moduleRoot($root)` | Configures the application module root; defaults to `src` |
| `module($module, ...$dependsOn)` | Declares that `$module` consumes the listed modules; repeated calls merge |

`map()` accepts directories and exact files on both sides:

```php
return SelectionConfig::create()
    ->tests('tests')
    ->map('src/Store', 'tests/Store/')              // directory prefix
    ->map('src/TaskRegistry.php', 'tests/registry.test.php') // exact files
    ->invalidateOn('src/Task.php');
```

Paths match on a boundary: `src/TaskRegistry.php` matches that file and nothing
below it, and `src/Store` matches `src/Store/...` but never `src/Storefront.php`.
A file target selects exactly that test file; a directory target selects every
test below it. A flat source file is therefore mappable without a module: the
alternative is an unclassified change and a full run.

Selection paths are canonicalized lexically before matching: `./src/Store`,
`src//Store` and `src\\Store` denote the same configured path as `src/Store`.
This canonical identity does not require the file to exist, so a deleted source
or test remains selectable by its logical workspace path. `.` is the explicit
workspace-root path: a root test inventory scans the project root, `map('.',
...)` matches workspace-relative changes, a map target of `.` denotes the whole
test inventory, and `invalidateOn('.')` forces a full run for any workspace
change. Absolute paths, drive-qualified paths and paths
escaping the workspace through `..` are configuration errors. Calling `tests()`
without arguments simply leaves the default `tests` inventory unchanged; passing
an empty string is different and invalid. Empty test-directory, map or
invalidation paths are configuration errors rather than ignored entries.

Module names are single workspace path segments: empty, whitespace-padded,
dotted or separator-containing names are configuration errors, as are empty or
self dependencies. Names are matched against `<moduleRoot>/<module>/`; the root
is `src` unless `moduleRoot()` configures another convention such as `modules`
(or `.` for first-level workspace directories). Dependency matching is
case-insensitive on Windows and case-sensitive elsewhere. A change
to `src/Booking/...` (or `modules/Booking/...` with that configuration) selects
`<test-directory>/Booking/...` in every configured test
directory. A dependency declaration selects the consumer's test prefix
transitively, even when a directory map matched first. This is why the
mapped-module test exists: a binding or shared-module change must not disappear
behind an earlier mapping.

The directories declared by `tests()` are the default inventory in every mode.
An explicit `--tests=DIR` restricts the inventory to that path for the
invocation, in full runs as well as `--changed` and `--plan`. Maps and module
dependencies still come from the selection file, so a nested path such as
`tests/Booking` inherits the nearest `selection.php` and `resources.php`.
Without a selection file, the built-in `tests` root is the convention root; a
custom root must declare itself in `selection.php`.

## Explicit targets

A positional argument selects one test file inside the configured inventory:

```sh
vendor/bin/kaly-tests tests/Booking/Service.test.php
vendor/bin/kaly-tests tests/Booking/Service.test.php:42
vendor/bin/kaly-tests --id="tests/Booking/Service.test.php::rejects expired bookings"
```

`FILE` runs every definition in that file without loading unrelated definition
files. `FILE:LINE` resolves the single definition declared at that line, or the
definition whose callback source range contains that line. It is an invocation
error when no definition or several definitions match; the runner never widens
such a miss to the whole file or suite.

`--id` is exact identity matching, not `--filter`: no regular expression, no
substring expansion and no wildcard. A test identity selects all its dataset
cases; an exact case identity selects only that case. Unknown identities exit
with `2`. With an active catalog, `--id=Q04` targets the definition that
implements scenario `Q04`, wherever it lives
([catalog.md](catalog.md#targeting-a-scenario)).

Explicit targets are mutually exclusive with `--changed`, `--tests`, `--filter`,
`--without`, `--requires` and each other. A targeted run is restricted: it never
prunes failure-history entries outside the files it discovered, never clears an
incomplete full-run marker and never counts as full inventory validation.

## Built-in rules

- A changed or added `.test.php` file inside the configured test directories
  selects that file. A `.test.php` outside them is reported and ignored, like
  the full run ignores it.
- A deleted test file selects the remaining tests in the same conventional
  module (`tests/<module>/`) and any surviving tests under an explicit map for
  the corresponding source module.
- A renamed test file selects its new path and prunes the old failure identity.
- A changed file under the test directory that is not a test file forces a full
  run (support fixtures are not analyzed). Keep probes outside the inventory;
  see [Exploration](exploration.md#where-probes-live). A support file renamed
  out of the test directory is treated as a deletion and also forces a full
  run.
- A deletion or rename under the configured module root, `templates/` or a
  mapped source forces a full run, including a mapped Markdown asset moved to
  an ignored path and a source file renamed to `*.test.php`. Both paths of a
  rename are inspected before the test-file and documentation exclusions.
- A change to a source module with no selected tests and no consumers forces a
  full run and is listed as unclassified. Likewise, a documentation-like source
  explicitly mapped to a target that contains no test in the current inventory
  widens to a full run: an empty mapping is not proof that the change is
  irrelevant. The same conservative widening applies when dependency propagation
  reaches a consumer whose explicit module map target contains no test.
- Unclassified changes outside known conventions force a full run.
- Markdown files and `docs/` are ignored, unless the same change also touches a
  non-documentation path. An explicit `invalidateOn()` path wins over this
  exclusion, so `config/rules.md` can still force a full run.
- `.kaly-tests/` is local engine state and is ignored.
- The following paths force a full run by default: `composer.json`,
  `composer.lock`, `phpunit.xml`, `phpunit.xml.dist`, `mago.toml`,
  `phpstan.neon`, `.github/`, `.onedev/`, `<tests>/resources.php`,
  `<tests>/selection.php`, the loaded bootstrap and any explicit `--resources`
  or `--selection` file inside the workspace.

A full run selects the complete inventory; it is not an error. An unknown
change widens selection rather than silently dropping tests.

## Failure history

Previous failures are added to the candidate files until they pass or their file
disappears. An explicit `--tests=DIR` restriction applies to these entries too:
failures outside the current inventory stay in the store but are not selected.
Planning errors are retained in the same store under a separate
list, so a clean `--changed` run reintroduces a test whose signature or resource
is still invalid. A planning entry is cleared as soon as the test plans
successfully again.

The store also keeps a global incomplete marker. A worker lifecycle error or a
planned case without a result marks the run incomplete. The next `--changed`
run then selects the whole inventory instead of a subset. Only a complete,
successful, unrestricted full run clears the marker; `--tests`, `--filter`,
`--without`, `--requires` and explicit targets still narrow the run and cannot
clear it. `--plan` reads the marker but never writes it. The marker carries a
generation, so a concurrent run cannot clear a marker written after it started.

The default store is `.kaly-tests/failed.json`; change it with
`--failed-history=FILE`. Disable it for one run with `--no-failed-history`
or at the project level with `['failedHistory' => false]` in
`tests/config.php`. Use `--failed-history` to enable it for one run.
The file is
read and rewritten under a lock, then replaced atomically, so concurrent
supervisors preserve each other's entries. An unreadable or corrupt store is
never treated as proof that no failure exists: `--changed` widens to the full
selection and reports the invalid store. A partial or restricted run leaves the
invalid store untouched. A complete, successful, unrestricted and unfiltered
validation may rebuild it from the validated inventory under the same exclusive
lock and atomic replacement; the reconstruction is reported explicitly. Skipped
or validation-reused cases are not fresh evidence, so a run containing them
cannot rebuild a corrupt store.

### One history per composition

The same test can be executed against several compositions, for example one
contract on SQLite and on PostgreSQL. A test id is the behaviour, not the
environment, so it stays identical. The history is partitioned by the resources
file that was actually resolved: `tests/resources.php` keeps the shared store,
any other file gets `.kaly-tests/compositions/<normalized-path>-<hash>.json`,
named from the normalized path and never from its content, so editing a factory
does not orphan previous failures. The short path hash keeps distinct names such
as `config/db/one.php` and `config/db-one.php` from sharing one history.

Whether the file was found by convention or passed with `--resources` does not
matter: the same file shares one history, two files never do. A nested
`tests/Pilot/resources.php` is a composition of its own even when the inventory
alone would have selected it.

A failure in one composition therefore never hides a success in another, and two
compositions cannot clear each other's entries. Pass `--failed-history=FILE` to
manage the store yourself, which is the option to use when a single resources
file adapts its factories from environment variables. A plan does not write history:
`--plan` reads the store for selection but never prunes or updates it. Skipped
and excluded cases are never treated as successes. A risky case is retained
unless the run used `--allow-risky`.

Add `.kaly-tests/` to `.gitignore`: the selector already ignores it, so an
untracked history file does not force a full run. A killed supervisor cannot
record a marker, and branch switches can carry stale identities; delete the
file if it becomes inconsistent. The marker is a safety net, not a correctness
guarantee.

## Outcomes

| Situation | Behavior |
| --- | --- |
| No changes | `no_workspace_changes`, exit `0` |
| Only documentation or local-state changes | `no_relevant_changes`, exit `0` |
| No test file in the inventory | `no_tests_found`, exit `1` |
| Configuration invalid or missing test directory | `InvalidArgumentException`, exit `2` |
| A selected test file disappeared before discovery | Error, exit `2` |
| No changes but previous failures exist | Failed files are selected |
| `--filter` matches no case | `InvalidArgumentException`, exit `2` |
| Tag filters remove every plan | `excluded_by_filters`, exit `0` |

`--filter`, `--without` and `--requires` apply after planning. Because
`--filter` is a direct case query, a complete miss is an invocation error rather
than a successful empty validation. Tag exclusions can still reduce a valid
selection to zero; that is reported as `excluded_by_filters` with exit `0`.
When the filters are combined, the regex contract is evaluated first: a complete
regex miss remains an invocation error, while a regex match emptied only by tag
filters remains `excluded_by_filters`. Every non-error empty outcome prints
`No tests selected (<reason>).`, and the JSON document carries the same token
in `emptyReason`.

## Limits

Selection is only as good as the declared conventions and fallback rules.
Dynamic calls, DI bindings, templates, events and shared fixtures are not
generally captured by a PHP call graph. Always run the full suite before
integration; do not gate release correctness solely on a selected green run.
