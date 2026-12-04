<?php

declare(strict_types=1);

namespace Kaly\Tests\Proof;

use PhpToken;
use RuntimeException;

use function array_key_exists;
use function basename;
use function file_get_contents;
use function in_array;
use function is_file;
use function restore_error_handler;
use function set_error_handler;
use function sprintf;

/**
 * Generates independent lexical challenges for a targeted line range.
 *
 * @internal Experimental implementation, not part of the public engine surface.
 */
final class ChallengeGenerator
{
    /** @var array<string, list<string>> */
    private const array MUTATIONS = [
        '===' => ['!==', '=='],
        '!==' => ['===', '!='],
        '==' => ['!=', '==='],
        '!=' => ['==', '!=='],
        '>' => ['>=', '<', '<='],
        '>=' => ['>', '<', '<='],
        '<' => ['<=', '>', '>='],
        '<=' => ['<', '>', '>='],
        '&&' => ['||'],
        '||' => ['&&'],
        '+' => ['-'],
        '-' => ['+'],
        '*' => ['/'],
        '/' => ['*'],
        '++' => ['--'],
        '--' => ['++'],
        'true' => ['false'],
        'false' => ['true'],
    ];

    /** @return list<Challenge> */
    public function generate(string $file, int $startLine, ?int $endLine = null): array
    {
        if (!is_file($file)) {
            throw new RuntimeException('Mutation target is not a file: ' . $file);
        }

        set_error_handler(static fn (): bool => true);

        try {
            $source = file_get_contents($file);
        } finally {
            restore_error_handler();
        }

        if ($source === false) {
            throw new RuntimeException('Cannot read mutation target: ' . $file);
        }

        $endLine ??= $startLine;

        if ($startLine < 1 || $endLine < $startLine) {
            throw new RuntimeException('Invalid mutation line range: ' . $startLine . '-' . $endLine);
        }

        $challenges = [];
        $sequence = 0;

        foreach (PhpToken::tokenize($source) as $token) {
            if ($token->line < $startLine || $token->line > $endLine) {
                continue;
            }

            if (!array_key_exists($token->text, self::MUTATIONS)) {
                continue;
            }

            // true and false are T_STRING tokens for the lexer. Restricting
            // them to lowercase avoids mutating userland constants in upper or
            // mixed case, while operators are already represented by dedicated
            // tokens and cannot occur inside strings or comments.
            if (in_array($token->text, ['true', 'false'], true) && $token->id !== T_STRING) {
                continue;
            }

            foreach (self::MUTATIONS[$token->text] as $replacement) {
                $sequence++;
                $id = sprintf('%s:%d:%d', basename($file), $token->line, $sequence);
                $challenges[] = new Challenge(
                    $id,
                    $file,
                    $token->text,
                    $replacement,
                    $token->pos,
                    $token->line,
                    sprintf('Line %d: %s → %s', $token->line, $token->text, $replacement),
                );
            }
        }

        return $challenges;
    }
}
