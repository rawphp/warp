<?php

declare(strict_types=1);

namespace RawPHP\Warp\Tests;

use RawPHP\Warp\Tests\Fixtures\BootGateServiceProvider;

abstract class WarmTestCase extends TestCase
{
    protected function setUp(): void
    {
        putenv('WARP_MODE=1');

        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        putenv('WARP_MODE');
    }

    /** @return list<class-string> */
    protected function getPackageProviders($app): array
    {
        return [BootGateServiceProvider::class];
    }
}
