# Workspace selection

The default safety net is the full suite. For local iteration, `--changed` uses
working-tree Git changes and project conventions to select candidate test
files before loading definitions or acquiring resources. The unit of selection
is the test file, not individual closure calls. For direct local work,
positional and exact-identity targets can also run one file, one source location or one dataset case without
regex matching.

The workflow is:

```sh
php vendor/bin/kaly-tests plan --changed
php vendor/bin/kaly-tests --changed
php vendor/bin/kaly-tests plan --changed=origin/main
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
`php vendor/bin/kaly-tests catalog` command for global missing-scenario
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
change. This is what allows deletion impact to be determined without requiring
the deleted file to exist. Absolute paths, drive-qualified paths and paths
escaping the workspace through `..` are configuration errors. Calling `tests()`
without arguments simply leaves the default `tests` inventory unchanged; passing
an empty string is different and invalid. Empty test-directory, map or
invalidation paths are configuration errors rather than ignored entries.

Module names are single workspace path segments: empty, whitespace-padded,
dotted or separator-containing names are configuration errors, as are empty or
self dependencies. Every module referenced by a dependency declaration must
exist as a direct directory below the module root, unless the current change
itself deletes that module and therefore preserves its logical impact boundary.
An unknown or differently cased reference is a configuration error rather than
a silently narrower selection. Names are matched against `<moduleRoot>/<module>/`; the root is
`src` unless `moduleRoot()` configures another convention such as `modules`
(or `.` for first-level workspace directories). Module names and paths use one
case-sensitive Git-path contract on every platform. A change to
`src/Booking/...` (or `modules/Booking/...` with that configuration) selects
`<test-directory>/Booking/...` in every configured test directory. This
conventional impact is additive with every matching `map()`: an explicit map
adds its target but never replaces the conventional module target. A dependency
declaration likewise adds the consumer's test impact transitively.

The directories declared by `tests()` are the default inventory in every mode.
An explicit `--tests=DIR` restricts the inventory to that path for the
invocation, in full runs as well as with `--changed` and the `plan` command.
Maps and module dependencies still come from the selection file, so a nested path such as
`tests/Booking` inherits the nearest `selection.php` and `resources.php`.
Without a selection file, the built-in `tests` root is the convention root; a
custom root must declare itself in `selection.php`.

## Explicit targets

A positional argument selects one test file inside the configured inventory:

```sh
php vendor/bin/kaly-tests tests/Booking/Service.test.php
php vendor/bin/kaly-tests tests/Booking/Service.test.php:42
php vendor/bin/kaly-tests --id="tests/Booking/Service.test.php::rejects expired bookings"
```

`FILE` runs every definition in that file without loading unrelated definition
files. `FILE:LINE` resolves the single definition declared at that line, or the
definition whose callback source range contains that line. It is an invocation
error when no definition or several definitions match; the runner never widens
such a miss to the whole file or suite.

`--id` is exact identity matching, not `--filter`: no regular expression, no
substring expansion and no wildcard. Class-based tests use their canonical
symbolic identity `Class::method` (no file component); functional tests use
their file-prefixed `FILE::NAME` identity. A test identity selects all its
dataset cases; an exact case identity selects only that case. Unknown or
ambiguous identities exit with `2` rather than executing another producer of
the same final case identity. With an active catalog, `--id=Q04` targets the
definition that implements scenario `Q04`, wherever it lives
([catalog.md](catalog.md#targeting-a-scenario)).

Explicit targets are mutually exclusive with `--changed`, `--filter` and each
other. `--tests` may restrict the inventory around an exact target, and
`--without`/`--requires` may constrain its composition. Because an exact target
is a mandatory proof obligation, it is an invocation error if those resource
constraints remove it; the run never degrades that case to a successful empty
scope. A targeted run is restricted: it never counts as full inventory
validation.

## Built-in rules

- A changed or added `.test.php` or `*Test.php` file inside the configured test
  directories selects that file. A `.test.php` file outside them is reported
  and ignored, like the full run ignores it. The `*Test.php` suffix is more
  ambiguous because ordinary source and support classes can use it: outside the
  inventory, such a file is ignored only when a lexical scan finds a concrete
  `TestCase` declaration with a local `test*` method or direct method-level
  `#[Test]` attribute. Otherwise it keeps the ordinary source or support
  impact of its path instead of being silently dropped. An explicit `map()`
  declares the relevant input in both cases, and the mapped impact then applies
  normally. A class-based implementation may inherit from a contract in the
  same file or from support outside the `*Test.php` convention; discovery
  rejects a shared parent declared in another `*Test.php` file because its
  selection boundary would be misleading.
- A deleted test file selects the remaining tests in the same conventional
  module (`tests/<module>/`) and any surviving tests under an explicit map for
  the corresponding source module.
- A renamed test file selects its new path.
- A changed file under the test directory that is neither a functional nor
  class-based test file nor inert documentation forces a full run when neither an explicit map nor
  module conventions give it a narrower impact (support fixtures are not analyzed). This deliberately
  includes shared abstract `TestCase` contracts stored as support files, such as
  `tests/Support/CacheContractTestCase.php`: implementations are revalidated through the
  conservative full-run fallback rather than a guessed inheritance graph. Keep probes outside the
  inventory; see [Exploration](exploration.md#where-probes-live). A support
  file renamed out of the test directory is treated as a deletion and also
  forces a full run.
- Non-test changes use one additive impact rule: an addition or modification
  contributes the impact of its path, a deletion contributes the impact of its
  old path, and a rename contributes the union of both paths. A deletion or
  rename therefore stays narrow when module conventions or explicit maps know
  that impact, including a mapped Markdown asset moved to an ignored path or a
  source file renamed to `*.test.php` or `*Test.php`.
- A change to a source module with no selected tests and no consumers forces a
  full run and is listed as unclassified. Likewise, a documentation-like source
  explicitly mapped to a target that contains no test in the current inventory
  widens to a full run: an empty mapping is not proof that the change is
  irrelevant. The same conservative widening applies when dependency propagation
  reaches a consumer whose explicit module map target contains no test.
- Unclassified changes outside known conventions force a full run.
- Markdown files and `docs/` are inert when no explicit `map()` matches them,
  including documentation stored inside a source module. A mapped Markdown
  asset is not inert. An explicit `invalidateOn()` path also wins over this
  exclusion, so `config/rules.md` can still force a full run.
- `.kaly-tests/` is local engine state and is ignored.
- The following paths force a full run by default: `composer.json`,
  `composer.lock`, `phpunit.xml`, `phpunit.xml.dist`, `mago.toml`,
  `phpstan.neon`, `.github/`, `.onedev/`, `<tests>/resources.php`,
  `<tests>/selection.php`, the loaded bootstrap, any explicit `--resources`
  or `--selection` file inside the workspace, and project files first included
  while loading that bootstrap/resource/selection composition.

A full run selects the complete inventory; it is not an error. An unknown
change widens selection rather than silently dropping tests.

## No validation memory

`--changed` is deterministic for a given workspace and selection configuration:
it does not read previous outcomes and does not silently widen because an
earlier run was interrupted. A failed, incomplete or killed run already exits
unsuccessfully; choose a wider or full scope explicitly for the next validation.
A successful scoped run validates only that scope and is never full-project
validation.

## Outcomes

| Situation | Behavior |
| --- | --- |
| No changes | `no_workspace_changes`, exit `0` |
| Only documentation or local-state changes | `no_relevant_changes`, exit `0` |
| No test file in the inventory | `no_tests_found`, exit `1` |
| Configuration invalid or missing test directory | `InvalidArgumentException`, exit `2` |
| A selected test file disappeared before discovery | Error, exit `2` |
| `--filter` matches no case | `InvalidArgumentException`, exit `2` |
| Tag filters remove every plan | `excluded_by_filters`, exit `0` |

`--filter` is the case-id scope constructor over the selected inventory. It
may be combined with `--tests` because inventory restriction is a separate
dimension, but not with `--changed` or positional/identity targets because
those are competing scope constructors. `--without` and `--requires` remain
composable because they constrain the resource composition being validated
rather than constructing another validation scope. Because it is a direct case
query, a complete miss in a nonempty inventory is an invocation error rather
than a successful empty validation. An inventory that contains no test file at
all remains `no_tests_found` with exit `1`.

`--without` and `--requires` apply after planning. Tag exclusions can reduce a
valid selection to zero; that is reported as `excluded_by_filters` with exit
`0`. Every non-error empty outcome prints `No tests selected (<reason>).`, and
the JSON document carries the same token in `emptyReason`.

## Limits

Selection is only as good as the declared conventions and fallback rules.
Dynamic calls, DI bindings, templates, events and shared fixtures are not
generally captured by a PHP call graph. Always run the full suite before
integration; do not gate release correctness solely on a selected green run.
