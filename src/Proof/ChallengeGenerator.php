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


    /** @var array<string, list<int>> */
    private const array TOKEN_IDS = [
        '===' => [T_IS_IDENTICAL],
        '!==' => [T_IS_NOT_IDENTICAL],
        '==' => [T_IS_EQUAL],
        '!=' => [T_IS_NOT_EQUAL],
        '>' => [62],
        '>=' => [T_IS_GREATER_OR_EQUAL],
        '<' => [60],
        '<=' => [T_IS_SMALLER_OR_EQUAL],
        '&&' => [T_BOOLEAN_AND],
        '||' => [T_BOOLEAN_OR],
        '+' => [43],
        '-' => [45],
        '*' => [42],
        '/' => [47],
        '++' => [T_INC],
        '--' => [T_DEC],
        'true' => [T_STRING],
        'false' => [T_STRING],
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
        $previousMeaningful = null;

        foreach (PhpToken::tokenize($source) as $token) {
            if (!in_array($token->id, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $currentMeaningful = $token->text;
            } else {
                $currentMeaningful = null;
            }

            if ($token->line < $startLine || $token->line > $endLine) {
                continue;
            }

            $memberOperator = $previousMeaningful;

            if ($currentMeaningful !== null) {
                $previousMeaningful = $currentMeaningful;
            }

            if (!array_key_exists($token->text, self::MUTATIONS)
                || !in_array($token->id, self::TOKEN_IDS[$token->text], true)) {
                continue;
            }

            // true and false are T_STRING tokens and can also be member names.
            if (in_array($token->text, ['true', 'false'], true)
                && in_array($memberOperator, ['->', '?->', '::'], true)) {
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
