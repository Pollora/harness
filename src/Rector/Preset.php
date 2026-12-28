<?php

declare(strict_types=1);

namespace Pollora\Harness\Rector;

use Pollora\Harness\Profile;
use Rector\CodeQuality\Rector\BooleanNot\NegatedAndsToPositiveOrsRector;
use Rector\CodeQuality\Rector\Expression\InlineIfToExplicitIfRector;
use Rector\CodingStyle\Rector\String_\SimplifyQuoteEscapeRector;
use Rector\Config\RectorConfig;
use Rector\Configuration\Deprecation\Contract\DeprecatedInterface;
use Rector\Configuration\RectorConfigBuilder;
use Rector\DeadCode\Rector\Cast\RecastingRemovalRector;
use Rector\Php80\Rector\Ternary\GetDebugTypeRector;
use Rector\Php81\Rector\Array_\ArrayToFirstClassCallableRector;
use Rector\Php82\Rector\Class_\ReadOnlyClassRector;
use Rector\TypeDeclaration\Rector\ClassMethod\NarrowObjectReturnTypeRector;
use Rector\TypeDeclaration\Rector\ClassMethod\ReturnNeverTypeRector;

/**
 * The Rector configuration shared by every repository, built on the one the
 * framework already runs.
 *
 * A repository's rector.php starts from it and only adds its own skips:
 *
 *     return Pollora\Harness\Rector\Preset::configure(__DIR__)
 *         ->withSkip([...]);
 *
 * Rector runs with --dry-run in CI: a pull request that leaves a
 * modernisation on the table fails, and `vendor/bin/rector` applies it.
 */
final class Preset
{
    /**
     * Rules the harness never applies, each with its reason.
     *
     * @var list<class-string>
     */
    public const array SKIPPED = [
        // They look equivalent and are not. A WordPress hook callback given as [class, method] is found again by has_action() and
        // remove_action(), a Closure is a new object each time. get_debug_type() of a class name string answers "string". A cast on a value
        // WordPress or a driver returns guards against stubs that are wrong: Throwable::getCode() is a string for a PDOException
        ArrayToFirstClassCallableRector::class,
        GetDebugTypeRector::class,
        RecastingRemovalRector::class,
        // `defined('ABSPATH') || exit;` is the guard every WordPress plugin file starts with (the Plugin Handbook writes it so, and tests read the line:
        // McpConnector's architecture test asserts it in every file). Rector 2.9 turns it into an `if` block, and `defined() || define()` too
        InlineIfToExplicitIfRector::class,
        // Pint writes `! $x`, these rules write `!$x` and double quotes: the two tools would undo each other
        NegatedAndsToPositiveOrsRector::class,
        SimplifyQuoteEscapeRector::class,
        // They change the public API of classes that applications extend (ARCH-09): a readonly class cannot be extended by a
        // mutable one, a narrower return type or a removed parameter breaks an override, a static method turned into an instance one breaks its callers
        ReadOnlyClassRector::class,
        NarrowObjectReturnTypeRector::class,
        ReturnNeverTypeRector::class,
        // A string: recent Rector 2.9 releases deprecate the class, and the older ones this preset accepts still apply it
        'Rector\CodeQuality\Rector\ClassMethod\LocallyCalledStaticMethodToNonStaticRector',
        // Deprecated since Rector 2.9.7 (a public method is called by name, by a trait or by a framework): a string, like the one above, so PHPStan does not read it as a use
        'Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPublicMethodParameterRector',
        // Rector 2.9.5 and rector-laravel 2.7 added them. WordPress code reads $_SERVER on purpose, often before the Laravel container
        // and its Request facade exist (a server variable is read in bootstrap, mu-plugins, a REST callback); and HTTP header names are
        // case-insensitive but tests and clients compare the literal string, so a rewrite of header('x-id') is churn with a risk
        'RectorLaravel\Rector\ArrayDimFetch\ServerVariableToRequestFacadeRector',
        // Applications override `public $timestamps` and `public $incrementing` of a model they extend, and the Laravel 13 attributes
        // that replace them do not exist on the Laravel a package supports; the generic of a relation is written with its @template
        // (`HasOne<TRow, $this>`), and this rule replaces it with the concrete class of the first use
        'RectorLaravel\Rector\Class_\WithoutTimestampsPropertyToWithoutTimestampsAttributeRector',
        'RectorLaravel\Rector\Class_\WithoutIncrementingPropertyToWithoutIncrementingAttributeRector',
        'RectorLaravel\Rector\ClassMethod\AddGenericReturnTypeToRelationsRector',
        'Rector\CodingStyle\Rector\FuncCall\CanonicalHeaderNameRector',
    ];

    /**
     * The rules that move the properties and methods of a model to the attributes and signatures of Laravel 13.
     *
     * They suit an application, which owns its models. A package ships models and traits that applications extend, and reads or overrides
     * `$table`, `$fillable`, `$casts`, `$hidden`, `$appends`, `$timestamps`, `scopeX()`: moving them to attributes breaks an override, and the
     * attributes do not exist on the Laravel releases a package supports. Skipped for every profile but a project.
     *
     * @var list<class-string>
     */
    public const array LIBRARY_SKIPPED = [
        'RectorLaravel\\Rector\\Class_\\TablePropertyToTableAttributeRector',
        'RectorLaravel\\Rector\\Class_\\FillablePropertyToFillableAttributeRector',
        'RectorLaravel\\Rector\\Class_\\GuardedPropertyToGuardedAttributeRector',
        'RectorLaravel\\Rector\\Class_\\EmptyGuardedPropertyToUnguardedAttributeRector',
        'RectorLaravel\\Rector\\Class_\\HiddenPropertyToHiddenAttributeRector',
        'RectorLaravel\\Rector\\Class_\\VisiblePropertyToVisibleAttributeRector',
        'RectorLaravel\\Rector\\Class_\\AppendsPropertyToAppendsAttributeRector',
        'RectorLaravel\\Rector\\Class_\\TouchesPropertyToTouchesAttributeRector',
        'RectorLaravel\\Rector\\Class_\\ConnectionPropertyToConnectionAttributeRector',
        'RectorLaravel\\Rector\\Class_\\DateFormatPropertyToDateFormatAttributeRector',
        'RectorLaravel\\Rector\\Class_\\CollectedByPropertyToCollectedByAttributeRector',
        'RectorLaravel\\Rector\\Class_\\ModelCastsPropertyToCastsMethodRector',
        'RectorLaravel\\Rector\\Class_\\UnifyModelDatesWithCastsRector',
        'RectorLaravel\\Rector\\Class_\\NewEloquentBuilderMethodToUseEloquentBuilderAttributeRector',
        'RectorLaravel\\Rector\\Class_\\NewFactoryMethodToUseFactoryAttributeRector',
        'RectorLaravel\\Rector\\Class_\\RouteKeyMethodToRouteKeyAttributeRector',
        'RectorLaravel\\Rector\\ClassMethod\\MakeModelAttributesAndScopesProtectedRector',
        'RectorLaravel\\Rector\\ClassMethod\\MigrateToSimplifiedAttributeRector',
        'RectorLaravel\\Rector\\ClassMethod\\ScopeNamedClassMethodToScopeAttributedClassMethodRector',
    ];

    /**
     * @param  list<string>  $paths  Relative to $root; src by default: Rector rewrites test fixtures (empties their methods, changes the closures a test is about)
     */
    public static function configure(string $root, ?Profile $profile = null, array $paths = []): RectorConfigBuilder
    {
        $paths = $paths === [] ? ['src'] : $paths;
        $absolute = array_values(array_filter(
            array_map(static fn (string $path): string => rtrim($root, '/').'/'.$path, $paths),
            file_exists(...),
        ));

        $builder = RectorConfig::configure()
            ->withPaths($absolute)
            ->withPreparedSets(
                deadCode: true,
                codeQuality: true,
                codingStyle: true,
                typeDeclarations: true,
                privatization: true,
            )
            ->withPhpSets()
            ->withSkip(self::skips($profile));

        return self::withLaravelSets($builder, $profile);
    }

    /**
     * The skipped rules the installed Rector has: another version may not ship them.
     *
     * @return list<class-string>
     */
    private static function skips(?Profile $profile): array
    {
        $rules = $profile === Profile::Project ? self::SKIPPED : [...self::SKIPPED, ...self::LIBRARY_SKIPPED];

        return array_values(array_filter(
            $rules,
            // Skipping a deprecated rule makes Rector warn: it is in no set any more.
            static fn (string $rule): bool => class_exists($rule) && ! in_array(DeprecatedInterface::class, (array) class_implements($rule), true),
        ));
    }

    /**
     * Adds the Laravel sets when driftingly/rector-laravel is installed: the
     * framework, integration and project profiles install it, the core
     * profile does not (it stays Laravel-free).
     */
    private static function withLaravelSets(RectorConfigBuilder $builder, ?Profile $profile): RectorConfigBuilder
    {
        $sets = 'RectorLaravel\Set\LaravelSetList';

        // Rector 2.9.7 bundles rector-laravel: the sets exist in a repository that has no Laravel, and its rules fail with "Class
        // Illuminate\\Database\\Eloquent\\Model was not found while trying to analyse it". The sets are for code that has Eloquent.
        if ($profile === Profile::Core || ! class_exists($sets) || ! class_exists('Illuminate\Database\Eloquent\Model')) {
            return $builder;
        }

        return $builder->withSets(array_values(array_filter([
            self::constant('RectorLaravel\Set\LaravelLevelSetList', 'UP_TO_LARAVEL_130'),
            self::constant($sets, 'LARAVEL_CODE_QUALITY'),
            self::constant($sets, 'LARAVEL_COLLECTION'),
            self::constant($sets, 'LARAVEL_TYPE_DECLARATIONS'),
        ], static fn (?string $set): bool => $set !== null)));
    }

    private static function constant(string $class, string $name): ?string
    {
        $constant = $class.'::'.$name;

        if (! class_exists($class) || ! defined($constant)) {
            return null;
        }

        $value = constant($constant);

        return is_string($value) ? $value : null;
    }
}
