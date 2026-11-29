# Workspace selection

The default safety net is the full suite. For local iteration, `--changed` uses Git and project conventions to select candidate test files before loading definitions or acquiring resources. The unit of selection is the test file, not individual closure calls.

The intended workflow is:

```sh
vendor/bin/kaly-tests --changed --plan
vendor/bin/kaly-tests --changed
vendor/bin/kaly-tests --changed=origin/main --plan
```

`--plan` explains the selection and resource plan without executing tests or acquiring resources. It still loads selected definitions, so their purity contract matters. Verify the precise comparison semantics of the optional ref against the ported Git implementation.

## Conventions

Use source-to-test directory mappings, module dependencies and explicit invalidation rules. A change to a dependency module must select its consumers transitively even if a directory mapping matches first. Shared resources, bindings, unknown relevant inputs, deleted/renamed files and unmatched mappings must not silently produce an empty selection. Rules that deliberately ignore documentation must be narrow and documented.

Record the reasoning behind selections. Do not infer independence from an unresolved call graph. External tools such as CallGraph may help audit module configuration, but are not runtime dependencies.

## Failure history

Previously failed tests should remain candidates until they succeed or their identity is confirmed gone. A skipped, excluded or interrupted test is not evidence of success. A plan must not mutate failure history. Document branch and concurrent invocation limitations rather than claiming support the implementation does not provide.

## Limits

Selection is only as good as the declared conventions and fallback rules. Dynamic calls, DI bindings, templates, events and shared fixtures are not generally captured by a PHP call graph. Always run the full suite before integration; do not gate release correctness solely on a selected green run.

**Port verification:** document actual `SelectionConfig` construction, default paths, mapping/module examples, `invalidateOn`, failure-history location, no-Git behavior, exact `--changed=REF` semantics and interaction with filters. Verify them in temporary repositories. Explain the difference between no changes, ignored changes, invalid configuration and zero discovered tests.
