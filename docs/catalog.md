# Test catalogs and lightweight specifications

A test catalog is an optional Markdown document that describes important
expected application behavior. It gives each behavior a stable scenario
identifier, while ordinary PHP test definitions own the executable
verification.

A catalog is useful when the expected behavior should be readable by a product
owner, reviewer or coding agent without reading PHP. It is not required for
ordinary technical regressions, and it is not a test management platform.

The runner uses the catalog to answer one narrow question: which documented
scenarios currently have an implementation? Implementation presence does not
prove that the assertions are correct, sufficient, recently executed or cover
the code paths that matter.

## Creating a catalog

The conventional location is `tests/catalog.md`, relative to the project root:

```markdown
# Test catalog

This catalog describes important expected application behavior.

## Identifier conventions

| Prefix | Family | Responsibility |
| --- | --- | --- |
| Q | Queries | Search, filtering and pagination |
| R | Rights | Access and tenant isolation |

## Query behavior

### Q04 — HTML and JSON equivalence

Both endpoints must return identical row identities,
ordering and totals for the same query.

## Access boundaries

### R06 — Tenant isolation

Rows and totals from another tenant must never be exposed.
```

The document is descriptive Markdown. It has no executable instructions and no
mandatory Given/When/Then syntax. Level-two headings group scenarios. Only
level-three headings in the exact form `### ID — Title` declare scenarios.
The dash is the Unicode em dash `—`.

A clear title is enough; descriptive paragraphs are optional. Ordinary prose,
documentation headings and inline examples do not create scenarios. Scenario-
looking headings inside fenced code blocks are ignored.

## Scenario identifiers

Identifiers use this strict grammar:

```text
^[A-Z][0-9]{2}(?:\.[a-z][a-z0-9]*(?:-[a-z0-9]+)*)?$
```

Examples: `Q04`, `R06.tenant`, `U01.plain`, `A05.bulk-archive`.

The optional suffix is lowercase kebab-case and starts with a letter. The two
digits are part of the identity, not a priority, execution order or release
phase. Gaps are allowed. Do not reassign a retired identifier to unrelated
behavior, and do not write combined references such as `R03/R04`.

Prefixes belong to the application. Declare every supported prefix in the
required `## Identifier conventions` table. Choose families by behavioral
intent, not by the technical mechanism used to validate them.

## Referencing a scenario

A definition whose name exactly matches a scenario identifier implements that
scenario:

```php
use function Kaly\Tests\test;

return [
    test('Q04', function (DemoApp $demo): void {
        // Verify the documented behavior.
    }),
];
```

A class-based implementation uses the same exact scenario name through
`#[Test]`:

```php
use Kaly\Tests\Test;
use Kaly\Tests\TestCase;

final class CustomerListTest extends TestCase
{
    #[Test('Q04')]
    public function htmlAndJsonEquivalence(DemoApp $demo): void
    {
        // Verify the documented behavior.
    }
}
```

The catalog owns the canonical title. Do not duplicate it in the definition
name. Execution identities remain unchanged:

```text
tests/CustomerList.test.php::Q04
tests/CustomerList.test.php::Q04::#1
```

A title change therefore does not change exact targeting, dataset identity or
worker dispatch identity. Dataset cases inherit
the title of their parent definition in human-readable and JSON reports.

Ordinary definitions remain valid without a catalog reference:

```php
test('normalizes empty strings', function (): void {
    // Technical regression.
});
```

When a catalog is active, a valid identifier with an undeclared prefix, a valid
identifier with no scenario entry, and malformed identifier-like names such as
`Q4`, `Q04: title` or `U01.2grid` are configuration errors. Names beginning
with one ASCII uppercase letter followed by a digit are reserved for this
validation; ordinary prose names retain their existing meaning.

## Loading and CLI options

| Option | Behavior |
| --- | --- |
| `tests/catalog.md` | Loaded automatically when present |
| `--catalog=FILE` | Use an explicit catalog path |
| `--no-catalog` | Disable catalog loading and catalog metadata |
| `catalog` command | Inspect implementation completeness without execution |
| `--require-complete` | Fail catalog inspection when scenarios are missing |
| `--json=FILE` | Write the structured report for the current operation |

Changing `--tests` does not relocate the conventional catalog. An explicit
missing or unreadable catalog is a configuration error. `--catalog` conflicts
with `--no-catalog`, and `--require-complete` requires the `catalog` command.

## Targeting a scenario

With an active catalog, `--id` also accepts a scenario identifier:

```sh
php vendor/bin/kaly-tests --id=Q04
php vendor/bin/kaly-tests plan --id=Q04
```

The identifier selects the one definition that implements the scenario and all
of its dataset cases, so the command survives moving the test to another file.
It is resolved to that definition's execution identity
(`tests/one.test.php::Q04`); reports and workers only
ever see execution identities.

Resolution discovers the configured inventory, because uniqueness cannot be
proved from one file, but acquires no resource and runs nothing else. A
definition file that fails discovery therefore fails the invocation. Like other
targets, a scenario target is a restricted run and cannot be combined with
`--changed`, `--tests`, `--filter`, `--without` or `--requires`.

| Situation | Result (exit `2`) |
| --- | --- |
| The identifier is not in the catalog | `Unknown catalog scenario "Q77"` |
| The scenario is documented but not implemented | `Catalog scenario "Q05" is documented but has no implementation` |
| Several definitions implement it | Catalog reference validation fails with each duplicate implementation |
| No catalog is active (`--no-catalog`, none found) | Refused: pass `--catalog=FILE` or an exact identity (`CLASS::METHOD` or `FILE::NAME`) |

An identity that contains `::` is always an execution identity, as before.

## Inspecting completeness

```sh
php vendor/bin/kaly-tests catalog
php vendor/bin/kaly-tests catalog --require-complete
php vendor/bin/kaly-tests catalog --json=catalog.json
```

Example output:

```text
Catalog: tests/catalog.md
SHA-256: ...

Documented scenarios:       49
Implemented scenarios:      46
Missing implementations:     3
Unknown prefixes:            0
Unknown scenarios:           0
Invalid references:          0
Duplicate implementations:   0
Uncataloged definitions:     7

MISSING U02 — Enhanced interaction
```

The `catalog` command is a planning-only operation. It discovers and plans the
complete inventory but does not execute callbacks, acquire resources, start
workers or
produce JUnit results.

One executable scenario maps to one definition. A definition with several
dataset cases counts once, and a skipped definition still counts as
implemented. Duplicate implementations are reported separately.

A global completeness conclusion requires the normally configured unrestricted
inventory. The `catalog` command therefore rejects selection and execution
restrictions such as `--changed`, `--filter`, `--without`, `--requires`,
`--id`, positional targets, `--workers`, `--junit`, `--events` and
`--progress`. Options that only affect execution or workers are likewise
rejected: `--worker-timeout`, `--slowest` and `--slowest-ms`. An explicit `--tests`
override is rejected in this version even when it names the same directory.

A catalog may exist before any PHP test. If the inventory is valid but empty,
all scenarios are reported missing. Report-only mode exits successfully;
`--require-complete` fails when implementations are missing.

| Exit code | Meaning |
| --- | --- |
| `0` | Valid inspection, including missing implementations in report-only mode |
| `1` | Missing implementations in strict mode, or invalid discovery/planning |
| `2` | Invalid catalog, invalid references, conflicting implementations or invalid options |

`duplicateImplementations` counts conflicting definitions, not distinct
conflicting scenarios: when two definitions implement one scenario, the counter
is two. It is a diagnostic weight for the conflicting implementation inventory,
not a count of scenarios.

## Partial runs and execution reports

Catalog parsing is supervisor-only. Workers never load the catalog. Ordinary
selected runs do not discover unrelated test files just to compute completeness.
They still validate the catalog document and the references they actually
discover, including duplicates already visible in that selection.

Only the `catalog` command computes missing scenarios and global implementation
completeness. A green changed-only execution never implies catalog
completeness.

When a catalog is active, human-readable results append the canonical title:

```text
✓ PASSED  tests/Customers.test.php::Q04 — HTML and JSON equivalence
```

Text plans include a `catalog:` line. Plan and run JSON add an optional
`catalog` object:

```json
{
    "id": "tests/Customers.test.php::Q04",
    "declarationKind": "closure",
    "class": null,
    "method": null,
    "name": "Q04",
    "catalog": {
        "id": "Q04",
        "title": "HTML and JSON equivalence"
    }
}
```

Uncataloged entries use `catalog: null` when a catalog is active. When no
catalog is active, the field is omitted. JUnit output and execution identities
are unchanged.

## Machine-readable catalog reports

`catalog --json=catalog.json` writes a separate document kind:

```json
{
    "schemaVersion": 1,
    "kind": "catalog",
    "catalog": {
        "path": "tests/catalog.md",
        "sha256": "..."
    },
    "inventoryComplete": true,
    "inventoryStatus": "valid",
    "totals": {
        "documented": 49,
        "implemented": 46,
        "missing": 3,
        "unknownPrefixes": 0,
        "unknownScenarios": 0,
        "invalidReferences": 0,
        "duplicateImplementations": 0,
        "uncataloged": 7
    },
    "scenarios": [
        {
            "id": "Q04",
            "title": "HTML and JSON equivalence",
            "line": 12,
            "status": "implemented",
            "implementations": [
                {
                    "id": "tests/Customers.test.php::Q04",
                    "file": "tests/Customers.test.php",
                    "line": 42,
                    "declarationKind": "closure",
                    "class": null,
                    "method": null,
                    "name": "Q04"
                }
            ]
        }
    ],
    "uncataloged": [],
    "diagnostics": []
}
```

Implementation and uncataloged entries expose the same declaration
instrumentation as plan and run JSON: `declarationKind` is `closure` or
`method`, `class` and `method` identify a class-based test (`null` for a
functional closure), and `name` is the definition name after a custom
`#[Test]` rename. These fields do not participate in scenario or execution
identity.

`implemented` and `missing` are implementation-inventory statuses, not test
execution statuses. When discovery or planning fails, the report is explicitly
invalid: `inventoryComplete` is false, `inventoryStatus` is `"invalid"`, the
implementation, missing and uncataloged totals are `null`, unproven scenarios
use `"status": "unknown"`, and `uncataloged` is `null`. The report does not
list `MISSING` scenarios in that state because a partial or failed inventory
cannot support that conclusion. Actionable `invalid-inventory` diagnostics are
included where available. A strict completeness failure still writes the valid
report.

## Catalog changes and selection

For conservative changed-file impact selection, invalidate or map the configured
catalog path explicitly:

```php
SelectionConfig::create()
    ->invalidateOn('tests/catalog.md');
```

A changed catalog conservatively invalidates selection. A modified specification
may require implementation review as well as fresh execution; re-executing a test
does not prove its assertions were correctly adapted.

## Runnable example

A tiny self-contained project is available in `examples/catalog`. It contains
one implemented documented scenario, one intentionally missing documented
scenario and one ordinary uncataloged test:

```sh
cd examples/catalog
php ../../bin/kaly-tests
php ../../bin/kaly-tests catalog
php ../../bin/kaly-tests catalog --require-complete
```

Normal execution shows the canonical title next to `tests/behavior.test.php::Q04`.
Report-only inspection exits successfully while reporting `Q05` as missing;
strict completeness exits `1` until that scenario is implemented. The example
uses no application resources or external services.

## Progressive adoption

Introduce a catalog incrementally:

1. Document one behavior worth preserving.
2. Run the `catalog` command and see it as missing.
3. Implement an ordinary PHP definition named with its identifier.
4. Keep unrelated technical tests uncataloged.
5. Let the application decide whether CI uses report-only or strict mode.

Do not adjust specifications merely to improve completeness counts. Review
whether the assertions genuinely protect the documented behavior.

## Parser boundaries

The supported Markdown subset is deliberately narrow and line-oriented. LF and
CRLF input are supported. Backtick and tilde fenced blocks are ignored. Closing fences must use the
same character, be at least as long as the opening fence and have no trailing
info text. The prefix table is read only inside `## Identifier conventions`;
a top-level or level-two heading ends that section. The table must start with
a `Prefix`/`Family` header and separator row, and each declaration needs one
uppercase ASCII prefix plus a non-empty family name. The parser
reports duplicate identifiers, duplicate or malformed prefixes, undeclared
scenario prefixes, empty titles, malformed scenario-like headings, invalid
identifiers and missing convention information with file and line details.
There is no general Markdown AST, parser cache, persistent index or generated
catalog file.
