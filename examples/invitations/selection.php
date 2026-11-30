<?php

declare(strict_types=1);

use Kaly\Tests\Selection\SelectionConfig;

return SelectionConfig::create()
    ->tests('examples/invitations')
    ->map('examples/src', 'examples/invitations');
