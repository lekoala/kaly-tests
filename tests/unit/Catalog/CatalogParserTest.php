<?php

declare(strict_types=1);

use Kaly\Tests\Catalog\CatalogException;
use Kaly\Tests\Catalog\CatalogParser;
use Kaly\Tests\Dataset;
use Kaly\Tests\TestCase;

use function Kaly\Tests\expect;

function selfTestCatalogDocument(): string
{
    return <<<'MD'
        # Test catalog

        ## Identifier conventions

        | Prefix | Family | Responsibility |
        | --- | --- | --- |
        | Q | Queries | Query behavior |
        | U | User interface | Progressive enhancement |

        ```markdown
        ### Q99 — Example inside a fence
        ```

        ## Query behavior

        ### Q04 — HTML and JSON equivalence

        Both endpoints return the same rows.

        ### Q05 — Missing scenario

        ## Progressive enhancement

        ### U01.plain — Plain list without JavaScript
        MD;
}

function selfTestCatalogWithScenario(string $identifier): string
{
    return selfTestCatalogDocument() . "\n\n### " . $identifier . " — Invalid example\n";
}

final class CatalogParserTest extends TestCase
{
    public function testParsesScenarioMetadataAndIgnoresFencedExamples(): void
    {
        $catalog = (new CatalogParser())->parse(
            str_replace("\n", "\r\n", selfTestCatalogDocument()),
            'catalog.md',
            'fixture-hash',
        );

        expect(array_keys($catalog->entries))->toBe(['Q04', 'Q05', 'U01.plain']);
        expect($catalog->entry('Q99'))->toBeNull();
        expect($catalog->entry('Q04')?->title)->toBe('HTML and JSON equivalence');
        expect($catalog->entry('Q04')?->description)->toBe('Both endpoints return the same rows.');
        expect($catalog->prefixes)->toBe([
            'Q' => 'Queries',
            'U' => 'User interface',
        ]);
    }

    #[Dataset([
        'lowercase' => ['q04'],
        'missing digit' => ['Q4'],
        'combined identifiers' => ['R03/R04'],
        'invalid suffix' => ['U01.2grid'],
    ])]
    public function testRejectsMalformedScenarioIdentifiers(string $identifier): void
    {
        $parser = new CatalogParser();
        $exception = null;

        try {
            $parser->parse(selfTestCatalogWithScenario($identifier), 'catalog.md', 'fixture-hash');
        } catch (CatalogException $caught) {
            $exception = $caught;
        }

        expect($exception)->toBeInstanceOf(CatalogException::class);
        expect($exception?->getMessage())->toContain($identifier);
        expect($exception?->getMessage())->toContain('uppercase prefix');
    }
}
