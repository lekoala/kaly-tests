# Experimental incremental validation

Incremental validation is an opt-in development-workflow experiment. It is not
release certification, a distributed cache, a proof transport or a replacement
for complete fresh validation.

The default invocation remains unchanged: without `--incremental`, every
selected test executes freshly. Periodic unrestricted fresh runs remain the
independent integration safety net.

## Invocation

```sh
vendor/bin/kaly-tests --incremental
vendor/bin/kaly-tests --incremental --workers=4
```

The state is local JSON. The default path is `.kaly-tests/incremental.json`.
It is execution state, not a report to commit or transport. Missing or corrupt
state is a safe miss and falls back to fresh execution.

Incremental validation uses test files as the validation scope. It reuses the
normal inventory, planner, resource composition, sequential or parallel runner,
failure history and reporters. `--incremental` cannot be combined with
`--changed`, `--plan`, `--filter` or targeted execution: those modes answer a
different question.

## What is remembered

After a complete successful run, the runner records each completely passed test
file together with its case identities, assertion counts, durations, original
run id and observed environment provenance. A reused case is reported explicitly
as reused. Its historical assertions and duration are provenance; they are not
counted as fresh execution assertions or time.

Skipped, failed, missing, incomplete or filtered-out cases do not publish a
complete file record. A file is reusable only when the entire file scope was
validated successfully in the applicable composition.

## What causes revalidation

The runner snapshots project files, pruning hidden directories (including
`.git`, `.kaly-tests` and nested worktree metadata) plus `vendor` and
`node_modules` before descending into them. Hidden files themselves remain
inputs when they live outside those directories. On the next incremental invocation it compares the workspace
with the last validated snapshot and feeds the changed paths to the ordinary
`ChangedSelector`. Existing selection maps, module dependencies and invalidation
paths therefore define the impact boundary; there is no separate evidence
dependency mapping.

Affected files execute freshly. Independent files with complete records may be
reused only when their recorded case identities exactly match the currently
planned cases. Unknown or ambiguous changes widen selection through the same
selection rules used by `--changed`. Previous failures from the ordinary failure
history select their file for fresh execution even when no source changed; an
incomplete-run marker widens incremental validation to the full resolved scope.

Before execution, every affected file's previous record is invalidated in the
local store. A killed supervisor therefore cannot leave that attempted scope
incorrectly reusable. State updates are serialized with a local lock. After
execution the workspace snapshot is checked again; if inputs changed during the
run, no new success is published.

## Compatibility contract

A project may define `tests/incremental.php`:

```php
<?php

declare(strict_types=1);

return [
    'php' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
    'epoch' => 'development-epoch-1',
    'services' => [
        'postgresql' => '18',
    ],
    'serviceProbes' => [
        'postgresql' => static fn (): ?string => getenv('POSTGRESQL_MAJOR') ?: null,
    ],
];
```

- `php` defaults to the current major/minor version.
- `epoch` is an explicit global invalidation value. Change it after a runtime,
  dependency or project-policy change that makes prior development validation
  unreasonable to reuse.
- `services` is the small project-level service contract. A probe or the
  `KALY_TEST_SERVICE_<NAME>` environment variable must observe the same value;
  otherwise the environment is a safe miss and the run executes freshly without
  publishing reuse state.
- `serviceProbes` is configuration for the local development contract, not a
  public resource-attestation API.

The resolved bootstrap, selection configuration, resource file, test inventory
restriction and resource-tag composition are part of the compatibility key.
Changing the invocation composition therefore does not reuse records from
another composition.

## Limits

Incremental validation does not prove purity, exact environmental equivalence
or service correctness. It deliberately relies on project-owned composition
assumptions, including injected resources. It does not fingerprint every vendor
file, resource instance, operating system, architecture, extension patch version
or container image.

Generated project artifacts outside the excluded directories are still workspace
inputs. Projects whose tests write cache or log files into the source tree may
see conservative revalidation or input-mutation protection; keep those artifacts
under `.kaly-tests`, `vendor`, `node_modules` or outside the project root.

Fresh validation remains required before integration and whenever the impact
boundary, compatibility contract or workspace stability is uncertain.
