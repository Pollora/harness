<?php

declare(strict_types=1);
use Pollora\Harness\Architecture\IlluminateReferences;

/*
 * Harness 0.1.50 gave ARCH-01 every Illuminate namespace an installed package maps, through Pest's toUse(): Pest then
 * read every class of illuminate/database, and one of them uses a trait of illuminate/broadcasting, which a package
 * requiring illuminate/database alone does not install. PHP stopped on "Trait ... not found" before ARCH-01 had a
 * verdict (pollora/block-bindings, pollora/meta). ARCH-01 now reads the names the Domain code writes.
 */

/**
 * Runs the ARCH-01 tests of a project where an installed Illuminate\Database class needs a trait nothing installs.
 *
 * @return array{int, string}
 */
function vendorIlluminateArch(string $order): array
{
    $harness = dirname(__DIR__, 2);
    $root = harnessTempDir();
    $files = [
        'composer.json' => (string) json_encode(['autoload' => ['psr-4' => ['Acme\\Shop\\' => 'src/']]]),
        // On one line, the last before the end, as Composer writes it: pest-plugin-arch evaluates that line to get the loader
        'vendor/autoload.php' => "<?php\n\nreturn (static function () { \$loader = require '{$harness}/vendor/autoload.php'; \$loader->addPsr4('Acme\\\\Shop\\\\', '{$root}/src/'); \$loader->addPsr4('Illuminate\\\\Database\\\\', '{$root}/database/'); return \$loader; })();\n",
        'database/Eloquent/Broadcasted.php' => "<?php\n\nnamespace Illuminate\\Database\\Eloquent;\n\nuse Illuminate\\Broadcasting\\InteractsWithSockets;\n\nclass Broadcasted\n{\n    use InteractsWithSockets;\n}\n",
        'database/Eloquent/Model.php' => "<?php\n\nnamespace Illuminate\\Database\\Eloquent;\n\nclass Model {}\n",
        'src/Domain/Order.php' => $order,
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

it('passes ARCH-01 without reading an installed Illuminate class that cannot load', function (): void {
    [$code, $output] = vendorIlluminateArch("<?php\n\ndeclare(strict_types=1);\n\nnamespace Acme\\Shop\\Domain;\n\nfinal class Order {}\n");

    expect($output)->not->toContain('not found')
        ->and($output)->toContain('2 passed')
        ->and($code)->toBe(0);
});

it('fails ARCH-01 on each Illuminate name a Domain class writes, installed or not', function (): void {
    [$code, $output] = vendorIlluminateArch("<?php\n\ndeclare(strict_types=1);\n\nnamespace Acme\\Shop\\Domain;\n\nuse Illuminate\\Database\\Eloquent\\Model;\n\nfinal class Order\n{\n    public function reference(Model \$model): string\n    {\n        return \\Illuminate\\Support\\Str::upper('a1');\n    }\n}\n");

    expect($output)->not->toContain('not found')
        ->and($output)->toContain("Expecting 'Acme\\Shop\\Domain' not to use 'Illuminate\\Database\\Eloquent\\Model': src/Domain/Order.php:7")
        ->and($output)->toContain("Expecting 'Acme\\Shop\\Domain' not to use 'Illuminate\\Support\\Str': src/Domain/Order.php:13")
        ->and($output)->toContain('1 failed')
        ->and($code)->not->toBe(0);
});

it('reads imports, groups, functions, traits and fully qualified names, never comments, strings or closures', function (): void {
    $source = <<<'PHP'
        <?php

        namespace Acme\Domain;

        use Illuminate\Support\Str;
        use Illuminate\Support\{Arr, Collection as C};
        use function Illuminate\Support\enum_value;
        use Acme\Other;

        // \Illuminate\Nope in a comment
        final class X
        {
            use \Illuminate\Support\Traits\Macroable;

            public function a(): string
            {
                $f = function () use ($y) { return \Illuminate\Support\Facades\DB::x(); };

                return "\Illuminate\Str {$y}";
            }
        }
        PHP;

    expect(IlluminateReferences::in($source))->toBe([
        ['Illuminate\Support\Str', 5],
        ['Illuminate\Support\Arr', 6],
        ['Illuminate\Support\Collection', 6],
        ['Illuminate\Support\enum_value', 7],
        ['Illuminate\Support\Traits\Macroable', 13],
        ['Illuminate\Support\Facades\DB', 17],
    ]);
});

it('reads a qualified Illuminate name only in the global namespace, and the imports of a braced namespace', function (): void {
    expect(IlluminateReferences::in("<?php\n\nnamespace Acme { use Illuminate\\Support\\Str; final class A { public function b(): void { Illuminate\\Support\\Arr::x(); } } }\n"))->toBe([['Illuminate\Support\Str', 3]])
        ->and(IlluminateReferences::in("<?php\n\nIlluminate\\Support\\Arr::x();\n"))->toBe([['Illuminate\Support\Arr', 3]]);
});
