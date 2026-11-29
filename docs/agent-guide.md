# Using Kaly Tests as a coding agent

The goal is economical, trustworthy validation, not maximal test or assertion counts.

## Compose

Use the real components that implement the behavior. Replace only boundaries that are irrelevant, unsafe or unavailable. Choose a null implementation for an irrelevant effect; use a recording implementation when that effect is part of the guarantee. Do not couple assertions to private method names.

## Isolate

Ask for the smallest resource composition that verifies the behavior. Reuse existing resource factories and prefer explicit scenario data to application-wide seeders. Use the appropriate isolation strategy; never share mutable Test state merely to make the suite faster.

## Select

Use `--changed --plan` to understand the candidate selection and resource requirements. Use `--changed` during the edit loop. If a relevant test is absent, inspect the conventions, fix a missing mapping/dependency or run a wider selection. Do not infer safety from zero selected tests. Run the complete suite before integration and report what actually ran.

## Explore

Use `Runtime::invoke()` for temporary probes and inspection. Keep verification ephemeral when it has no lasting regression value. If the probe reveals an important recurring invariant, add or extend the smallest regression test that protects it.

## Suggested application AGENTS.md fragment

Copy and adapt the following policy to the consuming repository (not the library's own development instructions):

```markdown
## Testing policy

- Before adding a test, identify the regression it prevents and check whether
  an existing test already protects that behavior.
- Protect observable behavior, not private implementation details.
- Prefer real components, null objects and typed fakes at external boundaries.
- Request the smallest resource composition and keep scenario data explicit.
- Reuse resource definitions; do not duplicate setup and cleanup.
- Use `kaly-tests --changed --plan` to inspect selection and `--changed` during
  local iteration. Run the full suite before integration.
- Use `Runtime::invoke()` for temporary probes when a permanent regression
  test is unnecessary.
- Report commands, failures, skipped tests, and any validation not performed.
- Do not treat test count or assertion count as a quality target.
```

Adapt the commands to the application's actual Composer setup and test policies. The consuming repository owns module mappings, integration safety, and any stricter requirements for critical behavior.
