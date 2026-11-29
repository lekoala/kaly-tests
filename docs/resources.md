# Resources and isolation

Resources express what a test needs. A resource definition is application-owned PHP composition. The engine plans dependencies before acquiring them, lazily creates the requested resources and releases them according to their scope.

| Scope | Lifetime | Typical use |
| --- | --- | --- |
| Test (default) | One test case, including one dataset case | Transaction, test clock, recorder, mutable application container |
| Worker | One execution worker | Prepared database schema, expensive immutable preparation |

A Test resource may depend on a Worker resource; a Worker resource may not depend on a Test resource. Worker-scoped does not mean immutable or automatically safe: the resource author owns state isolation. The current runner is sequential; worker scope does not imply parallel execution.

## Two kinds of database tests

Keep database policy outside the engine. Prepare the database once within a worker, then compose one of two Test resources:

- `TransactionalDatabase`: open a transaction for a scenario and roll it back during cleanup.
- `CommittedDatabase`: reset disposable state, allow genuine commits and reset again at cleanup.

These are illustrative application resource names, not built-in types. A test may choose its isolation requirements through its signature. A real commit test should verify visibility through a separate connection where that is the behavior under test. An outer rollback is not suitable for scenarios that require a real commit.

PostgreSQL sequences, session state, other connections and some DDL are not generally reset by an ordinary rollback. A provider must explicitly define its guarantees. Reset operations must be limited to a dedicated disposable test database or schema; never run destructive cleanup against an arbitrary DSN.

## Failure semantics

Cleanup runs after success, assertion failure, exception and partial acquisition. An explicit Test cleanup failure invalidates Worker resources; later worker-dependent cases fail instead of reusing a potentially compromised environment. Independent cases may still run. Worker cleanup errors must be visible and cause a failing run. A resource whose cleanup silently corrupts state is a provider defect; the engine cannot infer the integrity of arbitrary resources.

**Port verification:** describe the exact `ResourceDefinitions::factory()` and cleanup API, ordering and error reporting. Demonstrate both scopes in a runnable example and port the verified PostgreSQL example. Do not introduce a generic provider interface just to document one.
