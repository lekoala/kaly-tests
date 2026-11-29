# Getting started

Kaly Tests is a PHP library with a Composer binary, not a framework bootstrap. A test file returns definitions; dependencies are declared explicitly rather than prepared globally.

## Installation

After publication, the intended installation is `composer require --dev lekoala/kaly-test`. During the import, use a local Composer path repository and follow [the porting brief](../PORTING.md) instead. No global binary or duplicate Composer autoloader should be required.

Use PHP 8.3 or later. Git is required for changed-file selection, not for running the full suite. Resource-specific requirements belong to the consuming application.

## First project

1. Create a `tests/` directory and a definition file (the intended naming convention is `*.test.php`).
2. Return a test definition using `test()` and assert a meaningful result using `expect()`.
3. Execute the suite through `vendor/bin/kaly-tests`.
4. Introduce resource definitions only when a test needs a dependency beyond its local data.
5. Define selection conventions once a project has source-to-test relationships that need explicit mapping.

**Port verification:** fill in exact imports, file naming and discovery defaults, resource/config file names, invocation examples and exit codes from the actual engine. Add a complete runnable first-test example to `examples/basic/`. Verify it from a clean Composer consumer; do not invent undocumented flags.

Continue with [writing tests](writing-tests.md), [resources](resources.md) and [workspace selection](selection.md).
