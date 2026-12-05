# Minimal development evidence prototype

This directory is experimental and deliberately separate from the production runner. It does not add a public API, does not use Git Notes and never turns a reused record into a fresh execution record.

The prototype explores a small project-development workflow:

- validation scopes are test files, not per-case annotated evidence units;
- the consuming project's existing `tests/selection.php` supplies the impact boundary;
- a project compatibility contract declares the target PHP minor version, relevant service contracts and policy version;
- an epoch or policy change invalidates all records;
- the local store is one JSON file under `.kaly-tests/`;
- observed environment details are provenance, while the project policy decides compatibility;
- failed or interrupted validation invalidates affected records instead of preserving stale successes.

## Running against an application

The replay requires a checkout of `lekoala/kaly-demo-app` with dependencies installed and its PostgreSQL service running:

```sh
cd /path/to/kaly-demo-app
docker compose up -d postgres
composer install
```

Then, from this repository:

```sh
php experiments/development-evidence/run.php \
  --project=/path/to/kaly-demo-app
```

Useful options:

```sh
--force                  # ignore reusable records for this run
--epoch=NAME             # use a different validation epoch
--timeout=SECONDS        # experimental interruption probe
--output=FILE            # write the machine-readable result
```

A project may declare its compatibility contract in `tests/development-evidence.php`:

```php
<?php

declare(strict_types=1);

return [
    'php' => '8.4',
    'serviceContracts' => ['postgresql' => '18'],
    'policyVersion' => 1,
];
```

The prototype deliberately does not require identical operating systems, architectures, Docker image digests, extension patch versions or vendor contents. Missing or incompatible required service observations are safe misses.

## Representative replay

The scripted lifecycle replay copies a real application checkout and executes the required workflow:

```sh
python3 experiments/development-evidence/replay.py \
  --project=/path/to/kaly-demo-app \
  --output=.temp/development-evidence-replay-results.json
```

It covers fresh production, no-change reuse, unrelated-change reuse, relevant-change partial execution, forced fresh execution, epoch invalidation, subsequent failure invalidation, interrupted execution invalidation and recovery. Raw results from the reference run are in [`measurements.json`](measurements.json). The analysis is in [`REPORT.md`](REPORT.md).
