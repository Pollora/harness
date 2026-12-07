<?php

declare(strict_types=1);

// PHPStan 2.4.0 made Rector 2.8 and 2.9.0-2.9.2 crash ("array_values(): Argument #1 ($array) must be of type array, null given").
// Rector 2.9.3 requires PHPStan ^2.4, so the two are bound together: a repository that resolves one cannot end up with the other.
it('requires the PHPStan 2.4 line together with the Rector release that runs with it', function (): void {
    $composer = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/composer.json'), true, flags: JSON_THROW_ON_ERROR);

    expect($composer['require']['phpstan/phpstan'])->toBe('^2.4')
        ->and($composer['require']['rector/rector'])->toBe('^2.9.3')
        // PHPStan 2.4 calls FuncCall::isPartialFunctionApplication(), added in php-parser 5.9
        ->and($composer['require']['nikic/php-parser'])->toBe('^5.9');
});
