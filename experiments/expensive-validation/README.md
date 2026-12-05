# Expensive validation evidence research spike

This directory is experimental and deliberately separate from the production engine. It does not add a public API and never skips a real validation because a shadow proof was accepted.

Run everything from the repository root:

```sh
php experiments/expensive-validation/run.php compatibility
php experiments/expensive-validation/run.php corpus --repeat=3
php experiments/expensive-validation/run.php postgres --repeat=3
php experiments/expensive-validation/run.php all --repeat=3
```

Add `--quick` for a smaller smoke run. The PostgreSQL workload requires Docker, the `pdo_pgsql` PHP driver and pulls/uses `postgres:16-alpine`. It starts a disposable container on a published loopback port, prepares disposable databases and removes the container and its anonymous volume when finished.

Raw measurements from the reference run are in [`measurements.json`](measurements.json). The research conclusions are in [`REPORT.md`](REPORT.md).
