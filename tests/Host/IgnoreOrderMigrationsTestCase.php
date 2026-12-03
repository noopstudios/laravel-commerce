<?php

namespace Noop\Commerce\Tests\Host;

use Noop\Commerce\Commerce;
use Noop\Commerce\Tests\TestCase;

/**
 * A host that owns the orders tables (level 3): only the migrations the providers register run.
 */
abstract class IgnoreOrderMigrationsTestCase extends TestCase
{
    protected function setUp(): void
    {
        Commerce::ignoreOrderMigrations();

        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        Commerce::$ignoreOrderMigrations = false;
    }

    protected function migrationPaths(): array
    {
        /** @var list<string> $paths */
        $paths = app('migrator')->paths();

        return $paths;
    }
}
