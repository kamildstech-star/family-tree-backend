<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    public function createApplication(): Application
    {
        $app = parent::createApplication();
        $db = $app->make('db')->connection();
        $database = (string) $db->getDatabaseName();
        if (! $app->environment('testing') ||
            ! match ($db->getDriverName()) {
                'mysql' => str_ends_with($database, '_test'),
                'sqlite' => $database === ':memory:' || str_ends_with($database, '_test.sqlite'),
                default => false,
            }
        ) {
            throw new RuntimeException('Refusing to migrate a database not dedicated to Family Tree tests.');
        }

        return $app;
    }
}
