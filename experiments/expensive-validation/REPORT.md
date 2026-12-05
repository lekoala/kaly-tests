# Expensive validation evidence research spike

Date: 2026-12-05  
Status: experimental research only; no production behavior changed

## Executive conclusion

The spike supports a negative answer for the current case-level portable evidence design as the center of Kaly Tests.

The largest measured saving came from reusing a prepared PostgreSQL artifact, not from reusing a verdict. In the PostgreSQL workload, median fresh preparation was 994.8 ms while cloning the protected reference database cost 48.0 ms. Preparation reuse saved 946.7 ms before any evidence mechanism. Fresh validation on the clone cost 92.0 ms; skipping that validation through compatible evidence could add only about 91.9 ms of hypothetical saving. Evidence therefore addressed the smaller part of this workload while introducing the harder correctness problem.

The deterministic corpus showed that content-addressed evidence can be cheap relative to a sufficiently expensive validation: median validation was 813.0 ms and median evidence verification was 34.7 ms. However, when only one independent corpus element changed, validating that element cost 5.4 ms. Ordinary impact-based execution captures most of that saving without claiming a reusable verdict. Evidence is mainly useful for no-change or inequivalent-change situations that selection cannot classify, not as a substitute for impact selection.

Recommendation: **extract/remove the current portable evidence feature from the production runner and keep validation records outside the runner as an experiment**. If evidence is redesigned later, start from coarse content-addressed validation boundaries and explicitly controlled resource artifacts, not from per-case class declarations. Invest first in prepared-resource reuse, resource recipes, selection and parallel execution.

This is closest to architecture option **D**, with the useful part of option **B** kept outside the runner. It is not a recommendation to build option C inside the current public API.

## Method and reproducibility

The experimental harness is contained in this directory and is independent of the production runner:

```sh
php experiments/expensive-validation/run.php corpus --repeat=3
php experiments/expensive-validation/run.php postgres --repeat=3
php experiments/expensive-validation/run.php all --repeat=3
```

Raw reference measurements are in [`measurements.json`](measurements.json). Numbers below are medians in milliseconds unless stated otherwise. The machine was this session's Linux VM with PHP 8.4.15. PostgreSQL measurements used a disposable `postgres:16-alpine` Docker container, image `postgres@sha256:f2f98726820d0342055351c6e9d36e705f5bfffb3dd53ff556325114b08afb6d`, through PDO over the container network.

No sleeps or artificial delay loops were used. Every shadow scenario still executed fresh validation; accepted experimental evidence never skipped the validation being audited.

## 1. Current implementation inspection

### What the current evidence model does

The production implementation currently fingerprints:

- the test file;
- explicit classes passed to `reusable()`, resolved through Composer without autoloading;
- exact files passed to `dependsOnFiles()`;
- bootstrap/resources files and Composer metadata when present;
- engine source and PHP/platform/extension/ini conditions;
- scalar/array dataset identity;
- execution mode;
- an optional explicit environment identity.

It then writes compact per-case records with assertion counts and original producer/commit provenance. Verification is conservative: missing, corrupt, untrusted, incompatible or unstable evidence causes fresh execution. Previous failures execute again, and incomplete-run protection remains independent of evidence.

### Useful ideas worth preserving conceptually

- Separate provenance from the manifest publisher.
- Treat producer trust as record-level metadata rather than trusting a copied manifest blindly.
- Do not include the Git commit in the input fingerprint; equivalent inputs should survive unrelated commits.
- Treat missing or uncertain inputs as misses, never as reusable success.
- Keep previous failures and incomplete runs outside evidence success semantics.
- Record characterization/provenance separately from fresh execution duration.

### Complexity that does not fit expensive workloads

- `reusable()` plus exact class/file declarations put the dependency-boundary maintenance burden on every test author.
- Injected resources are ineligible. That is correct for the current proof boundary, but excludes the integration scenarios where avoiding repeated work is most valuable.
- Parallel correctness requires homogeneous worker environment measurement, startup input rechecks, dataset reconstruction comparison and mutable-ini drift checks. These are sensible controls, but they are a large amount of runner complexity for a feature whose main target is cheap deterministic validation.
- Git Notes transport, matrix aggregation and publication policy are operational infrastructure rather than execution-engine behavior.
- Execution-mode-specific evidence prevents accidental sequential/parallel equivalence claims, but further reduces reuse opportunities.
- Exact-file-only dependencies do not match application inputs such as template directories, translation directories, migrations, fixture generators and configuration trees.

### Resource planning boundary

The planner does compute a useful resource graph before acquisition by reflecting factory parameters. This is sufficient for acquisition order, scope validation and cycle detection. It is not sufficient as a validation-input recipe: migrations, fixture contents, generator parameters, external versions, fixed clocks, seeds and configuration remain opaque inside factory closures.

Consequently, the current graph cannot honestly answer whether two database compositions are equivalent before acquisition. A recipe stamp also cannot prove that a mutable database still contains its prepared state. The PostgreSQL negative control below reproduced that failure directly.

## 2. Workload A — deterministic corpus

### Shape and boundary

The corpus workload generated 1,200 deterministic files (about 4.3 MB), each containing 180 structured rows: 216,000 rows in total. Validation parsed every row, normalized numeric values through real arithmetic mixing rounds, verified shape invariants and calculated stable per-element output digests plus an aggregate characterization digest. This is generated rather than an existing application corpus; that is a limitation. It is still real CPU and file IO work, with stable element identities and meaningful output characterization.

The evidence boundary was:

- recursive corpus file identity and contents;
- validator identity/version;
- row count and mixing-round parameters;
- PHP runtime version.

No per-class dependency list was required. The aggregate corpus digest is a coarse boundary: one changed element invalidates whole-corpus evidence. Per-element digests were also recorded to compare partial execution and audit behavior.

### Measurements

| Measurement | Median ms | Min | Max |
| --- | ---: | ---: | ---: |
| Entirely fresh preparation + validation | 1,013.9 | 836.3 | 1,060.2 |
| Validation with prepared corpus reused | 813.0 | 683.3 | 853.4 |
| Evidence production overhead | 37.8 | 34.5 | 54.7 |
| Evidence lookup/verification | 34.7 | 33.9 | 38.5 |

Derived economics:

- Hypothetical full evidence reuse saving versus prepared validation: **778.2 ms**.
- Hypothetical full evidence reuse saving versus entirely fresh execution: **979.2 ms**.
- Evidence production cost: **4.6%** of prepared validation.
- Verification cost: **4.3%** of prepared validation.
- One changed independent element validated in **5.4 ms**, saving **807.6 ms** versus validating the whole corpus.
- A 5% partial audit (60 elements) cost **37.4 ms** and matched prior characterization in the unchanged baseline.

The one-element measurement is not a general evidence hit rate. It shows the ceiling already available to precise impact execution when corpus elements are independent. Coarse whole-corpus evidence is simpler but invalidates everything for any input change; per-element evidence is precise but multiplies bookkeeping and approaches a test-case cache again.

### Shadow verification

| Scenario | Hypothetical decision | Fresh execution result | Assessment |
| --- | --- | --- | --- |
| Unrelated file outside boundary | accept | passed, same characterization | correct reuse candidate |
| Relevant row removed | miss | failed, different characterization | correct conservative miss |
| New valid corpus element | miss | passed, different characterization | correct conservative miss |
| Validator recipe/rounds changed | miss | passed verdict, different characterization | correct conservative miss |
| Runtime identity changed | miss | passed, same characterization | correct conservative miss |

The new-element case is important semantically: fresh validation still passes because the new element is valid, but prior evidence is not evidence about the enlarged input set. Rejecting it is correct even though the verdict is green.

The partial audit result is only a probabilistic audit. A matching 5% sample does not prove that the other 95% are equivalent.

## 3. Workload B — PostgreSQL integration

### Shape and boundary

The PostgreSQL workload used real migrations, deterministic fixtures and SQL validation:

- 240 authors;
- 24,000 documents;
- schema and indexes created by migration SQL;
- deterministic generated rows;
- validation through join cardinality, aggregate invariants and a normalized cohort/output digest.

The preparation recipe included migration contents, fixture SQL, generator identity/version/parameters/seed, PostgreSQL image digest and the isolation mode.

The artifact model was deliberately stricter than a mutable shared database:

1. prepare a reference database;
2. disallow connections to it (`datallowconn=false`);
3. create a disposable clone with `CREATE DATABASE ... TEMPLATE ...` for validation;
4. drop the clone.

This distinguishes recipe identity, prepared artifact identity, mutable scenario state and execution conditions. A recipe stamp alone is not artifact evidence.

### Measurements

| Measurement | Median ms | Min | Max |
| --- | ---: | ---: | ---: |
| Entirely fresh preparation + validation | 1,062.3 | 985.7 | 1,139.0 |
| Fresh database preparation | 994.8 | 920.2 | 1,069.3 |
| Fresh validation | 67.6 | 65.4 | 69.7 |
| Reference database preparation, once | 826.0 | — | — |
| Clone preparation | 48.0 | 36.2 | 59.9 |
| Validation on clone | 92.0 | 91.6 | 92.5 |
| Artifact protection verification | 0.65 | 0.10 | 1.19 |
| Final evidence-record serialization overhead | 0.011 | — | — |
| Incremental evidence verification after warm connection | 0.12 | 0.09 | 0.14 |

Derived economics:

- Preparation represented **93.6%** of fresh full time.
- Clone preparation saved **946.7 ms** versus fresh preparation.
- Clone plus fresh validation saved **922.3 ms** versus entirely fresh execution.
- Compatible verdict evidence could add only **91.9 ms** of hypothetical saving beyond cloning.
- Incremental verdict verification was about **0.1%** of clone validation in this local PDO setup.

The evidence serialization overhead excludes the one-time design cost of defining recipes and artifacts. It should not be read as proof that resource evidence is operationally cheap. The dominant costs are specification, correctness and maintenance, not JSON encoding.

### Shadow verification and negative controls

| Scenario | Hypothetical decision | Fresh execution result | Assessment |
| --- | --- | --- | --- |
| Unchanged recipe/artifact/validator | accept | passed, same characterization | correct reuse candidate |
| Fixture recipe changed | miss | passed on original fixture | correct conservative miss |
| Migration recipe changed | miss | passed on original migration | correct conservative miss |
| Validation recipe tightened | miss | failed under new expectation | correct conservative miss |
| PostgreSQL image identity changed | miss | passed locally | correct conservative miss |
| Mutable shared database tampered | naive recipe-only accept; protected artifact reject | failed, different characterization | false reuse exposed |

The mutable-state control is the central resource finding: a correct recipe hash over a mutable database falsely accepted a database whose contents had been tampered with. Fresh validation failed. The protected reference plus fresh clone model rejected that boundary because the mutable database was not the protected artifact.

The recipe-change scenarios intentionally simulate input changes at the evidence-boundary level; they do not claim every fixture or migration edit changes every verdict. That is precisely why conservative invalidation is necessary when impact cannot be established.

## 4. Workload C — application-level web validation

No appropriate consuming application checkout was available in this workspace. The repository's HTTP example verifies a hand-constructed PSR-7 response; it does not boot a real application, route a request, render templates, load translations or touch application database state. Using it as the web benchmark would have been an artificial favorable benchmark, so no application-level timing is reported.

This is a material limitation. The missing workload is also the hardest evidence boundary:

- transitive PHP dependencies;
- dependency-injection configuration;
- templates and translations;
- application configuration and environment variables;
- migrations, fixture state and external services;
- dynamic discovery and routes;
- bootstrap and worker execution configuration.

Manual per-class declarations are unlikely to remain complete in such an application. Observed dependencies or coverage could broaden the boundary, but historical traces do not describe new files, removed files or untaken dynamic paths. A reliable application-level evidence design would therefore need broad invalidation or explicit module/resource recipes. That reduces hit rate and further weakens the case for fine-grained portable verdict evidence inside the runner.

## 5. Preparation reuse versus validation reuse

The mechanisms must remain independent:

1. **Fresh execution** is the safety net and the only mode used for actual verdicts in this spike.
2. **Prepared-resource reuse** avoids repeated acquisition/preparation and then executes fresh validation.
3. **Impact-based selection** avoids irrelevant validation units when the impact boundary is known.
4. **Evidence reuse** claims that a prior verdict remains compatible and therefore fresh validation is unnecessary.
5. **Characterization reuse/audit** compares normalized outputs but does not by itself prove a verdict.

Measured ordering for PostgreSQL was clear: artifact cloning captured the large preparation saving; evidence could only capture the remaining validation time. For the corpus, precise partial execution captured nearly all savings when one independent element changed; whole-corpus evidence was valuable only when the complete input boundary remained equivalent.

## 6. Validation-record semantics

The spike found the three-way separation useful:

- **Verdict**: the invariant suite passed. This is the only thing that could theoretically substitute for execution, and it requires the strongest compatibility proof.
- **Characterization**: deterministic output digests describe what was observed. They helped audit equivalence and detect input/algorithm changes even when the verdict still passed.
- **Measurement**: wall-clock values are local and historical. They are useful for economics but must never become validation evidence.

For corpus workloads, stable per-element digests plus a deterministic aggregate digest are enough for this experiment. No Merkle tree or distributed storage requirement was demonstrated.

## 7. Architecture alternatives

| Option | Correctness | Practical savings | Complexity/API cost | Assessment |
| --- | --- | --- | --- | --- |
| A. Retain current case-level evidence | Conservative for declared pure cases; incomplete for resource workloads by design | Poorly aligned with expensive integration costs | High: author declarations, worker attestation, Git Notes operations, parallel rules | Not economically justified as-is |
| B. Coarse content-addressed boundaries | Good when directories/recipes truly define inputs; broad invalidation is safe | Strong for unchanged corpora/modules; weaker under frequent small changes | Moderate; boundary ownership moves outside individual cases | Promising as an external experiment, not yet a runner feature |
| C. Evidence for controlled resource compositions | Possible only with protected artifacts/isolated clones and explicit recipes | PostgreSQL verdict saving existed but was smaller than preparation reuse | High; current planner lacks recipe inputs and a new public attestation API would be needed | Not justified yet inside the runner |
| D. Runner focuses on execution/prepared resources; records move outside | Keeps runner proof boundary small; external records can evolve independently | Captures the largest measured saving through resources/selection | Lowest runner complexity; external tooling opt-in | **Recommended direction** |
| E. Remove portable evidence entirely | Simplest and safest | Loses possible no-change evidence savings and characterization audit workflow | Lowest total complexity | Acceptable fallback if extraction is not desired |

## 8. Final recommendation

1. **Do not expand the current portable evidence implementation into resource-dependent production use.** Its eligibility restrictions are coherent, but those restrictions exclude the target economic problem.
2. **Extract or remove it from the production engine.** If organizational value remains, keep it as an external experimental validation-record tool rather than a runner contract.
3. **Invest in prepared-resource reuse and explicit resource recipes first.** PostgreSQL preparation dominated the measured cost, and protected-reference/clone semantics were effective without reusing verdicts.
4. **Use selection for impact reduction.** It already captures most savings for independently selectable units; evidence should not be optimized for hit rate independently of actual saved validation time.
5. **If evidence returns, redesign it around coarse boundaries:** content-addressed corpus/module inputs, explicit recipes, protected artifacts, isolation mode and execution environment. Treat uncontrolled dependencies as misses.
6. **Keep characterization records even if verdict reuse is rejected.** They are useful for audit and regression investigation without claiming fresh validation.
7. **Require shadow verification for any future design.** The mutable-database negative control shows why recipe identity alone must never attest mutable state.

Full fresh validation remains the independent integration safety net.
