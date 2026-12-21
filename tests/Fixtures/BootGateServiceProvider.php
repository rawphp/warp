<?php

declare(strict_types=1);

namespace RawPHP\Warp\Tests\Fixtures;

use Closure;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

/**
 * Registers one of each kind of Gate entry at boot, the way a host app's
 * AuthServiceProvider does: an ability, a Class@method ability, a policy,
 * before and after hooks, a policy-name guesser and a default denial
 * response. That resolves the Gate into the warm base, so every sandbox
 * shares the boot Gate object, and gives the warm suite boot registrations
 * that must survive the per-sandbox Gate restore.
 */
final class BootGateServiceProvider extends ServiceProvider
{
    public const string ABILITY = 'warp-boot-ability';

    public const string STRING_ABILITY = 'warp-boot-string-ability';

    /**
     * The hooks, guesser and denial the last boot registered, so a test can
     * check the restored Gate holds these exact objects.
     *
     * @var array{before: Closure, after: Closure, guesser: Closure, denial: Response}|null
     */
    public static ?array $registered = null;

    public function boot(): void
    {
        self::$registered = [
            'before' => fn (): ?bool => null,
            'after' => fn (): ?bool => null,
            'guesser' => fn (string $class): array => [],
            'denial' => Response::deny('boot default denial'),
        ];

        Gate::define(self::ABILITY, fn ($user): bool => true);
        Gate::define(self::STRING_ABILITY, BootGatePolicy::class.'@view');
        Gate::policy(BootGateModel::class, BootGatePolicy::class);
        Gate::before(self::$registered['before']);
        Gate::after(self::$registered['after']);
        Gate::guessPolicyNamesUsing(self::$registered['guesser']);
        Gate::defaultDenialResponse(self::$registered['denial']);
    }
}
