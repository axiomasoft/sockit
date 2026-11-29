<?php

declare(strict_types=1);

namespace SocKit\Tests;

use Orchestra\Testbench\TestCase as Orchestra;
use SocKit\SocKitServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [SocKitServiceProvider::class];
    }

    /** The kernel plugin accepts PostgreSQL only. Testbench's sqlite default
     * otherwise rejects every feature test during boot, before the test can
     * choose an owner connection. Nothing opens this placeholder. */
    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'sockit');
        $app['config']->set('database.connections.sockit', [
            'driver' => 'pgsql',
            'host' => '127.0.0.1',
            'port' => 1,
            'database' => 'sockit_boot_test',
            'username' => 'sockit',
            'password' => 'sockit',
            'charset' => 'utf8',
            'prefix' => '',
            'schema' => 'public',
        ]);
    }
}
