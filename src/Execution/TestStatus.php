<?php

declare(strict_types=1);

namespace Kaly\Tests\Execution;

/** @internal */
enum TestStatus: string
{
    case Passed = 'passed';
    case Failed = 'failed';
    case Error = 'error';
    case Skipped = 'skipped';
    case Risky = 'risky';
}
