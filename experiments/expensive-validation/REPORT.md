# Expensive validation evidence research spike

Date: 2026-12-05  
Status: experimental research only; no production behavior changed

## Executive conclusion

The measurements do **not** justify unconditional removal of durable validation evidence yet. They do justify rejecting the current case-level portable evidence design as the center of the runner: it is too fine-grained for realistic application validation, excludes most resource-dependent workloads and treats environmental compatibility as a stricter attestation problem than everyday development requires.

The revised direction worth testing is a **development-only evidence model**:

- targeted execution and conservative impact selection first;
- coarse input boundaries instead of exhaustive per-case class declarations;
- explicit project-defined compatibility policy and validation epoch;
- controlled application-owned resource contracts rather than automatic resource exclusion;
- small local persistent validation records with original execution provenance;
- complete fresh reference validation as the independent safety net.

This evidence must remain an optimization for everyday development. It is not release certification and must never be presented as equivalent to a complete fresh reference run.

The economics are workload-dependent. In the deterministic corpus, verification cost about 49.0 ms against 765.2 ms of prepared validation, so compatible no-change evidence could be useful. In the PostgreSQL workload, preparation reuse captured the dominant cost: fresh preparation was 779.8 ms while cloning a protected reference cost 36.3 ms. Compatible verdict evidence could add only about 90.2 ms beyond cloning in that particular workload. That does **not** prove verdict reuse is generally unhelpful; it proves that preparation-heavy database scenarios must keep preparation reuse and verdict reuse separate.

Recommendation: **redesign around the simplified project-level model and evaluate it on a real expensive application workload**. Retain the current mechanism only as experimental input to that redesign, not as a production-proven contract. If the simplified model still provides no practical saving on real application validation, remove or extract it.

## Method and reproducibility

The experimental harness is independent of the production runner:

```sh
php experiments/expensive-validation/run.php compatibility
php experiments/expensive-validation/run.php corpus --repeat=3
php experiments/expensive-validation/run.php postgres --repeat=3
php experiments/expensive-validation/run.php all --repeat=3
```

Raw reference measurements are in [`measurements.json`](measurements.json). Numbers below are medians in milliseconds unless stated otherwise. The machine was this session's Linux VM with PHP 8.4.15. PostgreSQL measurements used a disposable `postgres:16-alpine` Docker container, image `postgres@sha256:f2f98726820d0342055351c6e9d36e705f5bfffb3dd53ff556325114b08afb6d`, published on a loopback host port and reached through `pdo_pgsql`.

No sleeps or artificial delay loops were used. Every shadow scenario still executed fresh validation; accepted experimental evidence never skipped the validation being audited.

## 1. Why the current implementation is the wrong center

The production implementation currently fingerprints the test file, explicit classes passed to `reusable()`, exact `dependsOnFiles()` entries, bootstrap/resource files, Composer metadata, engine source, runtime/environment details, scalar/array datasets, execution mode and optional environment identity. It writes compact per-case records with assertion counts and producer provenance.

Useful ideas worth preserving conceptually:

- separate provenance from the trust decision;
- missing, corrupt, incompatible or uncertain inputs are misses;
- previous failures and incomplete runs are never reusable successes;
- a commit is provenance, not necessarily an input;
- characterization and measurement are not verdicts.

The mismatch is structural:

- `reusable()` and exact file/class declarations place fragile bookkeeping on every test author;
- injected resources are automatically ineligible, excluding expensive integration compositions where repeated work matters most;
- parallel homogeneous-environment attestation, Git Notes transport and matrix publication are large operational mechanisms for a development optimization;
- exact-file-only boundaries do not fit migrations, template trees, translation directories, generated fixture inputs and application configuration;
- strict environmental equivalence is stronger than the compatibility guarantee many projects need for everyday development.

The planner's resource graph is useful for acquisition order and scope validation, but it is not a validation-input recipe. Migrations, fixture generation, seeds, service versions, fixed clocks and application configuration remain opaque inside factory closures. A recipe stamp also cannot prove that mutable external state is unchanged; the negative control below demonstrates that directly.

## 2. Workload A — deterministic corpus

### Shape and boundary

The corpus workload generated 1,200 deterministic files (about 4.3 MB), each containing 180 structured rows: 216,000 rows in total. Validation parsed every row, normalized numeric values through real arithmetic mixing rounds, verified shape invariants and calculated stable per-element output digests plus an aggregate characterization digest. This is generated rather than an existing application corpus; that remains a limitation. It is still real CPU and file IO work, with stable element identities and meaningful output characterization.

The evidence boundary was recursive corpus content, validator identity/version, row count, mixing rounds and PHP runtime. No per-class dependency list was required.

### Measurements

| Measurement | Median ms | Min | Max |
| --- | ---: | ---: | ---: |
| Entirely fresh preparation + validation | 1,015.3 | 830.9 | 1,107.6 |
| Validation with prepared corpus reused | 765.2 | 646.5 | 778.6 |
| Evidence production overhead | 40.9 | 34.7 | 52.2 |
| Evidence lookup/verification | 49.0 | 34.1 | 56.6 |

Derived economics:

- Hypothetical no-change evidence saving versus prepared validation: **716.2 ms**.
- Hypothetical no-change evidence saving versus entirely fresh execution: **966.3 ms**.
- Evidence production cost: **5.3%** of prepared validation.
- Verification cost: **6.4%** of prepared validation.
- One changed independent element was discovered in **38.4 ms** and validated in **5.6 ms**, for **44.0 ms end-to-end**.
- End-to-end partial execution therefore saved **721.2 ms** versus validating the whole corpus.
- A 5% partial audit (60 elements) cost **38.3 ms** and matched prior characterization in the unchanged baseline.

The partial measurement now separates discovery from validation. It shows why evidence should not compete with impact selection for independent changed units: selection already captures most of the saving. Evidence is mainly interesting when the complete boundary is unchanged or when a change is known to be outside the boundary.

### Shadow verification

| Scenario | Hypothetical decision | Fresh execution result | Assessment |
| --- | --- | --- | --- |
| Unrelated file outside boundary | accept | passed, same characterization | correct reuse candidate |
| Relevant row removed | miss | failed, different characterization | correct conservative miss |
| New valid corpus element | miss | passed, different characterization | correct conservative miss |
| Validator recipe/rounds changed | miss | passed verdict, different characterization | correct conservative miss |
| Runtime identity changed | miss | passed, same characterization | correct conservative miss |

The new-element case is semantically important: fresh validation passes because the added element is valid, but prior evidence is not evidence about the enlarged input set. Rejecting it is correct even though the verdict is green.

## 3. Workload B — PostgreSQL integration

### Shape and boundary

The PostgreSQL workload used real migrations, deterministic fixtures and SQL validation: 240 authors, 24,000 documents, schema/index creation, deterministic generated rows, join cardinality checks, aggregate invariants and a normalized cohort/output digest.

The preparation recipe included migration contents, fixture SQL, generator identity/version/parameters/seed, PostgreSQL image digest and isolation mode. The artifact model was deliberately stricter than mutable shared state:

1. prepare a reference database;
2. disallow connections to it (`datallowconn=false`);
3. create a disposable clone with `CREATE DATABASE ... TEMPLATE ...` for validation;
4. drop the clone.

This separates recipe identity, prepared artifact identity, mutable scenario state and execution conditions.

### Measurements

| Measurement | Median ms | Min | Max |
| --- | ---: | ---: | ---: |
| Entirely fresh preparation + validation | 845.7 | 842.9 | 978.7 |
| Fresh database preparation | 779.8 | 777.9 | 912.1 |
| Fresh validation | 65.9 | 65.1 | 66.7 |
| Reference database preparation, once | 793.3 | — | — |
| Clone preparation | 36.3 | 35.7 | 94.7 |
| Validation on clone | 90.4 | 87.5 | 96.2 |
| Artifact protection verification | 0.15 | 0.14 | 1.19 |
| Final evidence-record serialization overhead | 0.013 | — | — |
| Incremental evidence verification after warm connection | 0.14 | 0.14 | 0.20 |

Derived economics:

- Preparation represented **92.2%** of fresh full time.
- Clone preparation saved **743.6 ms** versus fresh preparation.
- Clone plus fresh validation saved **719.1 ms** versus entirely fresh execution.
- Compatible verdict evidence could add **90.2 ms** beyond cloning in this workload.
- Incremental verdict verification was about **0.16%** of clone validation in this local PDO setup.

These clone savings are steady-state savings: they assume that the protected reference database already exists. Preparing that reference once cost 793.3 ms, so a short-lived or single-use composition has no preparation saving until the reference cost is amortized. The result must not be generalized to every database workload. Conversely, this preparation-heavy shape must not be used to conclude that expensive verdict reuse is generally useless; workloads dominated by post-preparation validation can have different economics.

### Shadow verification and negative controls

| Scenario | Hypothetical decision | Fresh execution result | Assessment |
| --- | --- | --- | --- |
| Unchanged recipe/artifact/validator | accept | passed, same verdict and characterization | correct reuse candidate |
| Fixture recipe changed | miss | passed on original fixture | correct conservative miss |
| Migration recipe changed | miss | passed on original migration | correct conservative miss |
| Validation recipe tightened | miss | failed under new expectation | correct conservative miss |
| PostgreSQL image identity changed | miss | passed locally | correct conservative miss |
| Mutable shared database tampered | recipe-only accept; artifact protection reject | failed, different characterization | false reuse exposed |

Accepted reuse is now judged against both the fresh verdict and fresh characterization, not merely against whether acceptance was expected. The mutable-state control builds its control record for the same mutable database before tampering. After one row is deleted, recipe-only acceptance would expose false reuse; checking protection of the same artifact rejects it because the mutable database is not protected.

## 4. Project compatibility experiment

A small logic-only experiment exercised the revised decision contract without simulating expensive execution or claiming cross-platform behavioral evidence. It used a local JSON validation store, a validation key for coarse inputs, original execution provenance, an explicit compatibility policy and a project epoch.

The policy accepted PHP 8.4 on Linux/macOS/WSL/Docker with a PostgreSQL 16.x service contract. All nine decisions were correct:

| Scenario | Expected | Observed |
| --- | --- | --- |
| Same project environment | accept | accept |
| Project-approved alternate platform | accept | accept |
| Unlisted platform | reject | reject |
| PHP runtime upgrade | reject | reject |
| Service contract mismatch | reject | reject |
| Epoch change | reject | reject |
| Input change | reject | reject |
| Previous failure | reject | reject |
| Incomplete run | reject | reject |

Twenty atomic local-store writes cost 3.64 ms in total and twenty lookups cost 0.51 ms. These numbers only show that local record persistence is not inherently expensive; they are not evidence about validation savings and do not justify a distributed cache.

Important boundary: the experiment does not prove macOS, WSL, Linux and Docker behavior equivalent. It proves only that a project can represent such a compatibility decision explicitly, record the observed environment as provenance, and invalidate records when the policy or epoch changes.

## 5. Application-level web validation limitation

No appropriate consuming application checkout was available in this workspace. The repository's HTTP example verifies a hand-constructed PSR-7 response; it does not boot a real application, route a request, render templates, load translations or touch application database state. Using it as the web benchmark would have been an artificial favorable benchmark, so no application-level timing is reported.

That missing workload is decisive for the next phase. The simplified model must be evaluated against real expensive targets: regression/evaluation corpora, expensive algorithms, database-intensive scenarios, application-level web cases and resource-dependent compositions. It should not be optimized for inexpensive unit tests merely because their inputs are easy to fingerprint.

## 6. Revised architecture proposal

### Two validation policies

**Development validation** may use targeted execution, conservative impact selection and compatible previous successful records. Its purpose is fast feedback and reduced redundant work. Reused results must be labelled as reused and keep original provenance.

**Reference validation** is complete fresh execution with no verdict reuse. It remains required for periodic audits, integration checks, release gates and required application compositions. A green development run is never a substitute for reference validation.

### Validation identity and compatibility

A record should be addressed by compatible validation inputs, not by machine identity:

- validation algorithm and version;
- coarse input boundary digest;
- application configuration identity;
- resource recipe and service contract;
- project validation epoch where appropriate.

Observed environment is provenance: platform, PHP runtime, service versions and producer identity are recorded for audit. The compatibility policy decides whether the current environment may use a record. Projects may accept Linux, macOS, WSL and Docker as equivalent for a defined composition, or may choose stricter rules for platform-dependent behavior. No universal environment equivalence should be hardcoded.

A validation epoch is a broad project-controlled invalidation mechanism. PHP upgrades, major service upgrades or fundamental composition changes can move the epoch and require fresh validation. It does not replace ordinary source/input invalidation.

### Resource eligibility

Injected resources should not automatically make validation ineligible. They may participate when the application owns an explicit resource contract describing the preparation recipe, service contract, protection/isolation boundary and known mutable assumptions.

Uncontrolled dependencies, missing inputs, unknown state, prior failures and incomplete runs remain misses. Preparation reuse stays separate from verdict reuse: a cloned prepared database can reduce setup cost even when validation still executes fresh.

### Dependency boundaries

Prefer conservative coarse boundaries:

- files and directories;
- modules;
- corpora;
- resource recipes;
- application configuration.

Historical measured dependencies may inform these boundaries, but a new coverage engine is not required. Broad invalidation is preferable to fragile incomplete fine-grained bookkeeping.

### Storage and reporting

Use a small local persistent validation store addressed by compatible validation inputs. Keep original execution provenance and characterization. Do not introduce a remote cache service or distributed attestation infrastructure. Ordinary fresh execution should not pay unnecessary evidence overhead. Reused validations must be explicitly distinguishable from fresh executions, and historical assertions/timings must never be reported as newly executed assertions or measurements.

## 7. Architecture comparison

| Option | Correctness posture | Practical value | Cost/complexity | Assessment |
| --- | --- | --- | --- | --- |
| Retain current mechanism unchanged | Conservative for narrow pure cases, but misaligned with resource-heavy targets | Limited by eligibility and author bookkeeping | High public API, worker attestation and transport complexity | Do not expand unchanged |
| Simplify around project compatibility and coarse boundaries | Explicit assumptions, conservative misses, reference-run safety net | Potentially useful for expensive no-change application validation | Moderate; policy/epoch/store/resource contracts must stay small | **Recommended next experiment** |
| Extract evidence outside the runner while keeping records experimental | Keeps runner boundary small | Allows iteration without public runner commitment | External integration still needed | Reasonable implementation path |
| Remove evidence entirely | Simplest and safest | Loses possible no-change savings and characterization workflow | Lowest complexity | Fallback if simplified model fails on real workloads |

## 8. Recommended next step

1. Keep production behavior unchanged in this spike.
2. Prototype the simplified development-validation model outside the public runner API.
3. Evaluate it on a real expensive application workload, not a synthetic delayed benchmark.
4. Measure separately: preparation reuse, selection, discovery cost, verdict reuse and end-to-end developer time.
5. Keep periodic full fresh validation independent of evidence.
6. Remove or extract the mechanism if the real workload does not show practical value after those separations.

The current evidence points to a narrow but plausible use case: compatible no-change validation of expensive application scopes. It does not justify a comprehensive attestation platform, a public resource-attestation API, distributed validation infrastructure or reuse as a release gate.
