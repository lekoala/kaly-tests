# Upgrade guide

Kaly Tests is experimental (`0.x`). This file records breaking changes that
require action in consuming projects.

## Unreleased — `--progress` removed

Remove `--progress` from commands and scripts; it is now rejected as an unknown
option. An interactive terminal shows a live status line automatically. When
output is redirected, use `--events=FILE` to follow a run in progress.

## Unreleased — text report verdict

The `Tests: ...` closing line is replaced by an `OK` or `FAILED` verdict. Read
the exit code or `--json=FILE` in scripts instead of parsing the text report.

## 0.18.0 — PHP 8.4 required

Kaly Tests now requires PHP 8.4. Projects remaining on PHP 8.3 can stay on the
0.17 line; fresh Composer resolution on that platform continues to select the
highest compatible release automatically. No test or resource API migration is
required for this change.

The direct `masterminds/html5` installation floor is gone because PHP 8.4's
native HTML5 parser is used by the supported Symfony DomCrawler lines. Keep
that package only if your project needs it for another purpose.

## 0.18.0 — PHP 8.4 property access

Terminal state accessors are properties rather than methods. Runtime behavior,
including lazy parsing and stale-response errors, is unchanged.

```php
// Before
expectResponse($web->response())->toHaveStatus(303);
$document = $web->document();
$url = $web->currentUrl();
$typed = expect($value)->toBeString()->value();
$reason = $failure->reason();

// Now
expectResponse($web->response)->toHaveStatus(303);
$document = $web->document;
$url = $web->currentUrl;
$typed = expect($value)->toBeString()->value;
$reason = $failure->reason;
```

`AssertionFailure::callerFile()` and `callerLine()` likewise become properties.
`location()` remains a method because it formats the location. Form methods such
as `values()` are unchanged: they neighbor `value($name)` and describe lookups,
not terminal object state.

The internal `TestDefinition` state accessors are `private(set)` properties.
They are marked `@internal`, but integrations that nevertheless inspect
definitions should replace calls such as `$definition->name()` and
`$definition->cases()` with property access.

## 0.17.0 — mutation proof requires Git

`mutate` refuses a target file that is untracked or differs from the Git index.
Run `git add` on that file first; the rest of the workspace may stay dirty. In
CI, a normal checkout already satisfies this.

The automatic recovery journal is gone. If a proof run by an earlier version was
killed, restore the source before upgrading: run `mutate` once with that
version. To copy `.kaly-tests/proof/original.bin` manually, first verify in
`.kaly-tests/proof/transaction.json` that the current source hash still matches
`mutatedHash` (or `originalHash` when nothing remains to restore) and that the
backup hash matches `originalHash`. If either differs, keep the current file
and reconcile it manually: copying the backup could erase local changes made
after the interruption.

## 0.17.0 — test catalogs removed

The `catalog` command, `--catalog`, `--no-catalog`, `--require-complete` and
scenario targeting through `--id=Q04` no longer exist. `tests/catalog.md` is no
longer loaded, and plan and run JSON no longer carry a `catalog` field.

Existing tests keep running: a definition named `Q04` is an ordinary test whose
report line shows only that name. To migrate:

- move the catalog title into the test, preferably as a method name such as
  `testAnExpiredInvitationCannotBeAccepted`;
- turn each unimplemented scenario into a method marked
  `#[Skip('Not implemented yet')]`, or keep it in a plain Markdown document;
- target tests by their exact identity instead of a scenario identifier, and
  remove the catalog options from scripts and CI.

## 0.16.0 — zero mandatory dependencies

The engine no longer requires `lekoala/kaly-di` or `psr/container`. No code
change is required in consuming projects: the public resource API, factory
signatures, scopes, lifetimes and error contracts are unchanged.

**If your project relied on the transitive installation of Kaly DI** — for
example because your own factories compose services with it — add
`lekoala/kaly-di` to your project's own `composer.json` explicitly. Using
Kaly DI (or any PSR-11 container) inside factories remains fully supported
as a consumer-side composition choice; it is simply no longer the engine's
resolution mechanism.

**Validation order.** Factory signature validation is identical in content
and messages, but the planner now validates a factory's whole signature
before recursing into dependencies. If a definition combined multiple
defects, the reported error precedence can differ; the set of accepted and
rejected signatures is unchanged.

## 0.16.0 — symbolic class-based identities

The identity of class-based tests changed shape one release after their
introduction, before the v1 contract freezes.

**Canonical symbolic identity.** A class-based test is now identified by its
fully qualified executing class and method — `App\Tests\AppointmentTest::testCancellation`
— with dataset cases appended as before (`::short`, `::#1`). The file is no
longer part of the identity. If you target tests with `--id`, replace
file-prefixed forms:

```sh
# Before (0.15)
kaly-tests --id=tests/Booking/AppointmentTest.php::AppointmentTest::testCancellation

# Now
kaly-tests --id=AppointmentTest::testCancellation
```

File-prefixed class identities are rejected with an explicit error rather
than aliased. Functional tests are unchanged: their identity stays
`FILE::NAME` because closures are anonymous. Positional `FILE` and
`FILE:LINE` selection is unchanged for both forms.

**Custom names are descriptions.** A custom `#[Test('name')]` no longer
replaces the method identity; it is display metadata. Reports print the
symbolic case identity, and `--filter` matches the custom text alongside
case identities, so selecting by scenario text still works:

```sh
kaly-tests --filter='an appointment cannot end before it starts'
```

If you consumed run or plan JSON, note that result `id` fields for
class-based tests are now symbolic; the `class`, `declaringClass` and
`method` instrumentation fields carry the structured form. Nothing else in
the JSON contract was removed; `resourceFactories` is additive.

**Inherited methods** keep the identity of the concrete executing class. The
class that declares the method is available as `declaringClass` metadata for
tooling that needs the declaration identity rather than the execution one.

**`TestCase` is now optional.** Existing `TestCase` subclasses are unchanged.
Ordinary classes may now declare tests with `#[Test]` methods alone; review
your `*Test.php` files for helper classes whose methods coincidentally carry
a `#[Test]` attribute import, though this is unlikely in practice.

## 0.15 — class-based declaration discovery

Files ending in `*Test.php` inside the test inventory are now discovery units:
they are loaded with `require_once` and inspected for concrete `TestCase`
subclasses. Projects that already had files matching that suffix for other
purposes must act before upgrading:

- Rename or move files named `*Test.php` that are not class-based test
  declarations (helpers, fixtures, ordinary classes). A file that declares no
  concrete `TestCase` subclass with at least one test method is a discovery
  error, not an ignored file.
- Move shared abstract test contracts out of the `*Test.php` convention (for
  example into `tests/Support/`), because an abstract-only `*Test.php` file is
  rejected and a shared parent must not be declared in another `*Test.php`
  file. Autoload the support class or require it explicitly from the
  implementation file.
- Remove top-level side effects from `*Test.php` files: they are now loaded
  during discovery, before any test runs. Declaration files must remain
  deterministic and free of output and setup side effects.

Functional files ending in `.test.php` are unchanged.

## 0.14 — Kaly DI 0.7

Kaly Tests now requires `lekoala/kaly-di` `^0.7`. Projects that constrain
`lekoala/kaly-di` directly, or install it together with Kaly, must move that
constraint to `^0.7` at the same time. No invocation migration is required for
the runner itself: it continues to use only `Kaly\Di\Injector` positionally
and does not expose `Definitions` registration in its own API.

There is no compatibility layer for kaly-di 0.6.

## 0.13 — fresh scoped validation model

The validation model was simplified around explicit scope, explicit resource
composition and fresh execution. There is no validation memory: a reported
verdict is evidence only for the invocation and scope that produced it.

### Command invocation

| Previous invocation | Current invocation |
| --- | --- |
| `kaly-tests --plan ...` | `kaly-tests plan ...` |
| `kaly-tests --catalog-check ...` | `kaly-tests catalog ...` |
| `kaly-tests --mutate=src/Price.php:42 tests/Price.test.php` | `kaly-tests mutate src/Price.php:42 tests/Price.test.php` |

`kaly-tests` without a command remains equivalent to `kaly-tests run`. Project
task interfaces should use the command-oriented form; direct invocation is the
canonical execution path:

```sh
php vendor/bin/kaly-tests run
php vendor/bin/kaly-tests run --changed
php vendor/bin/kaly-tests plan --changed
php vendor/bin/kaly-tests catalog --bootstrap=tests/bootstrap.php --catalog=docs/test-catalog.md
```

The explicit PHP form `php vendor/bin/kaly-tests ...` is a portable equivalent,
particularly on Windows.

`plan` accepts composition and selection options plus `--json`, but rejects
execution-only output, events, progress and worker configuration. `catalog`
accepts project definition inputs such as `--bootstrap`, `--resources` and the
conventional selection definition because it inventories the configured suite;
it rejects execution options and scope restrictions. Use `catalog
--require-complete` for strict implementation completeness.

### Removed validation memory

Removed without replacement:

- `--incremental` and incremental validation state;
- automatic failure-history selection;
- portable validation evidence;
- `tests/config.php` runner configuration;
- `--allow-risky`.

Do not replace these mechanisms with a project-local cache or journal. To
re-run a focused validation, select that scope explicitly with a path target,
`FILE:LINE`, `--id`, `--filter` or `--changed`. Use a full fresh run as the
integration and release safety net. Risky cases now fail a run whenever they
are encountered; fix the assertionless or non-performative test instead of
allowing the outcome globally.

State files left by the removed mechanisms under `.kaly-tests/` are ignored.
Do not delete the whole directory while a mutation proof is active: mutation
recovery still uses runner-owned operational state there.

### Selection behavior

`--filter` is the case-id validation scope. It cannot be combined with
`--changed`, a positional target or `--id`, because those are competing scope
constructors. It may be combined with `--tests` inventory restriction and with
resource-composition constraints:

```sh
kaly-tests run --filter='invoice total' --without=external-service
```

Changed-file selection is additive: additions and modifications contribute the
impact of their path, deletions the impact of their old path, and renames the
union of both paths. Known deletion and rename impact no longer forces a full
run. If a migration exposes an unmapped dependency, add an explicit `map()` or
module declaration in `tests/selection.php`; do not rely on the former broad
fallback.

### Reports

JSON run reports remain experimental but now expose authoritative top-level
`complete` and `successful` fields. Interpret them together with `scope`: a
successful filtered, targeted, changed or inventory-restricted run is not
evidence of successful full-project validation. `no_tests_found` is never
successful. `no_tests_found` also uses one canonical `<discovery>` runtime
error across JSON, JUnit and event reporting; other empty scopes remain empty
but successful only with their explicit `emptyReason`. Reports no longer contain
validation-reuse provenance because every reported case belongs to the current
invocation.

### Migration checklist

1. Replace removed mode flags in the project task interface, CI and
   documentation using the command table above.
2. Remove `--incremental`, failure-history options, portable-evidence options,
   `tests/config.php` and `--allow-risky` usage.
3. Keep `--bootstrap`, `--resources` and `tests/selection.php`; they are
   composition and inventory inputs, not removed validation memory.
4. Update any use of `--filter` that intersected it with `--changed` or exact
   targeting. Choose one scope constructor; `--tests` remains an inventory input
   and `--without`/`--requires` remain resource-composition inputs.
5. Run `kaly-tests plan --changed` before relying on a changed selection in a
   project with deletions, renames or newly mapped support files.
6. Finish with a full fresh `kaly-tests run` before integration or release.
