<?php

declare(strict_types=1);

namespace Sunnysideup\DatabaseMigrations\Interfaces;

interface AtomicMigrationInterface
{
    public function canRunAgainOnFailure(): bool;
}
