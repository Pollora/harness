<?php

declare(strict_types=1);

namespace Pollora\Harness\Surface;

use Attribute;
use FilesystemIterator;
use PhpParser\Error;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PhpToken;
use Pollora\Harness\Architecture\Layers;
use Pollora\Harness\Support\WordPressGuards;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;
use Throwable;

/**
 * Reads the public surface of a repository: what a project built on Pollora
 * relies on beyond PHP signatures, which roave/backward-compatibility-check
 * already covers.
 *
 * - attributes: every attribute class, its targets and constructor parameters
 * - hooks: every hook name Pollora fires (pollora/<module>/<event>)
 * - config: every key of the publishable configuration files
 * - commands: every console command name
 *
 * Each entry is one line, "kind:name" => "description", so a change shows as
 * an entry added, removed or described differently.
 */
final readonly class SurfaceExtractor
{
    /**
     * WordPress functions whose first argument is a key or a name that is not a hook: the object cache, transients,
     * options and their site (multisite) variants. A `pollora/…` string passed to one of them is storage, not an
     * extension point, so it never enters the public surface (CONV-04). Any other call, or none, still counts.
     */
    public const array NOT_HOOK_CALLS = [
        'wp_cache_get', 'wp_cache_set', 'wp_cache_add', 'wp_cache_replace', 'wp_cache_delete', 'wp_cache_incr', 'wp_cache_decr',
        'get_transient', 'set_transient', 'delete_transient',
        'get_site_transient', 'set_site_transient', 'delete_site_transient',
        'get_option', 'update_option', 'add_option', 'delete_option',
        'get_site_option', 'update_site_option', 'add_site_option', 'delete_site_option',
    ];

    /** A hook fired by Pollora: two segments or more after "pollora/", or one written in snake_case. */
    private const string HOOK = '~^pollora/(?:[a-z0-9_-]+/[a-z0-9_/-]+|[a-z0-9]+_[a-z0-9_]+)$~';

    private const array ACTION_CALLS = ['do_action', 'do_action_ref_array', 'do_action_deprecated'];

    private const array FILTER_CALLS = ['apply_filters', 'apply_filters_ref_array', 'apply_filters_deprecated'];

    /** Configuration keys are read this deep; below, a value is an implementation detail. */
    private const int CONFIG_DEPTH = 3;

    private const array TARGETS = [
        Attribute::TARGET_CLASS => 'class',
        Attribute::TARGET_FUNCTION => 'function',
        Attribute::TARGET_METHOD => 'method',
        Attribute::TARGET_PROPERTY => 'property',
        Attribute::TARGET_CLASS_CONSTANT => 'constant',
        Attribute::TARGET_PARAMETER => 'parameter',
    ];

    public function __construct(private string $root) {}

    /**
     * @return array<string, string> Sorted by key
     */
    public function extract(): array
    {
        WordPressGuards::define($this->root);

        $layers = Layers::discover($this->root);

        $surface = [
            ...$this->attributes($layers),
            ...$this->hooks($layers),
            ...$this->config(),
            ...$this->commands($layers),
        ];

        ksort($surface);

        return $surface;
    }

    /**
     * @return array<string, string>
     */
    private function attributes(Layers $layers): array
    {
        $entries = [];

        foreach (array_keys($layers->files) as $class) {
            $reflection = $this->reflect($class);
            $declaration = $reflection?->getAttributes(Attribute::class)[0] ?? null;

            if (! $reflection instanceof ReflectionClass || ! $declaration instanceof ReflectionAttribute || $reflection->isAbstract()) {
                continue;
            }

            $flags = $declaration->getArguments()[0] ?? $declaration->getArguments()['flags'] ?? Attribute::TARGET_ALL;
            $flags = is_int($flags) ? $flags : Attribute::TARGET_ALL;
            $targets = array_values(array_filter(self::TARGETS, static fn (int $target): bool => ($flags & $target) !== 0, ARRAY_FILTER_USE_KEY));

            $entries["attribute:{$class}"] = 'targets '.implode(', ', $targets).(($flags & Attribute::IS_REPEATABLE) !== 0 ? ', repeatable' : '');

            foreach ($reflection->getConstructor()?->getParameters() ?? [] as $parameter) {
                $entries["attribute:{$class}(\${$parameter->getName()})"] = $this->describeParameter($parameter);
            }
        }

        return $entries;
    }

    /**
     * Hook names are read from the code, not from a running WordPress: a
     * string literal that looks like a Pollora hook, wherever it sits (a call,
     * a constant, a hook port). The call it is passed to, when there is one,
     * says whether it is an action or a filter; when that call only stores
     * something under the name (NOT_HOOK_CALLS: cache, transient, option), the
     * string is a key, not a hook, and is skipped.
     *
     * @return array<string, string>
     */
    private function hooks(Layers $layers): array
    {
        $entries = [];

        foreach ($layers->files as $path) {
            $tokens = PhpToken::tokenize((string) file_get_contents($path));
            $meaningful = array_values(array_filter($tokens, static fn (PhpToken $token): bool => ! $token->isIgnorable()));

            foreach ($meaningful as $index => $token) {
                if (! $token->is(T_CONSTANT_ENCAPSED_STRING)) {
                    continue;
                }

                $name = substr($token->text, 1, -1);

                if (preg_match(self::HOOK, $name) !== 1) {
                    continue;
                }

                $call = $index >= 2 && $meaningful[$index - 1]->text === '(' ? strtolower($meaningful[$index - 2]->text) : null;

                // A fully qualified call (\wp_cache_get) is one token with its leading backslash; only the exclusion
                // looks past it, so that the kind of every other hook is read exactly as before.
                if ($call !== null && in_array(ltrim($call, '\\'), self::NOT_HOOK_CALLS, true)) {
                    continue;
                }

                $kind = match (true) {
                    in_array($call, self::ACTION_CALLS, true) => 'action',
                    in_array($call, self::FILTER_CALLS, true) => 'filter',
                    default => 'hook',
                };

                // A name seen once as an action and once as a plain string stays an action.
                $entries["hook:{$name}"] = ($entries["hook:{$name}"] ?? 'hook') === 'hook' ? $kind : $entries["hook:{$name}"];
            }
        }

        return $entries;
    }

    /**
     * @return array<string, string>
     */
    private function config(): array
    {
        $entries = [];

        foreach ($this->configFiles() as $file) {
            try {
                $values = (static fn (string $path): mixed => require $path)($file);
            } catch (Throwable) {
                $values = null;
            }

            $prefix = basename($file, '.php');

            if (! is_array($values)) {
                $entries["config:{$prefix}"] = 'unreadable without the application';

                continue;
            }

            foreach ($this->flatten($values, $prefix, 1) as $key) {
                $entries["config:{$key}"] = 'key';
            }
        }

        return $entries;
    }

    /**
     * Console commands, named the way Laravel and Symfony name them: the
     * #[Signature] or #[AsCommand] attribute, a $defaultName property, a
     * $signature or $name property, or a setName() call in configure().
     *
     * @return array<string, string>
     */
    private function commands(Layers $layers): array
    {
        $entries = [];

        foreach ($layers->files as $path) {
            $source = (string) file_get_contents($path);

            foreach ($this->commandNames($source) as $name) {
                $entries["command:{$name}"] = 'command';
            }
        }

        return $entries;
    }

    /**
     * @return list<string>
     */
    private function commandNames(string $source): array
    {
        $names = [];

        $signatureName = $this->laravelSignatureName($source);

        if ($signatureName !== null) {
            $names[] = $signatureName;
        } elseif (preg_match('/#\[AsCommand\(\s*(?:name:\s*)?[\'"]([^\'"]+)[\'"]/', $source, $match) === 1
            || preg_match('/#\[AsCommand\([^\]]*?\bname:\s*[\'"]([^\'"]+)[\'"]/s', $source, $match) === 1
            || preg_match('/protected\s+(?:\?string\s+|string\s+)?\$(?:signature|name)\s*=\s*[\'"]([a-z][a-z0-9-]*:[^\s\'"{]+)/', $source, $match) === 1
            || preg_match('/(?:public|protected|private)?\s*static\s+(?:\?string\s+|string\s+)?\$defaultName\s*=\s*[\'"]([^\'"|]+)[\'"]/', $source, $match) === 1) {
            $names[] = $match[1];
        }

        // setName() belongs to many classes: only a console command is read.
        if (preg_match('/\bextends\s+\\\\?(?:[\w\\\\]*\\\\)?\w*Command\b|Symfony\\\\Component\\\\Console\\\\Command/', $source) === 1
            && preg_match_all('/->setName\(\s*[\'"]([^\'"]+)[\'"]\s*\)/', $source, $matches) > 0) {
            array_push($names, ...$matches[1]);
        }

        return array_values(array_unique($names));
    }

    /**
     * Laravel sets the signature from its class attribute before parsing the command name.
     * Resolve the attribute name statically so aliases and unrelated Signature attributes
     * are handled without loading Laravel. Only a literal signature's first token is a name.
     */
    private function laravelSignatureName(string $source): ?string
    {
        if (! str_contains($source, '#[') || stripos($source, 'Signature') === false) {
            return null;
        }

        try {
            $ast = (new ParserFactory)->createForNewestSupportedVersion()->parse($source) ?? [];
            $ast = (new NodeTraverser(new NameResolver))->traverse($ast);
        } catch (Error) {
            return null;
        }

        foreach ((new NodeFinder)->findInstanceOf($ast, Class_::class) as $class) {
            foreach ($class->attrGroups as $group) {
                foreach ($group->attrs as $attribute) {
                    if (strcasecmp($attribute->name->toString(), 'Illuminate\\Console\\Attributes\\Signature') !== 0) {
                        continue;
                    }

                    foreach ($attribute->args as $index => $argument) {
                        $isSignature = match ($argument->name?->toString()) {
                            'signature' => true,
                            null => $index === 0,
                            default => false,
                        };

                        if ($isSignature && $argument->value instanceof String_
                            && preg_match('/[^\s]+/', $argument->value->value, $match) === 1) {
                            return $match[0];
                        }
                    }
                }
            }
        }

        return null;
    }

    /**
     * @param  array<mixed>  $values
     * @return list<string>
     */
    private function flatten(array $values, string $prefix, int $depth): array
    {
        $keys = [];

        foreach ($values as $key => $value) {
            if (! is_string($key)) {
                continue;
            }

            $keys[] = "{$prefix}.{$key}";

            if (is_array($value) && ! array_is_list($value) && $depth < self::CONFIG_DEPTH) {
                array_push($keys, ...$this->flatten($value, "{$prefix}.{$key}", $depth + 1));
            }
        }

        return $keys;
    }

    /**
     * The publishable configuration: config/ at the root and the config/
     * directory of each module (src/Media/config in the framework).
     *
     * @return list<string>
     */
    private function configFiles(): array
    {
        $files = glob($this->root.'/config/*.php');
        $files = $files === false ? [] : $files;

        if (is_dir($this->root.'/src')) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root.'/src', FilesystemIterator::SKIP_DOTS));

            foreach ($iterator as $file) {
                if ($file instanceof \SplFileInfo && $file->getExtension() === 'php' && basename($file->getPath()) === 'config') {
                    $files[] = $file->getPathname();
                }
            }
        }

        sort($files);

        return array_values(array_unique($files));
    }

    private function describeParameter(ReflectionParameter $parameter): string
    {
        $type = $parameter->getType();
        $description = $type instanceof \ReflectionType ? (string) $type : 'mixed';

        if ($type instanceof ReflectionNamedType && $type->allowsNull() && ! str_starts_with($description, '?') && $description !== 'mixed' && $description !== 'null') {
            $description = '?'.$description;
        }

        if ($parameter->isVariadic()) {
            return $description.', variadic';
        }

        if (! $parameter->isDefaultValueAvailable()) {
            return $description.', required';
        }

        try {
            $default = $parameter->getDefaultValue();
        } catch (Throwable) {
            return $description.', optional';
        }

        return $description.', optional = '.(is_scalar($default) || $default === null ? var_export($default, true) : get_debug_type($default));
    }

    /**
     * @return ReflectionClass<object>|null
     */
    private function reflect(string $class): ?ReflectionClass
    {
        try {
            return class_exists($class) ? new ReflectionClass($class) : null;
        } catch (Throwable) {
            return null;
        }
    }
}
