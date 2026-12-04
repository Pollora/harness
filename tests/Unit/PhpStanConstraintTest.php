<?php

declare(strict_types=1);

// PHPStan 2.4.0 makes Rector 2.8 and 2.9 crash ("array_values(): Argument #1 ($array) must be of type array, null given"),
// and a repository without a lock resolves the newest one: the gates broke everywhere the day it was released.
// To lift once a Rector release runs with it.
it('keeps PHPStan below the release Rector does not run with', function (): void {
    $composer = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/composer.json'), true, flags: JSON_THROW_ON_ERROR);

    expect($composer['require']['phpstan/phpstan'])->toBe('^2.1 <2.4');
});
