<?php

declare(strict_types=1);

use Composer\Semver\Semver;

function warpComposerJson(): array
{
    $contents = file_get_contents(dirname(__DIR__, 2).'/composer.json');

    expect($contents)->not->toBeFalse();

    return json_decode((string) $contents, true, flags: JSON_THROW_ON_ERROR);
}

it('declares PHPUnit as a runtime dependency compatible with Warp internals', function () {
    $composer = warpComposerJson();

    $constraint = $composer['require']['phpunit/phpunit'] ?? null;

    expect($composer['require']['php'])->toBe('^8.4')
        ->and($constraint)->toBeString()
        ->and(Semver::satisfies('10.5.53', $constraint))->toBeFalse()
        ->and(Semver::satisfies('11.0.0', $constraint))->toBeFalse()
        ->and(Semver::satisfies('11.1.0', $constraint))->toBeTrue()
        ->and(Semver::satisfies('12.5.30', $constraint))->toBeTrue()
        ->and(Semver::satisfies('13.4.7', $constraint))->toBeTrue()
        ->and(Semver::satisfies('14.0.0', $constraint))->toBeFalse()
        ->and($composer['require-dev']['phpunit/phpunit'] ?? null)->toBeNull();
});

it('keeps the php-file-iterator constraint co-satisfiable with the advertised PHPUnit 11/12/13 support', function () {
    $composer = warpComposerJson();

    $phpunitConstraint = $composer['require']['phpunit/phpunit'] ?? null;
    $fileIteratorConstraint = $composer['require']['phpunit/php-file-iterator'] ?? null;

    expect($phpunitConstraint)->toBeString()
        ->and($fileIteratorConstraint)->toBeString();

    // PHPUnit 11.x depends on phpunit/php-file-iterator ^5.x, 12.x on ^6.x and 13.x on ^7.x.
    // Whenever the declared phpunit constraint admits a version from one of those major
    // lines, the declared file-iterator constraint must admit a matching version too —
    // otherwise composer install is unsatisfiable for that PHPUnit major.
    if (Semver::satisfies('11.5.0', $phpunitConstraint)) {
        expect(Semver::satisfies('5.0.99', $fileIteratorConstraint))->toBeTrue();
    }

    if (Semver::satisfies('12.5.30', $phpunitConstraint)) {
        expect(Semver::satisfies('6.0.99', $fileIteratorConstraint))->toBeTrue();
    }

    if (Semver::satisfies('13.4.7', $phpunitConstraint)) {
        expect(Semver::satisfies('7.0.2', $fileIteratorConstraint))->toBeTrue();
    }
});

it('declares composer/semver as a direct require-dev dependency', function () {
    $composer = warpComposerJson();

    expect($composer['require-dev']['composer/semver'] ?? null)->toBeString();
});

it('develops against Pest 5, the Pest line on PHPUnit 13', function () {
    $constraint = warpComposerJson()['require-dev']['pestphp/pest'] ?? null;

    expect($constraint)->toBeString()
        ->and(Semver::satisfies('5.4.0', $constraint))->toBeTrue()
        ->and(Semver::satisfies('4.7.5', $constraint))->toBeFalse();
});

it('locks a dev toolchain that installs on PHP 8.4, 8.5 and 8.6', function (string $php) {
    $contents = file_get_contents(dirname(__DIR__, 2).'/composer.lock');

    expect($contents)->not->toBeFalse();

    $lock = json_decode((string) $contents, true, flags: JSON_THROW_ON_ERROR);
    $packages = [...$lock['packages'], ...$lock['packages-dev']];

    $excluding = [];

    foreach ($packages as $package) {
        $constraint = $package['require']['php'] ?? null;

        if ($constraint !== null && ! Semver::satisfies($php, $constraint)) {
            $excluding[] = "{$package['name']} {$package['version']} (php {$constraint})";
        }
    }

    $phpunit = array_values(array_filter($packages, fn (array $package) => $package['name'] === 'phpunit/phpunit'));

    expect($excluding)->toBe([])
        ->and($phpunit)->toHaveCount(1)
        ->and(Semver::satisfies($phpunit[0]['version'], '^13.0'))->toBeTrue();
})->with(['8.4.1', '8.5.0', '8.6.1']);

it('runs the CI test matrix on PHP 8.4, 8.5 and 8.6', function () {
    $workflow = file_get_contents(dirname(__DIR__, 2).'/.github/workflows/ci.yml');

    expect($workflow)->not->toBeFalse()
        ->and(preg_match('/^\s*php:\s*\[(.*)\]\s*$/m', (string) $workflow, $matches))->toBe(1);

    $versions = array_map(fn (string $version) => trim($version, " '\""), explode(',', $matches[1]));

    expect($versions)->toBe(['8.4', '8.5', '8.6']);
});

it('runs the suite on the PHPUnit 11 and 12 lines composer.json still allows', function () {
    $workflow = (string) file_get_contents(dirname(__DIR__, 2).'/.github/workflows/ci.yml');

    expect($workflow)
        ->toMatch("/^\\s*- phpunit: '11'\\s*\\n\\s*pest: '\\^3\\.8'\\s*$/m")
        ->toMatch("/^\\s*- phpunit: '12'\\s*\\n\\s*pest: '\\^4\\.7'\\s*$/m")
        ->toContain('composer require --dev "pestphp/pest:${{ matrix.pest }}" --no-update')
        ->toContain('./vendor/bin/pest --exclude-filter=ComposerConstraintTest');
});
