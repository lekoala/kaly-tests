<?php

declare(strict_types=1);

namespace Kaly\Tests;

/**
 * Base type for class-based tests.
 *
 * The class is deliberately empty: resource composition stays in typed test
 * method parameters and is planned before execution. A fresh instance is
 * created for every executed case.
 */
abstract class TestCase
{
}
