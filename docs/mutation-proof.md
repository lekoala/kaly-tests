# Targeted mutation proof (experimental)

Kaly Tests can perform small lexical mutation experiments against one targeted
line or line range. This is not a mutation-testing framework and it does not
try to infer a project-wide mutation score. It is a surgical check for the
question: **would the selected tests notice if this operator changed?**

The feature is experimental. Its exact report shape may evolve during `0.x`.

## Run a targeted proof

```sh
vendor/bin/kaly-tests --mutate=src/Price.php:42 tests/Price.test.php
```

A line range is supported:

```sh
vendor/bin/kaly-tests --mutate=src/Price.php:42-48 --filter='/boundary/'
```

Ordinary targeting remains available. Use a positional test file, `--id`,
`--filter`, `--tests` or the project's resource, selection and bootstrap options
as needed. Every mutation executes the same selected tests in a new CLI
process.

For a regression test that is expected to kill every generated mutation, opt in
to strict detection:

```sh
vendor/bin/kaly-tests \
    --mutate=src/Price.php:42 \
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

Baseline · 4 tests
PASS

Line 42: >= → >
DETECTED
Witness: tests/Price.test.php::boundary · Expected true, got false.

Line 42: >= → <
DETECTED
Witness: tests/Price.test.php::boundary · Expected true, got false.

Line 42: >= → <=
UNDETECTED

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

A mutation is `DETECTED` when a test failure or test error provides a witness.
It is `UNDETECTED` when the selected run remains successful. It is `INVALID`
when the runner infrastructure, planning, mutation syntax or restoration does
not provide behavioral evidence. A syntax error is never counted as detection.

A failing baseline stops the proof before any mutation. A run containing only
skipped cases, no passing behavioral case or risky assertion-free cases is not
valid proof evidence, even when `--allow-risky` is forwarded. A failing final
baseline invalidates the proof because restoration or unrelated workspace state
cannot be trusted. Ordinary failure history is always disabled for mutation
executions, and evidence reuse, evidence production, JUnit, events and plan mode
are rejected in mutation mode.

## Restoration and interruption safety

The original source is copied byte for byte to `.kaly-tests/proof/original.bin`
before mutation. `.kaly-tests/proof/transaction.json` records the expected
original and mutated hashes before the source is touched. After a hard
interruption, the next mutation invocation attempts recovery before generating
new mutations.

If the current file changed concurrently and matches neither hash, Kaly Tests
refuses to overwrite it silently. The conflicting file is left untouched and
the byte-exact original remains available at the backup path. Resolve that
conflict manually before running the proof again.

This tool intentionally edits the real workspace for a short time. Use it only
in a local workspace with exclusive access; do not run it while a web server or
another process must observe the same source tree. The proof lock excludes other
`kaly-tests --mutate` invocations, not unrelated tools.

## JSON report

`--json=FILE` in mutation mode writes a machine-readable mutation report, not
an ordinary run report:

```sh
vendor/bin/kaly-tests \
    --mutate=src/Price.php:42 \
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
