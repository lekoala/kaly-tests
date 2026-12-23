# Targeted mutation proof

Kaly Tests provides targeted mutation testing as a lightweight development
tool, not as a comprehensive mutation-testing framework. It automates the
everyday practice of temporarily changing a line of code to verify that a test
reacts as expected. Select a source location and a test, and let the runner
explore operator variations, execute the tests and safely restore the original
source. For comprehensive mutation testing, coverage-driven analysis and
project-wide mutation scores, use a dedicated tool such as Infection.

**Kaly Tests focuses on the sensitivity of a specific test to a specific piece
of code.**

## Run a targeted proof

```sh
php vendor/bin/kaly-tests mutate src/Price.php:42 tests/Price.test.php
```

A line range is supported:

```sh
php vendor/bin/kaly-tests mutate src/Price.php:42-48 --filter='/boundary/'
```

Explicit test targeting is required. Use a positional test file, `--id`,
`--filter` or `--tests`; resource, selection and bootstrap options remain
available as needed. Every mutation executes the same selected tests
sequentially in a new CLI process. Each isolated execution is bounded to 30
seconds by default; use `--mutation-timeout=SEC` for a different positive
bound. A timeout terminates the direct runner and makes a best-effort attempt
to terminate the visible process tree, including child processes spawned by
the mutated code. POSIX enumeration is a snapshot of numeric process IDs: a
process first spawned or already reparented outside that snapshot can escape
cleanup, and PHP has no portable process-identity handle for the escalation.
Independent of tree cleanup, the direct runner is terminated through its
process handle when the external signaling utility is unavailable. A timeout is
invalid proof evidence, never detection.

For a regression test that is expected to kill every generated mutation, opt in
to strict detection:

```sh
php vendor/bin/kaly-tests mutate \
    src/Price.php:42 \
    tests/Price.test.php \
    --require-detected
```

Without `--require-detected`, a surviving mutation is evidence to analyze, not
automatically a failed proof: some mutations are equivalent in their type or
input domain, and some behavior is intentionally unspecified. With
`--require-detected`, any surviving generated mutation exits `1` after the
complete report has been printed.

Example output:

```text
Kaly Tests — Mutation proof

Target · src/Price.php:42

Baseline · 4 tests · PASS
DETECTED · Line 42: >= → > · witness tests/Price.test.php::boundary
DETECTED · Line 42: >= → < · witness tests/Price.test.php::boundary
UNDETECTED · Line 42: >= → <=
Final baseline · 4 tests · PASS

Proof summary
Target · src/Price.php:42
Source restoration
VERIFIED

Final baseline
PASS

2/3 mutations detected
```

## Generated mutations

The generator uses PHP's native `PhpToken::tokenize()` and therefore requires no
additional dependency. It mutates only supported operator tokens on the targeted
lines; strings and comments are not rewritten. Each mutation is independent and
is applied at its recorded byte position, so duplicate operators on one line do
not replace one another.

Supported families are:

- strict and loose equality: `===`, `!==`, `==`, `!=`
- comparisons: `>`, `>=`, `<`, `<=`
- boolean operators: `&&`, `||`
- arithmetic operators: `+`, `-`, `*`, `/`
- increment and decrement: `++`, `--`
- lowercase boolean literals: `true`, `false`

Instruction removal, return-value rewriting, method-call removal, whole-file
campaigns and Git-diff targeting are outside the current scope.

## Proof lifecycle

For each invocation, Kaly Tests:

1. acquires an exclusive workspace proof lock;
2. checks that the target file is recoverable byte for byte from the Git index
   and is not hidden by `assume-unchanged` or `skip-worktree`;
3. runs the selected tests as the baseline;
4. applies one mutation at a time;
5. checks that the mutated file remains syntactically valid PHP;
6. runs the selected tests in a new process;
7. restores the original bytes and verifies them;
8. runs the selected tests again as the final baseline.

A mutation is `DETECTED` only when a genuine assertion failure occurs in the
body of a test that passed the initial baseline. The runner compares test
identities and statuses across baseline, mutation and final baseline: missing
or unexpected cases, unexpected skips, resource-acquisition failures, cleanup
failures, timeouts and unexpected runtime errors are invalid evidence, never
positive proof. It is `UNDETECTED` when the selected run otherwise remains
successful. It is `INVALID` when the comparison or infrastructure does not
provide behavioral evidence.

A failing baseline stops the proof before any mutation. A run containing only
skipped cases, no passing behavioral case or risky assertion-free cases is not
valid proof evidence. Restoration
failure stops later mutations and skips the final baseline. A failing or
different final baseline invalidates the proof because restoration or unrelated
workspace state cannot be trusted. Nested executions always use fresh validation;
JUnit, events and plan inspection are rejected in mutation mode.

## Restoration and interruption safety

The target file must be tracked and byte-identical to the content Git can
restore from the index. Files marked `assume-unchanged` or `skip-worktree`
are refused even when `git diff` hides their state, and text normalization
that makes the worktree bytes differ from the restorable indexed content must
be resolved first. Only that file matters: the rest of the workspace may be dirty, and the change does not need
to be committed. Stage the code you just wrote, then prove it:

```sh
git add src/Price.php
php vendor/bin/kaly-tests mutate src/Price.php:42 tests/Price.test.php
```

During the proof, the original bytes stay in memory and are written back after
every mutation, so ordinary restoration never goes through Git. An error or,
when the `pcntl` extension is available, Ctrl-C also restores the file and
terminates the active test process.

Git is the safety net for a hard interruption such as a killed process. The
mutation is then visible in `git diff`, and `git restore src/Price.php` brings
the original back. The next proof refuses to start while the file differs from
the index. Review the diff before staging it: it may be a leftover mutation.

If the file changes while a mutation is applied, Kaly Tests does not overwrite
it and stops the proof. The file may then contain both the mutation and the
other change; review it with `git diff`.

Mutation targets must be workspace files; test definitions, runner internals
and report paths that would overwrite protected files are rejected. Report
paths are validated before the baseline and again before writing: a
test-convention path is refused even before it exists, an existing PHP file is
refused even when custom selection or a symlink hides it from the lexical
inventory, and baseline `definitionLocation`/`callbackLocation` metadata
protects the concrete source files that participated in the evidence.

This tool intentionally edits the real workspace for a short time. Use it only
in a local workspace with exclusive access; do not run it while a web server or
another process must observe the same source tree. The proof lock excludes other
`kaly-tests mutate` invocations, not unrelated tools.

## JSON report

`--json=FILE` in mutation mode writes a machine-readable mutation report, not
an ordinary run report:

```sh
php vendor/bin/kaly-tests mutate \
    src/Price.php:42 \
    tests/Price.test.php \
    --json=mutation-proof.json
```

The document has `schemaVersion: 1`, `kind: "mutation-proof"`, the target file
and lines, baseline and final-baseline evidence, restoration status,
`mechanicsValid`, strict-mode fields and one entry per mutation. A mutation
entry includes its generated id, description, file, line, original token,
replacement, status and optional failure witness.

## Exit semantics

- `0`: the proof mechanics were valid; in strict mode, every generated mutation
  was also detected;
- `1`: the baseline or final baseline was invalid, a mutation was structurally
  invalid, restoration failed, or `--require-detected` saw a surviving mutation;
- `2`: the invocation was invalid, no supported operator exists in the target,
  another proof already uses the workspace, or the target is not recoverable
  byte for byte from the Git index.
