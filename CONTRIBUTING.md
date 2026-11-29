# Contributing

The product is intentionally small. Start with [AGENTS.md](AGENTS.md) and [design.md](docs/design.md). For a change, describe the actual problem and its expected contract before proposing a new API.

After the port, use Composer to install development dependencies. Run `composer test`, `composer test:no-assertions`, and the Mago commands documented by the maintainer. The tests must be independent of application-specific services unless an integration test explicitly requests them. Use a disposable database for database examples.

Keep changes narrowly scoped: separate behavior changes from formatting, file moves and documentation. Add a regression test for a demonstrated defect rather than duplicating every implementation branch. Include reproducible steps, skipped checks and compatibility impact in the review. Public changes require documentation and a changelog entry.

The release process is described in [docs/release-process.md](docs/release-process.md). No automatic publication workflow is provided.
