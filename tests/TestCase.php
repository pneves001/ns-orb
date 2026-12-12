<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Tests;

use NevesSoftware\Orb\OrbServiceProvider;
use Orchestra\Testbench\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function getPackageProviders($app): array
    {
        return [
            OrbServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('orb.orb_id', 'test-orb');
        $app['config']->set('orb.transport', 'memory');
        $app['config']->set('orb.naming.store', 'memory');
    }
}
