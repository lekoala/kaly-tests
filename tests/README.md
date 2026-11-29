# Contract tests

Port the existing independent PHP contract harness here. Keep it independent of the runner it validates, with an entry point `tests/run.php` (or update Composer and CI consistently if the imported harness uses another entry point). Do not add placeholder success cases to make CI green.

Preserve contracts for definition discovery, argument validation and datasets, scope dependency rules, lazy acquisition, cleanup and invalidation, Runtime, Git selection, mapped module propagation, fallback and failure history. Use disposable repositories and resources. Validate with `zend.assertions=-1`. Separate external PostgreSQL integration from the default fast suite and document the explicit opt-in command once imported.
