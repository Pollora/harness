<?php

declare(strict_types=1);

use Pollora\Harness\Profile;
use Pollora\Harness\Rector\Preset;
use Rector\CodeQuality\Rector\BooleanNot\NegatedAndsToPositiveOrsRector;
use Rector\CodeQuality\Rector\Expression\InlineIfToExplicitIfRector;
use Rector\CodingStyle\Rector\String_\SimplifyQuoteEscapeRector;
use Rector\Contract\Rector\RectorInterface;
use Rector\Php82\Rector\Class_\ReadOnlyClassRector;

it('skips only Rector rules: the lowest Rector may not ship them all, the latest must', function (): void {
    $installed = array_filter(Preset::SKIPPED, static fn (string $rule): bool => class_exists($rule));

    expect($installed)->not->toBe([])
        ->and(array_filter($installed, static fn (string $rule): bool => ! is_subclass_of($rule, RectorInterface::class)))->toBe([]);
});

it('keeps the rules that contradict Pint or break an override out of the preset', function (): void {
    expect(Preset::SKIPPED)->toContain(
        NegatedAndsToPositiveOrsRector::class,
        SimplifyQuoteEscapeRector::class,
        ReadOnlyClassRector::class,
    );
});

it('leaves the `defined() || exit` guard of a WordPress file as it is written', function (): void {
    // Rector 2.9 rewrites `defined('ABSPATH') || exit;` into an if block; plugins and their tests (McpConnector's architecture test) read the literal line.
    expect(Preset::SKIPPED)->toContain(InlineIfToExplicitIfRector::class);
});

it('leaves $_SERVER reads and the case of header names as written', function (): void {
    // Rector 2.9.5 and rector-laravel 2.7 turned `$_SERVER['X']` into Request::server('X') (the facade may not exist when WordPress reads it) and
    // header('phpdebugbar-id') into header('Phpdebugbar-Id') (tests and clients compare the literal name): main went red in debugbar, metabox-bridge, MeiliScout.
    expect(Preset::SKIPPED)->toContain(
        'RectorLaravel\\Rector\\ArrayDimFetch\\ServerVariableToRequestFacadeRector',
        'Rector\\CodingStyle\\Rector\\FuncCall\\CanonicalHeaderNameRector',
    );
});

it('keeps the model-contract rules of rector-laravel out of the preset', function (): void {
    // Rector 2.9.7 bundles them: metabox-bridge saw its public $timestamps and $incrementing moved to attributes, and a @template written as a class.
    expect(Preset::SKIPPED)->toContain(
        'RectorLaravel\\Rector\\Class_\\WithoutTimestampsPropertyToWithoutTimestampsAttributeRector',
        'RectorLaravel\\Rector\\Class_\\WithoutIncrementingPropertyToWithoutIncrementingAttributeRector',
        'RectorLaravel\\Rector\\ClassMethod\\AddGenericReturnTypeToRelationsRector',
    );
});

it('adds no Laravel set to a repository without Eloquent', function (): void {
    // object-cache and wp-rocket: "Class Illuminate\\Database\\Eloquent\\Model was not found while trying to analyse it" on every file once Rector bundled the sets.
    $source = file_get_contents(__DIR__.'/../../src/Rector/Preset.php');

    expect($source)->toContain("class_exists('Illuminate\\Database\\Eloquent\\Model')");
});

it('leaves the properties and scopes of a package model to the package, and modernises them in a project', function (): void {
    // colt: 19 files, `scopeHasMeta()` made protected, `$fillable` and `$table` moved to attributes: an override or a call from an application breaks.
    expect(Preset::LIBRARY_SKIPPED)->toContain(
        'RectorLaravel\\Rector\\Class_\\TablePropertyToTableAttributeRector',
        'RectorLaravel\\Rector\\ClassMethod\\MakeModelAttributesAndScopesProtectedRector',
    );

    $skips = new ReflectionMethod(Preset::class, 'skips');

    foreach (Preset::LIBRARY_SKIPPED as $rule) {
        if (! class_exists($rule)) {
            continue;
        }

        expect($skips->invoke(null, Profile::Integration))->toContain($rule)
            ->and($skips->invoke(null, Profile::Project))->not->toContain($rule);
    }
});
