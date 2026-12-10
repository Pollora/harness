<?php

declare(strict_types=1);

use Pollora\Harness\Support\Paths;
use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;

/**
 * Loads the ARCH-07 preset from $cwd, as the analyser does: the preset reads getcwd().
 */
function loadDependencyAnalyserPreset(string $cwd): Configuration
{
    $previous = getcwd();
    chdir($cwd);

    try {
        return require Paths::preset('composer-dependency-analyser.php');
    } finally {
        chdir((string) $previous);
    }
}

it('loads the dependency analyser preset in a repository without a tests directory', function (): void {
    $cwd = harnessTempDir();
    mkdir($cwd.'/src');

    expect(loadDependencyAnalyserPreset($cwd))->toBeInstanceOf(Configuration::class);
});

it('ignores unknown classes under tests when the repository has a tests directory', function (): void {
    $cwd = harnessTempDir();
    mkdir($cwd.'/tests');

    $configuration = loadDependencyAnalyserPreset($cwd);

    expect($configuration->getIgnoreList()->shouldIgnoreUnknownClass('Some\\Fixture', realpath($cwd).'/tests/FooTest.php'))->toBeTrue()
        ->and($configuration->getIgnoreList()->shouldIgnoreUnknownClass('Some\\Fixture', realpath($cwd).'/src/Foo.php'))->toBeFalse();
});
