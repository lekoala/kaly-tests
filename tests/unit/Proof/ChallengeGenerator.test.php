<?php

declare(strict_types=1);

use Kaly\Tests\Proof\ChallengeGenerator;

use function Kaly\Tests\expect;
use function Kaly\Tests\test;

function mutationGeneratorFile(string $source): string
{
    $path = tempnam(sys_get_temp_dir(), 'kaly-generator-');

    if ($path === false) {
        throw new RuntimeException('Cannot create a temporary mutation source.');
    }

    file_put_contents($path, $source);

    return $path;
}

return [
    test('generates independent operator mutations for a targeted line', function (): void {
        $path = mutationGeneratorFile(<<<'PHP'
            <?php

            declare(strict_types=1);

            function matches(int $amount, ?object $customer): bool
            {
                return $amount >= 100 && $customer !== null;
            }
            PHP);

        try {
            $challenges = (new ChallengeGenerator())->generate($path, 7);
            $replacements = array_map(static fn ($challenge) => [$challenge->replace, $challenge->with], $challenges);

            expect($challenges)->toHaveCount(6);
            expect($replacements)->toBe([
                ['>=', '>'],
                ['>=', '<'],
                ['>=', '<='],
                ['&&', '||'],
                ['!==', '==='],
                ['!==', '!='],
            ]);
        } finally {
            unlink($path);
        }
    }),

    test('uses token positions instead of replacing every identical operator', function (): void {
        $path = mutationGeneratorFile(<<<'PHP'
            <?php

            declare(strict_types=1);

            function matches(int $a, int $b): bool
            {
                return $a === $b === true;
            }
            PHP);

        try {
            $source = (string) file_get_contents($path);
            $challenges = (new ChallengeGenerator())->generate($path, 7);
            $strictMutations = array_values(array_filter(
                $challenges,
                static fn ($challenge): bool => $challenge->replace === '===',
            ));

            expect($strictMutations)->toHaveCount(4);
            expect($strictMutations[0]->position)->notToBe($strictMutations[2]->position);
            expect($strictMutations[0]->applyTo($source))->notToBe($strictMutations[2]->applyTo($source));
        } finally {
            unlink($path);
        }
    }),

    test('ignores operator-looking text inside strings and comments', function (): void {
        $path = mutationGeneratorFile(<<<'PHP'
            <?php

            declare(strict_types=1);

            function text(): string
            {
                // >= && !== true
                return '>= && !== true';
            }
            PHP);

        try {
            expect((new ChallengeGenerator())->generate($path, 7, 8))->toBeEmpty();
        } finally {
            unlink($path);
        }
    }),

    test('ignores boolean member names and interpolated string segments', function (): void {
        $path = mutationGeneratorFile(<<<'PHP'
            <?php

            declare(strict_types=1);

            function text(object $flags, string $left, string $right): string
            {
                $flags->true;
                $flags::false;
                return "{$left}>={$right}";
            }
            PHP);

        try {
            expect((new ChallengeGenerator())->generate($path, 7, 9))->toBeEmpty();
        } finally {
            unlink($path);
        }
    }),
];
