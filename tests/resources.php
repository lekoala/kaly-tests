<?php

declare(strict_types=1);

use Kaly\Tests\Resource\ResourceDefinitions;
use Kaly\Tests\SelfTest\TemporaryGitRepository;

require_once __DIR__ . '/Support/Primitives.php';
require_once __DIR__ . '/unit/Support/TemporaryGitRepository.php';

return ResourceDefinitions::create()->factory(
    TemporaryGitRepository::class,
    static fn (): TemporaryGitRepository => new TemporaryGitRepository(),
    static fn (TemporaryGitRepository $repository) => $repository->remove(),
);
