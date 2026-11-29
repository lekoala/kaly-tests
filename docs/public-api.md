# Public API and compatibility

The initial release is experimental. Keep the public surface deliberately small. This inventory is based on the final spike report and must be reconciled with the actual imported namespace and signatures.

| Public contract | Purpose |
| --- | --- |
| `test()` / `TestDefinition` | Declare a named test and its supported options |
| `expect()` / `Expectation` | Explicit assertions |
| `ResourceDefinitions` / `Scope` | Resource composition and lifetime |
| `Runtime` | Compose and invoke a callback outside the runner |
| `SelectionConfig` | Workspace selection policy |
| Documented exceptions | Only failures callers can meaningfully handle |
| Documented CLI and config format | Stable entry points for users and scripts |

The planner, discovery, argument resolution details, resource container, execution internals, selectors, Git changes, failure history storage, reporters, export internals and CLI implementation are internal. Mark implementation classes `@internal` even when PHP visibility must be public. Do not expose them solely for tests.

## Compatibility

PHP 8.3 is the proposed minimum. The initial Kaly DI constraint preserves 0.4 and 0.6 because the existing Kaly application still needs 0.4. Verify behavior in both series, not merely callable signatures. No broad claim of support for other series is made.

Use only documented contracts. During 0.x, breaking changes are possible; record them explicitly in the changelog and keep migration guidance proportional. Do not freeze unproven implementation details. Do not claim 1.0-style stability before it is agreed.

**Port verification:** list exact FQCNs, signatures, supported named arguments, exception types, CLI options/exit codes and JSON compatibility status. Review every externally reachable class and helper. Remove this marker when the inventory matches source and examples.
