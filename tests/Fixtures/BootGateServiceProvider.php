<?php

declare(strict_types=1);

namespace RawPHP\Warp\Tests\Fixtures;

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

/**
 * Registers a Gate ability at boot, the way a host app's AuthServiceProvider
 * does. That resolves the Gate into the warm base, so every sandbox shares
 * the boot Gate object, and gives the warm suite a boot registration that
 * must survive the per-sandbox Gate restore.
 */
final class BootGateServiceProvider extends ServiceProvider
{
    public const string ABILITY = 'warp-boot-ability';

    public function boot(): void
    {
        Gate::define(self::ABILITY, fn ($user): bool => true);
    }
}
