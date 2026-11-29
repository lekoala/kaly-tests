# Exploration

Not every useful verification belongs in the permanent regression suite. An agent or developer may want to execute a real service, inspect a rendered template, inspect an LLM prompt or reproduce a failure with controlled data.

`Runtime::invoke()` is the entry point for using the same resource composition outside test execution. The callback declares the resources it needs. A standalone invocation owns its worker lifetime and must release resources even if the callback throws. It is not a sandbox; choose explicit safe boundaries and disposable state.

Use a probe when investigating a behavior, comparing outputs or understanding a refactoring. Promote it to a regression test if it protects a recurring, important invariant. A successful probe is evidence about that input and environment, not proof about all behavior.

**Port verification:** add an executable example using the exact Runtime constructor and invocation API. It should reuse the same resource definitions as a test, show a useful observed output, and verify cleanup on both success and exception. Do not introduce a separate exploration CLI for 0.1.
