# Examples

Port small runnable examples that teach one concept each. Use public API only, ordinary PHP composition and verified imports. No application secrets or copied private fixtures.

- `basic/`: a pure test and a dataset.
- `resources/`: shared Worker preparation and per-Test isolation.
- `postgres/`: disposable database, rollback and real commit/reset, explicitly opt-in.
- `exploration/`: Runtime outside the runner, including cleanup.

Every example must have a short explanation and an exact, tested command. Examples are not a second implementation of the engine.
