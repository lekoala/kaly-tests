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
2. recovers a previously interrupted mutation transaction when possible;
3. runs the selected tests as the baseline;
4. applies one mutation at a time;
5. checks that the mutated file remains syntactically valid PHP;
6. runs the selected tests in a new process;
7. restores the original bytes and verifies their hash;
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
JUnit, events, plan inspection and catalog inspection are rejected in mutation mode.

## Restoration and interruption safety

The original source is copied byte for byte to `.kaly-tests/proof/original.bin`
before mutation. `.kaly-tests/proof/transaction.json` is a minimal versioned
journal containing only the workspace-relative source path and the expected
original and mutated hashes; the backup location is runner-owned and is never
read from the journal. Source replacement uses a verified temporary file and
atomic rename where the platform supports it, preserving the existing
permission bits. After a hard interruption, the next mutation invocation
attempts recovery before generating new mutations. Recovery canonicalizes the
source path, refuses workspace escapes and proof-state files, and verifies the
fixed backup hash before replacing anything. An invalid journal, missing or
corrupted backup, or unexpected current content stops recovery with a manual
intervention diagnostic. Mutation targets must be workspace files; test
definitions, runner internals, proof state and report paths that would
overwrite protected files are rejected. Report paths are validated before the
baseline and again before writing: a test-convention path is refused even
before it exists, an existing PHP file is refused even when custom selection or
a symlink hides it from the lexical inventory, and baseline
`definitionLocation`/`callbackLocation` metadata protects the concrete source
files that participated in the evidence.

If the current file changed concurrently and matches neither hash, Kaly Tests
refuses to overwrite it silently. The conflicting file is left untouched and
the byte-exact original remains available at the backup path. Resolve that
conflict manually before running the proof again.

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
  another proof already uses the workspace, or interrupted recovery found an
  unsafe concurrent modification.
