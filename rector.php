<?php

declare(strict_types=1);

use Pollora\Harness\Profile;
use Pollora\Harness\Rector\Preset;
use Rector\Php55\Rector\String_\StringClassNameToClassConstantRector;

return Preset::configure(__DIR__, Profile::Core, ['src', 'bin', 'resources'])
    ->withSkip([
        // Fixtures break the rules on purpose: they are what the tests check is reported.
        __DIR__.'/tests/Fixtures',
        // The preset names the sets of an optional package by their strings: as `::class`, PHPStan reads them as hard
        // references, to classes that may be absent or deprecated.
        StringClassNameToClassConstantRector::class => [__DIR__.'/src/Rector/Preset.php'],
    ]);
