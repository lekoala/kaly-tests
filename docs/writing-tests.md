# Writing tests

A regression test protects a behavior that matters. Prefer testing an observable result through a real component rather than asserting private implementation details or arbitrary call sequences.

## Definitions, not registration side effects

A definition file returns a deterministic collection of test definitions. Top-level code should only declare definitions and their data. It must not create a database, contact a service, run fixtures, emit output, or execute a scenario. The runner loads files as PHP; this is a contract, not an enforceable security boundary. Test identity depends on the file path and declared names (and dataset identity where relevant); rename carefully.

## Arguments and datasets

Test closure parameters declare resource dependencies. Explicit dataset values are validated before resource acquisition. Use named dataset arguments when mixing data and resources; keep the shape consistent across cases. Do not depend on arbitrary implicit autowiring, a container passed into the test, or an order-sensitive setup hook.

## Behavior and boundaries

Use real application services where practical. Prefer a null implementation for an irrelevant external effect and a recording implementation if the effect itself is under test. Use small typed fakes for external HTTP or LLM calls; do not replace the domain logic you intend to verify. Keep test data explicit and local to the scenario. Do not rely on demo or global seeders.

## Assertions

Assert the smallest set of meaningful invariants. A test without meaningful verification should not silently be reported as a normal success; document the actual risky-test behavior. Do not use native PHP `assert()` as a runner invariant or as a substitute for a test assertion that must work with assertions disabled.

**Port verification:** document the actual assertion methods, dataset syntax, skip behavior, risky tests, filtering and errors after importing the implementation. Include only tested examples. See [public API](public-api.md).
