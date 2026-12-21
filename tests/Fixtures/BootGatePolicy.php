<?php

declare(strict_types=1);

namespace RawPHP\Warp\Tests\Fixtures;

/** The policy BootGateServiceProvider registers at boot. */
final class BootGatePolicy
{
    public function view($user): bool
    {
        return true;
    }
}
