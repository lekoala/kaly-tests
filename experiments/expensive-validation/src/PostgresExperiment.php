<?php

declare(strict_types=1);

namespace Kaly\Tests\Experiments\ExpensiveValidation;

use PDO;
use RuntimeException;
use Throwable;

use function array_key_exists;
use function bin2hex;
use function count;
use function escapeshellarg;
use function file_put_contents;
use function hash;
use function hrtime;
use function implode;
use function is_numeric;
use function is_string;
use function json_decode;
use function random_bytes;
use function sprintf;
use function str_repeat;
use function str_replace;
use function strlen;
use function substr;
use function trim;
use function usleep;

use const JSON_THROW_ON_ERROR;

/**
 * Disposable PostgreSQL experiment.
 *
 * Preparation is separated from validation. A protected reference database is
 * prepared once, made non-connectable, cloned for isolated validation, and then
 * dropped. Verdict reuse remains shadow-only; every scenario executes fresh SQL.
 */
final class PostgresExperiment
{
    private string $container = '';

    private string $host = '127.0.0.1';

    private int $port = 0;

    /** @var array<string, PDO> */
    private array $connections = [];

    /** @param array{authors?: int, documents?: int, repeat?: int} $options */
    public function run(string $workspace, array $options = []): array
    {
        $authors = $options['authors'] ?? 240;
        $documents = $options['documents'] ?? 24000;
        $repeat = $options['repeat'] ?? 2;

        $docker = Spike::shell('docker version --format {{.Server.Version}} 2>/dev/null');

        if ($docker['exitCode'] !== 0 || trim($docker['stdout']) === '') {
            return [
                'workload' => 'PostgreSQL integration',
                'available' => false,
                'limitation' => 'Docker or a Docker daemon is unavailable; no PostgreSQL measurements were attempted.',
            ];
        }

        Spike::ensureDir($workspace);
        $this->container = 'kaly-evidence-spike-' . bin2hex(random_bytes(4));

        try {
            $this->startContainer();
            $imageId = trim(Spike::mustShell(sprintf(
                "docker inspect --format '{{.Image}}' %s",
                escapeshellarg($this->container),
            ))['stdout']);
            $imageDigest = trim(Spike::mustShell(sprintf(
                "docker image inspect %s --format '{{index .RepoDigests 0}}'",
                escapeshellarg($imageId),
            ))['stdout']);
            $fixture = [
                'authors' => $authors,
                'documents' => $documents,
                'generator' => 'deterministic-sql-fixture',
                'generatorVersion' => 1,
                'seed' => 43117,
            ];
            $migration = $this->migrationSql();
            $fixtureSql = $this->fixtureSql($fixture);
            file_put_contents($workspace . '/001-schema.sql', $migration);
            file_put_contents($workspace . '/002-fixture.sql', $fixtureSql);
            file_put_contents($workspace . '/fixture.json', json_encode($fixture, JSON_THROW_ON_ERROR));

            $preparationRecipe = [
                'migrations' => [
                    '001-schema.sql' => hash('sha256', $migration),
                    '002-fixture.sql' => hash('sha256', $fixtureSql),
                ],
                'fixture' => $fixture,
                'postgresImage' => $imageDigest,
                'isolation' => 'protected-reference-database-plus-disposable-clone',
            ];
            $validationRecipe = [
                'validator' => 'relational-invariants-and-normalized-characterization',
                'version' => 1,
                'expectedAuthors' => $authors,
                'expectedDocuments' => $documents,
            ];
            $preparationHash = Spike::stableHash($preparationRecipe);
            $validationHash = Spike::stableHash($validationRecipe);

            $freshFull = [];
            $freshPreparation = [];
            $freshValidation = [];
            $cloneValidation = [];
            $clonePreparation = [];

            for ($iteration = 0; $iteration < $repeat; $iteration++) {
                $database = 'spike_fresh_' . $iteration;
                $this->dropDatabase($database);
                [$unused, $prepareMs] = Spike::measure(function () use ($database, $migration, $fixtureSql): void {
                    $this->createDatabase($database);
                    $this->psql($database, $migration . "\n" . $fixtureSql);
                });
                unset($unused);
                [$validation, $validateMs] = Spike::measure(fn (): array => $this->validate($database, $validationRecipe));
                $this->dropDatabase($database);

                if ($validation['verdict'] !== 'passed') {
                    throw new RuntimeException('Fresh PostgreSQL validation did not pass: ' . implode('; ', $validation['errors']));
                }

                $freshPreparation[] = $prepareMs;
                $freshValidation[] = $validateMs;
                $freshFull[] = $prepareMs + $validateMs;
            }

            $reference = 'spike_ref_' . substr(hash('sha256', $preparationHash), 0, 12);
            $this->dropDatabase($reference);
            [$unused, $referencePreparationMs] = Spike::measure(function () use ($reference, $migration, $fixtureSql): void {
                $this->createDatabase($reference);
                $this->psql($reference, $migration . "\n" . $fixtureSql);
            });
            unset($unused);
            unset($this->connections[$reference]);
            $this->psql('postgres', sprintf('ALTER DATABASE %s WITH ALLOW_CONNECTIONS false', $reference));

            for ($iteration = 0; $iteration < $repeat; $iteration++) {
                $clone = 'spike_clone_' . $iteration;
                $this->dropDatabase($clone);
                [$unused, $cloneMs] = Spike::measure(function () use ($clone, $reference): void {
                    $this->psql('postgres', sprintf('CREATE DATABASE %s TEMPLATE %s', $clone, $reference));
                });
                unset($unused);
                [$validation, $validateMs] = Spike::measure(fn (): array => $this->validate($clone, $validationRecipe));
                $this->dropDatabase($clone);

                if ($validation['verdict'] !== 'passed') {
                    throw new RuntimeException('Cloned PostgreSQL validation did not pass: ' . implode('; ', $validation['errors']));
                }

                $clonePreparation[] = $cloneMs;
                $cloneValidation[] = $validateMs;
            }

            $referenceValidation = $validation;
            $artifactVerification = [];
            $evidenceVerification = [];
            [$evidence, $evidenceProductionMs] = Spike::measure(function () use (
                $preparationHash,
                $validationHash,
                $reference,
                $imageDigest,
                $referenceValidation,
            ): array {
                $document = [
                    'schema' => 'expensive-validation-postgres-shadow:1',
                    'preparationRecipeHash' => $preparationHash,
                    'validationRecipeHash' => $validationHash,
                    'artifact' => [
                        'kind' => 'postgres-reference-database',
                        'name' => $reference,
                        'protection' => 'datallowconn=false',
                        'image' => $imageDigest,
                    ],
                    'isolation' => 'fresh-clone-per-validation',
                    'verdict' => $referenceValidation['verdict'],
                    'characterization' => $referenceValidation['characterization'],
                ];
                json_encode($document, JSON_THROW_ON_ERROR);

                return $document;
            });

            for ($iteration = 0; $iteration < $repeat; $iteration++) {
                [$protected, $artifactMs] = Spike::measure(fn (): bool => $this->artifactProtected($reference));
                [$accepted, $verifyMs] = Spike::measure(fn (): bool => $this->accepts($evidence, $preparationHash, $validationHash, $reference));
                $artifactVerification[] = $artifactMs;
                $evidenceVerification[] = $verifyMs;

                if (!$protected || !$accepted) {
                    throw new RuntimeException('Baseline PostgreSQL evidence must accept its protected artifact boundary.');
                }
            }

            $clone = 'spike_shadow';
            $this->dropDatabase($clone);
            $this->psql('postgres', sprintf('CREATE DATABASE %s TEMPLATE %s', $clone, $reference));
            $shadow = [];
            $shadow['unchanged-inputs'] = $this->shadowScenario(
                $clone,
                $validationRecipe,
                fn (): bool => $this->accepts($evidence, $preparationHash, $validationHash, $reference),
                'correct reuse candidate when the protected recipe, artifact and validation recipe are compatible',
                true,
                $evidence['verdict'],
                $evidence['characterization'],
            );

            $changedFixtureRecipe = $preparationRecipe;
            $changedFixtureRecipe['fixture']['documents'] = $documents + 1;
            $fixtureHash = Spike::stableHash($changedFixtureRecipe);
            $shadow['fixture-change'] = $this->shadowScenario(
                $clone,
                $validationRecipe,
                fn (): bool => $this->accepts($evidence, $fixtureHash, $validationHash, $reference),
                'correct conservative miss because fixture identity is part of preparation',
                false,
            );

            $changedMigrationRecipe = $preparationRecipe;
            $changedMigrationRecipe['migrations']['003-indexes.sql'] = hash('sha256', 'create index simultaneously_not_present');
            $migrationHash = Spike::stableHash($changedMigrationRecipe);
            $shadow['migration-change'] = $this->shadowScenario(
                $clone,
                $validationRecipe,
                fn (): bool => $this->accepts($evidence, $migrationHash, $validationHash, $reference),
                'correct conservative miss because migrations are part of preparation',
                false,
            );

            $changedValidationRecipe = $validationRecipe;
            $changedValidationRecipe['version'] = 2;
            $changedValidationRecipe['expectedDocuments'] = $documents + 1;
            $changedValidationHash = Spike::stableHash($changedValidationRecipe);
            $shadow['validation-recipe-change'] = $this->shadowScenario(
                $clone,
                $changedValidationRecipe,
                fn (): bool => $this->accepts($evidence, $preparationHash, $changedValidationHash, $reference),
                'correct conservative miss because the validation algorithm changed',
                false,
            );

            $environmentRecipe = $preparationRecipe;
            $environmentRecipe['postgresImage'] = 'postgres:17-alpine@sha256:unknown';
            $environmentHash = Spike::stableHash($environmentRecipe);
            $shadow['environment-change'] = $this->shadowScenario(
                $clone,
                $validationRecipe,
                fn (): bool => $this->accepts($evidence, $environmentHash, $validationHash, $reference),
                'correct conservative miss because the database image identity changed',
                false,
            );

            // Negative control: a recipe stamp over mutable shared state is not evidence of current contents.
            $mutable = 'spike_mutable_shared';
            $this->dropDatabase($mutable);
            $this->createDatabase($mutable);
            $this->psql($mutable, $migration . "\n" . $fixtureSql);
            $mutableBaseline = $this->validate($mutable, $validationRecipe);
            $mutableEvidence = $evidence;
            $mutableEvidence['artifact']['name'] = $mutable;
            $mutableEvidence['verdict'] = $mutableBaseline['verdict'];
            $mutableEvidence['characterization'] = $mutableBaseline['characterization'];
            $this->psql($mutable, "DELETE FROM documents WHERE id = 1");
            [$mutableFresh, $mutableFreshMs] = Spike::measure(fn (): array => $this->validate($mutable, $validationRecipe));
            $recipeMatches = ($mutableEvidence['preparationRecipeHash'] ?? null) === $preparationHash
                && ($mutableEvidence['validationRecipeHash'] ?? null) === $validationHash;
            $mutableArtifactProtected = $this->artifactProtected($mutable);
            $naiveRecipeOnlyAccept = $recipeMatches;
            $properArtifactAccept = $recipeMatches && $mutableArtifactProtected;
            $shadow['mutable-shared-state-tamper'] = [
                'naiveRecipeOnlyEvidenceAccepted' => $naiveRecipeOnlyAccept,
                'artifactProtected' => $mutableArtifactProtected,
                'properArtifactEvidenceAccepted' => $properArtifactAccept,
                'freshValidationStillExecutedMs' => $mutableFreshMs,
                'freshVerdict' => $mutableFresh['verdict'],
                'characterizationMatchesPriorEvidence' => $mutableFresh['characterization'] === $mutableBaseline['characterization'],
                'wouldExposeFalseReuse' => $naiveRecipeOnlyAccept && $mutableFresh['characterization'] !== $mutableBaseline['characterization'],
                'interpretation' => 'the recipe stamp alone falsely accepts mutated state; checking protection of the same artifact refuses it',
            ];
            $this->dropDatabase($mutable);
            $this->dropDatabase($clone);
            $this->dropDatabase($reference);

            $freshFullMedian = Spike::median($freshFull);
            $freshPreparationMedian = Spike::median($freshPreparation);
            $freshValidationMedian = Spike::median($freshValidation);
            $clonePreparationMedian = Spike::median($clonePreparation);
            $cloneValidationMedian = Spike::median($cloneValidation);
            $verifyMedian = Spike::median($evidenceVerification);

            return [
                'workload' => 'PostgreSQL integration',
                'available' => true,
                'shape' => [
                    'authors' => $authors,
                    'documents' => $documents,
                    'repeat' => $repeat,
                    'image' => $imageDigest,
                ],
                'baseline' => [
                    'freshFullMs' => Spike::stats($freshFull),
                    'freshPreparationMs' => Spike::stats($freshPreparation),
                    'freshValidationMs' => Spike::stats($freshValidation),
                    'referencePreparationMs' => $referencePreparationMs,
                    'clonePreparationMs' => Spike::stats($clonePreparation),
                    'clonedValidationMs' => Spike::stats($cloneValidation),
                    'artifactVerificationMs' => Spike::stats($artifactVerification),
                    'evidenceProductionOverheadMs' => $evidenceProductionMs,
                    'evidenceVerificationMs' => Spike::stats($evidenceVerification),
                    'verdict' => $referenceValidation['verdict'],
                    'characterization' => $referenceValidation['characterization'],
                ],
                'economics' => [
                    'preparationShareOfFreshFull' => $freshFullMedian > 0 ? $freshPreparationMedian / $freshFullMedian : 0.0,
                    'clonePreparationSavingMs' => $freshPreparationMedian - $clonePreparationMedian,
                    'clonePlusValidationSavingVsFreshFullMs' => $freshFullMedian - ($clonePreparationMedian + $cloneValidationMedian),
                    'hypotheticalVerdictReuseAdditionalSavingMs' => $cloneValidationMedian - $verifyMedian,
                    'evidenceVerificationRatioOfValidation' => $cloneValidationMedian > 0 ? $verifyMedian / $cloneValidationMedian : 0.0,
                ],
                'shadowVerification' => $shadow,
            ];
        } finally {
            if ($this->container !== '') {
                Spike::shell('docker rm -f -v ' . escapeshellarg($this->container) . ' >/dev/null 2>&1');
            }
        }
    }

    private function startContainer(): void
    {
        Spike::shell('docker rm -f -v ' . escapeshellarg($this->container) . ' >/dev/null 2>&1');
        Spike::mustShell(sprintf(
            'docker run -d --name %s -e POSTGRES_PASSWORD=spike -e POSTGRES_DB=postgres -p 127.0.0.1::5432 postgres:16-alpine >/dev/null',
            escapeshellarg($this->container),
        ));
        $published = trim(Spike::mustShell(sprintf(
            'docker port %s 5432/tcp',
            escapeshellarg($this->container),
        ))['stdout']);
        $separator = strrpos($published, ':');
        $this->port = $separator === false ? 0 : (int) substr($published, $separator + 1);

        if ($this->port <= 0) {
            throw new RuntimeException('PostgreSQL container has no published loopback port.');
        }

        for ($attempt = 0; $attempt < 120; $attempt++) {
            $readyCount = Spike::shell(sprintf(
                'docker logs %s 2>&1 | grep -c "database system is ready to accept connections" || true',
                escapeshellarg($this->container),
            ));
            $ready = trim($readyCount['stdout']) !== '' && (int) trim($readyCount['stdout']) >= 2;

            if ($ready) {
                try {
                    $this->connection('postgres')->query('SELECT 1');

                    return;
                } catch (Throwable) {
                    unset($this->connections['postgres']);
                }
            }

            usleep(250_000);
        }

        throw new RuntimeException('PostgreSQL container did not become ready.');
    }

    private function createDatabase(string $database): void
    {
        $this->psql('postgres', sprintf('CREATE DATABASE %s', $database));
    }

    private function dropDatabase(string $database): void
    {
        $this->psql('postgres', sprintf('DROP DATABASE IF EXISTS %s WITH (FORCE)', $database));
    }

    /** @return array{stdout: string, durationMs: float} */
    private function psql(string $database, string $sql): array
    {
        $startedAt = hrtime(true);
        $pdo = $this->connection($database);
        $statement = $pdo->query($sql);
        $stdout = '';

        if ($statement !== false && $statement->columnCount() > 0) {
            $value = $statement->fetchColumn();
            $stdout = is_string($value) ? $value : '';
        }

        return ['stdout' => $stdout, 'durationMs' => (hrtime(true) - $startedAt) / 1_000_000];
    }

    private function connection(string $database): PDO
    {
        if (!isset($this->connections[$database])) {
            $this->connections[$database] = new PDO(
                'pgsql:host=' . $this->host . ';port=' . $this->port . ';dbname=' . $database,
                'postgres',
                'spike',
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_EMULATE_PREPARES => true,
                ],
            );
        }

        return $this->connections[$database];
    }

    private function artifactProtected(string $database): bool
    {
        $result = $this->psql('postgres', sprintf(
            "SELECT datallowconn::text FROM pg_database WHERE datname = '%s'",
            str_replace("'", "''", $database),
        ));

        return in_array(trim($result['stdout']), ['f', 'false'], true);
    }

    private function accepts(array $evidence, string $preparationHash, string $validationHash, string $artifact): bool
    {
        if (($evidence['preparationRecipeHash'] ?? null) !== $preparationHash
            || ($evidence['validationRecipeHash'] ?? null) !== $validationHash
            || ($evidence['artifact']['name'] ?? null) !== $artifact
            || ($evidence['isolation'] ?? null) !== 'fresh-clone-per-validation'
        ) {
            return false;
        }

        return $this->artifactProtected($artifact);
    }

    /**
     * @return array<string, mixed>
     */
    private function shadowScenario(
        string $database,
        array $validationRecipe,
        callable $acceptance,
        string $correctInterpretation,
        bool $expectAccept,
        ?string $expectedVerdict = null,
        ?string $expectedCharacterization = null,
    ): array {
        [$accepted, $lookupMs] = Spike::measure($acceptance);
        [$fresh, $freshMs] = Spike::measure(fn (): array => $this->validate($database, $validationRecipe));
        $correct = $expectAccept
            ? $accepted
                && $fresh['verdict'] === $expectedVerdict
                && $fresh['characterization'] === $expectedCharacterization
            : !$accepted;

        return [
            'hypotheticalEvidenceAccepted' => $accepted,
            'lookupAndVerificationMs' => $lookupMs,
            'freshValidationStillExecutedMs' => $freshMs,
            'freshVerdict' => $fresh['verdict'],
            'characterization' => $fresh['characterization'],
            'characterizationMatchesPriorEvidence' => $expectedCharacterization === null
                ? null
                : $fresh['characterization'] === $expectedCharacterization,
            'decisionCorrect' => $correct,
            'interpretation' => $correct ? $correctInterpretation : 'unexpected evidence decision or divergent fresh characterization',
        ];
    }

    private function migrationSql(): string
    {
        return <<<'SQL'
CREATE TABLE authors (
    id integer PRIMARY KEY,
    login text NOT NULL,
    cohort integer NOT NULL
);

CREATE TABLE documents (
    id integer PRIMARY KEY,
    author_id integer NOT NULL REFERENCES authors(id),
    title text NOT NULL,
    body text NOT NULL,
    words integer NOT NULL,
    published boolean NOT NULL
);

CREATE INDEX documents_author_id_idx ON documents(author_id);
CREATE INDEX documents_published_idx ON documents(published);
SQL;
    }

    /** @param array{authors: int, documents: int, seed: int} $fixture */
    private function fixtureSql(array $fixture): string
    {
        return sprintf(<<<'SQL'
INSERT INTO authors (id, login, cohort)
SELECT
    n,
    'author-' || n,
    (n + %1$d) %% 12
FROM generate_series(1, %2$d) AS n;

INSERT INTO documents (id, author_id, title, body, words, published)
SELECT
    n,
    ((n + %1$d) %% %2$d) + 1,
    'document-' || n,
    left(repeat(md5((n + %1$d)::text), 8), 160 + (n %% 160)),
    20 + ((n * 17 + %1$d) %% 180),
    (n %% 5) <> 0
FROM generate_series(1, %3$d) AS n;

ANALYZE authors;
ANALYZE documents;
SQL, $fixture['seed'], $fixture['authors'], $fixture['documents']);
    }

    /**
     * @return array{verdict: string, characterization: string, observed: array<string, mixed>, errors: list<string>}
     */
    private function validate(string $database, array $recipe): array
    {
        $sql = <<<'SQL'
WITH grouped AS (
    SELECT
        a.cohort,
        count(d.id) AS document_count,
        sum(d.words) AS word_count,
        sum(length(d.body)) AS byte_count,
        md5(string_agg(d.id::text || ':' || d.words::text, ':' ORDER BY d.id)) AS document_digest
    FROM authors a
    JOIN documents d ON d.author_id = a.id
    GROUP BY a.cohort
), aggregate AS (
    SELECT
        count(*) AS cohorts,
        sum(document_count) AS joined_documents,
        sum(word_count) AS words,
        sum(byte_count) AS bytes,
        md5(string_agg(cohort::text || '=' || document_digest, '|' ORDER BY cohort)) AS cohort_digest
    FROM grouped
)
SELECT json_build_object(
    'authors', (SELECT count(*) FROM authors),
    'documents', (SELECT count(*) FROM documents),
    'joinedDocuments', (SELECT joined_documents FROM aggregate),
    'publishedDocuments', (SELECT count(*) FROM documents WHERE published),
    'orphanDocuments', (SELECT count(*) FROM documents d WHERE NOT EXISTS (SELECT 1 FROM authors a WHERE a.id = d.author_id)),
    'cohorts', (SELECT cohorts FROM aggregate),
    'words', (SELECT words FROM aggregate),
    'bytes', (SELECT bytes FROM aggregate),
    'cohortDigest', (SELECT cohort_digest FROM aggregate),
    'duplicateTitles', (SELECT count(*) FROM (SELECT title FROM documents GROUP BY title HAVING count(*) > 1) duplicates)
)::text;
SQL;
        $result = $this->psql($database, $sql);
        $line = trim($result['stdout']);
        $observed = json_decode($line, true);

        if (!is_array($observed)) {
            throw new RuntimeException('PostgreSQL validation did not return a JSON object: ' . $line);
        }

        $errors = [];

        if (($observed['authors'] ?? null) !== $recipe['expectedAuthors']) {
            $errors[] = 'author count mismatch';
        }

        if (($observed['documents'] ?? null) !== $recipe['expectedDocuments']) {
            $errors[] = 'document count mismatch';
        }

        if (($observed['joinedDocuments'] ?? null) !== $recipe['expectedDocuments']) {
            $errors[] = 'join cardinality mismatch';
        }

        if (($observed['orphanDocuments'] ?? null) !== 0) {
            $errors[] = 'orphan documents observed';
        }

        if (($observed['duplicateTitles'] ?? null) !== 0) {
            $errors[] = 'duplicate titles observed';
        }

        if (!is_numeric($observed['words'] ?? null) || (float) $observed['words'] <= 0) {
            $errors[] = 'empty word aggregate';
        }

        if (!is_string($observed['cohortDigest'] ?? null) || strlen((string) $observed['cohortDigest']) !== 32) {
            $errors[] = 'missing cohort characterization digest';
        }

        return [
            'verdict' => $errors === [] ? 'passed' : 'failed',
            'characterization' => Spike::stableHash(['postgres-characterization' => $observed]),
            'observed' => $observed,
            'errors' => $errors,
        ];
    }
}
