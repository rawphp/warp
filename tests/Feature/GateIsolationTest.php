<?php

declare(strict_types=1);

use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Gate;
use RawPHP\Warp\Support\ObjectAccess;
use RawPHP\Warp\Tests\Fixtures\BootGateModel;
use RawPHP\Warp\Tests\Fixtures\BootGatePolicy;
use RawPHP\Warp\Tests\Fixtures\BootGateServiceProvider;
use RawPHP\Warp\WarmApplicationFactory;

class WarpGateProbeModel {}

class WarpGateProbePolicy
{
    public function view($user): bool
    {
        return true;
    }
}

/** Carries what the first test registered so the next one can look for it. */
class WarpGateLeakProbe
{
    /** @var array<string, object> */
    public static array $registered = [];
}

/** @return array<string, mixed> */
function warpGateState(GateContract $gate): array
{
    return ObjectAccess::read($gate, fn (): array => [
        'abilities' => $this->abilities,
        'policies' => $this->policies,
        'beforeCallbacks' => $this->beforeCallbacks,
        'afterCallbacks' => $this->afterCallbacks,
        'stringCallbacks' => $this->stringCallbacks,
        'defaultDenialResponse' => $this->defaultDenialResponse,
        'guessPolicyNamesUsingCallback' => $this->guessPolicyNamesUsingCallback,
    ]);
}

/*
 * A provider that registers on the Gate at boot resolves it into the warm
 * base, so every sandbox shares that one Gate object. The manifest repoints
 * it and rebinds its user resolver, but anything a test registers on it
 * (Gate::define, Gate::policy, Gate::before/after, ...) would otherwise stay
 * for every later test in the worker. A Gate::after(fn (User $user) ...) hook
 * from one test then throws a TypeError in a later test that checks a
 * non-User subject, and CI goes red or green depending on which tests share
 * a worker. Classic mode builds a fresh Gate per test; each sandbox must
 * start from the Gate's boot-time registrations.
 *
 * Start from a warm base this file boots itself: a base left behind by an
 * earlier test (WarmApplicationFactoryTest boots one from the classic
 * TestCase) never ran BootGateServiceProvider, so its sandboxes would each
 * build their own Gate and the leak would not show.
 */
beforeAll(function (): void {
    WarmApplicationFactory::scrap();
});

it('registers every kind of Gate entry on the shared boot Gate in the first sandbox', function () {
    $gate = $this->app->make(GateContract::class);

    expect($this->usingWarmSandbox())->toBeTrue()
        ->and(WarmApplicationFactory::base()->make(GateContract::class))->toBe($gate);

    $probe = [
        'before' => fn (): ?bool => null,
        'after' => fn (): ?bool => null,
        'guesser' => fn (string $class): array => [WarpGateProbePolicy::class],
        'denial' => Response::denyWithStatus(418, 'leaked default denial'),
    ];

    Gate::define('warp-test-ability', fn ($user): bool => true);
    Gate::define('warp-string-ability', WarpGateProbePolicy::class.'@view');
    Gate::policy(WarpGateProbeModel::class, WarpGateProbePolicy::class);
    Gate::before($probe['before']);
    Gate::after($probe['after']);
    Gate::guessPolicyNamesUsing($probe['guesser']);
    Gate::defaultDenialResponse($probe['denial']);

    WarpGateLeakProbe::$registered = $probe;

    $state = warpGateState($gate);

    expect($state['abilities'])->toHaveKeys(['warp-test-ability', 'warp-string-ability'])
        ->and($state['stringCallbacks'])->toHaveKey('warp-string-ability')
        ->and($state['policies'])->toHaveKey(WarpGateProbeModel::class)
        ->and($state['beforeCallbacks'])->toContain($probe['before'])
        ->and($state['afterCallbacks'])->toContain($probe['after'])
        ->and($state['guessPolicyNamesUsingCallback'])->toBe($probe['guesser'])
        ->and($state['defaultDenialResponse'])->toBe($probe['denial']);
});

it('starts the next sandbox with only the Gate registrations the providers left at boot', function () {
    $probe = WarpGateLeakProbe::$registered;
    $gate = $this->app->make(GateContract::class);
    $state = warpGateState($gate);

    expect($probe)->not->toBeEmpty('the registering test must run first in this process')
        ->and($state['abilities'])->not->toHaveKey('warp-test-ability')
        ->and($state['abilities'])->not->toHaveKey('warp-string-ability')
        ->and($state['stringCallbacks'])->not->toHaveKey('warp-string-ability')
        ->and($state['policies'])->not->toHaveKey(WarpGateProbeModel::class)
        ->and($state['beforeCallbacks'])->not->toContain($probe['before'])
        ->and($state['afterCallbacks'])->not->toContain($probe['after'])
        ->and($state['guessPolicyNamesUsingCallback'])->not->toBe($probe['guesser'])
        ->and($state['defaultDenialResponse'])->not->toBe($probe['denial'])
        ->and(Gate::getPolicyFor(WarpGateProbeModel::class))->toBeNull();

    // What the providers registered at boot is still there and still answers.
    // Positive checks per kind: a restore that only emptied the Gate would
    // pass every "not present" check above, but fails these.
    $boot = BootGateServiceProvider::$registered;

    expect($boot)->not->toBeNull('BootGateServiceProvider must have booted the warm base')
        ->and(Gate::has(BootGateServiceProvider::ABILITY))->toBeTrue()
        ->and(Gate::forUser(new User)->allows(BootGateServiceProvider::ABILITY))->toBeTrue()
        ->and($state['abilities'])->toHaveKey(BootGateServiceProvider::STRING_ABILITY)
        ->and($state['stringCallbacks'])->toHaveKey(BootGateServiceProvider::STRING_ABILITY)
        ->and(Gate::forUser(new User)->allows(BootGateServiceProvider::STRING_ABILITY))->toBeTrue()
        ->and($state['policies'])->toHaveKey(BootGateModel::class)
        ->and(Gate::getPolicyFor(BootGateModel::class))->toBeInstanceOf(BootGatePolicy::class)
        ->and($state['beforeCallbacks'])->toContain($boot['before'])
        ->and($state['afterCallbacks'])->toContain($boot['after'])
        ->and($state['guessPolicyNamesUsingCallback'])->toBe($boot['guesser'])
        ->and($state['defaultDenialResponse'])->toBe($boot['denial']);
});
