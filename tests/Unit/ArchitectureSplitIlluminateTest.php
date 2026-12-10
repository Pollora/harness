<?php

declare(strict_types=1);

/*
 * ARCH-01 named `Illuminate` alone, and Pest resolves a namespace through the PSR-4 prefixes Composer registered: with
 * the split illuminate/* packages (illuminate/support maps `Illuminate\Support\`), nothing was found under
 * `Illuminate`, and a Domain class importing Illuminate\Support\Str passed.
 */

/**
 * Runs the ARCH-01 test of a project whose Domain imports Illuminate\Support\Str, mapped under the given prefix.
 *
 * @return array{int, string}
 */
function splitIlluminateArch(string $prefix): array
{
    $harness = dirname(__DIR__, 2);
    $root = harnessTempDir();
    $directory = $prefix === 'Illuminate\\' ? 'laravel/Support' : 'laravel';
    $files = [
        'composer.json' => (string) json_encode(['autoload' => ['psr-4' => ['Acme\\Shop\\' => 'src/']]]),
        // On one line, the last before the end, as Composer writes it: pest-plugin-arch evaluates that line to get the loader
        'vendor/autoload.php' => "<?php\n\nreturn (static function () { \$loader = require '{$harness}/vendor/autoload.php'; \$loader->addPsr4('Acme\\\\Shop\\\\', '{$root}/src/'); \$loader->addPsr4(".var_export($prefix, true).", '{$root}/laravel/'); return \$loader; })();\n",
        $directory.'/Str.php' => "<?php\n\nnamespace Illuminate\\Support;\n\nclass Str\n{\n    public static function upper(string \$value): string\n    {\n        return strtoupper(\$value);\n    }\n}\n",
        'src/Domain/Order.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace Acme\\Shop\\Domain;\n\nuse Illuminate\\Support\\Str;\n\nfinal class Order\n{\n    public function reference(): string\n    {\n        return Str::upper('a1');\n    }\n}\n",
        'src/Infrastructure/Database.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace Acme\\Shop\\Infrastructure;\n\nfinal class Database {}\n",
        'tests/Arch.php' => "<?php\n\ndeclare(strict_types=1);\n\nPollora\\Harness\\Pest\\Architecture::for(dirname(__DIR__))->register();\n",
        'phpunit.xml' => '<phpunit cacheDirectory=".phpunit.cache"><testsuites><testsuite name="Arch"><file>tests/Arch.php</file></testsuite></testsuites></phpunit>',
    ];

    foreach ($files as $path => $contents) {
        if (! is_dir(dirname($root.'/'.$path))) {
            mkdir(dirname($root.'/'.$path), 0o755, true);
        }

        file_put_contents($root.'/'.$path, $contents);
    }

    // Pest takes its root from where its binary is (see ArchitectureExemptionTest): a copy makes the project its own root
    mkdir($root.'/vendor/pestphp/pest/bin', 0o755, true);
    copy($harness.'/vendor/pestphp/pest/bin/pest', $root.'/vendor/pestphp/pest/bin/pest');

    $process = proc_open([PHP_BINARY, $root.'/vendor/pestphp/pest/bin/pest', 'tests/Arch.php', '--colors=never', '--filter=ARCH-01'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, [...getenv(), 'COLUMNS' => '200']);
    $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), (string) $output];
}

it('fails ARCH-01 on a Domain class importing Illuminate, whichever Laravel package maps it', function (string $prefix): void {
    [$code, $output] = splitIlluminateArch($prefix);

    expect($code)->not->toBe(0)
        ->and($output)->toContain('ARCH-01 Acme\\Shop\\Domain stays independent')
        ->and($output)->toContain("Expecting 'Acme\\Shop\\Domain' not to use 'Illuminate")
        ->and($output)->toContain('1 failed');
})->with([
    'laravel/framework (Illuminate\\)' => ['Illuminate\\'],
    'illuminate/support (Illuminate\\Support\\)' => ['Illuminate\\Support\\'],
]);
