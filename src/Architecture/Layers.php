<?php

declare(strict_types=1);

namespace Pollora\Harness\Architecture;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Finds the hexagonal layers of a repository from its PSR-4 autoload map.
 *
 * Pollora names its layers by directory: the framework uses Domain,
 * Application, Infrastructure and UI inside each module (src/Hook/Domain),
 * packages such as pollora/ajax use Domain, Application, Port and Adapter at
 * the root. Every directory with one of those names becomes a layer
 * namespace, wherever it sits.
 *
 * A directory named like a layer that itself holds layer directories is a
 * module, not a layer: the framework's `src/Application` (the module that
 * detects the console and debug mode) holds `Application`, `Domain`,
 * `Infrastructure` and `UI`. Read as a layer, everything under it, its
 * Infrastructure included, was held to the rules of the Application layer
 * (ARCH-03). Its own children stay layers.
 */
final readonly class Layers
{
    private const array LAYER_DIRECTORIES = [
        'Domain' => 'domain',
        'Application' => 'application',
        'Infrastructure' => 'infrastructure',
        'Adapter' => 'infrastructure',
        'UI' => 'ui',
    ];

    /** How deep below a PSR-4 root a layer directory may sit (src/Module/Domain is 2). */
    private const int MAX_DEPTH = 3;

    /**
     * @param  list<string>  $roots  The PSR-4 root namespaces, without trailing backslash
     * @param  array<'domain'|'application'|'infrastructure'|'ui', list<string>>  $layers  Layer namespaces by kind
     * @param  array<string, string>  $files  Every PHP file under the PSR-4 roots, by class name
     */
    public function __construct(
        public array $roots,
        public array $layers,
        public array $files,
    ) {}

    public static function discover(string $root): self
    {
        $roots = [];
        $layers = ['domain' => [], 'application' => [], 'infrastructure' => [], 'ui' => []];
        $files = [];

        foreach (self::psr4($root) as $namespace => $directory) {
            $namespace = rtrim($namespace, '\\');
            $roots[] = $namespace;

            $relatives = self::directories($directory);

            foreach ($relatives as $relative) {
                $name = basename($relative);

                if (isset(self::LAYER_DIRECTORIES[$name]) && ! self::holdsLayers($relative, $relatives)) {
                    $layers[self::LAYER_DIRECTORIES[$name]][] = $namespace.'\\'.str_replace('/', '\\', $relative);
                }
            }

            foreach (self::phpFiles($directory) as $relative => $path) {
                $files[$namespace.'\\'.str_replace('/', '\\', substr($relative, 0, -4))] = $path;
            }
        }

        foreach ($layers as $kind => $namespaces) {
            sort($namespaces);
            $layers[$kind] = array_values(array_unique($namespaces));
        }

        ksort($files);

        return new self($roots, $layers, $files);
    }

    /**
     * @return list<string>
     */
    public function of(string $kind): array
    {
        return $this->layers[$kind] ?? [];
    }

    /**
     * The classes of the repository inside a namespace: every file under its PSR-4 roots that declares a type.
     * A template (`*.blade.php`) or a script without a type is not a class.
     *
     * @return list<string>
     */
    public function classesIn(string $namespace): array
    {
        $classes = [];

        foreach ($this->files as $class => $path) {
            if (str_starts_with($class, $namespace.'\\') && ! str_ends_with($path, '.blade.php') && StrictTypes::declaresType((string) file_get_contents($path))) {
                $classes[] = $class;
            }
        }

        return $classes;
    }

    public function isHexagonal(): bool
    {
        return $this->of('domain') !== [];
    }

    /**
     * Whether a directory has a direct child named like a layer, which makes it a module named like one.
     *
     * @param  list<string>  $relatives  Every directory found under the same PSR-4 root
     */
    private static function holdsLayers(string $relative, array $relatives): bool
    {
        foreach ($relatives as $candidate) {
            if (dirname($candidate) === $relative && isset(self::LAYER_DIRECTORIES[basename($candidate)])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The PSR-4 map of composer.json ("autoload" only: tests are not layered).
     *
     * @return array<string, string> Namespace prefix => absolute directory
     */
    private static function psr4(string $root): array
    {
        $composer = is_file(rtrim($root, '/').'/composer.json') ? json_decode((string) file_get_contents(rtrim($root, '/').'/composer.json'), true) : null;
        $autoload = is_array($composer) && is_array($composer['autoload'] ?? null) ? $composer['autoload'] : [];
        $map = is_array($autoload['psr-4'] ?? null) ? $autoload['psr-4'] : [];
        $resolved = [];

        foreach ($map as $namespace => $directories) {
            foreach ((array) $directories as $directory) {
                if (! is_string($directory)) {
                    continue;
                }

                $path = rtrim($root, '/').'/'.trim($directory, '/');

                if (is_string($namespace) && is_dir($path)) {
                    $resolved[$namespace] = $path;
                }
            }
        }

        return $resolved;
    }

    /**
     * @return list<string> Directories relative to $base, up to MAX_DEPTH
     */
    private static function directories(string $base, string $prefix = '', int $depth = 0): array
    {
        if ($depth >= self::MAX_DEPTH) {
            return [];
        }

        $found = [];

        foreach (new FilesystemIterator($base, FilesystemIterator::SKIP_DOTS) as $entry) {
            if (! $entry instanceof \SplFileInfo || ! $entry->isDir()) {
                continue;
            }

            $relative = ltrim($prefix.'/'.$entry->getFilename(), '/');
            $found[] = $relative;
            array_push($found, ...self::directories($entry->getPathname(), $relative, $depth + 1));
        }

        return $found;
    }

    /**
     * @return array<string, string> Relative path => absolute path
     */
    private static function phpFiles(string $base): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                $files[substr($file->getPathname(), strlen(rtrim($base, '/')) + 1)] = $file->getPathname();
            }
        }

        return $files;
    }
}
