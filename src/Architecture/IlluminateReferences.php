<?php

declare(strict_types=1);

namespace Pollora\Harness\Architecture;

/**
 * Finds the Illuminate names a PHP source refers to, from its tokens (ARCH-01).
 *
 * ARCH-01 used to hand every Illuminate namespace to Pest's toUse(), which builds the dependency side by reading
 * every class of that namespace under vendor/. With the split illuminate/* packages, one of those classes can need
 * a package that is not installed (Illuminate\Database\Eloquent\BroadcastableModelEventOccurred uses a trait of
 * illuminate/broadcasting): PHP stops on a fatal error before the rule has a verdict. Reading the names the Domain
 * code itself writes needs neither the autoloader nor the vendor files, and sees Illuminate however Laravel is
 * installed, or when it is not installed at all.
 *
 * A reference is an import (`use Illuminate\…`, a group, a function or a constant), a fully qualified name
 * (`\Illuminate\…`) or a qualified name read as Illuminate (`Illuminate\…` in the global namespace). Comments and
 * strings are not references.
 */
final class IlluminateReferences
{
    /**
     * The Illuminate names the source refers to, with the line of each.
     *
     * @return list<array{string, int}>
     */
    public static function in(string $source): array
    {
        $tokens = token_get_all($source);
        $count = count($tokens);
        $namespace = '';
        $depth = 0;
        $importDepth = 0;
        $found = [];

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            $id = is_array($token) ? $token[0] : $token;

            if (in_array($id, ['{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
                $depth++;

                continue;
            }

            if ($id === '}') {
                $depth--;

                continue;
            }

            if (! is_array($token)) {
                continue;
            }

            [, $text, $line] = $token;

            if ($id === T_NAMESPACE) {
                [$namespace, $i] = self::readNamespace($tokens, $i);

                if (($tokens[$i] ?? null) === '{') {
                    $depth++;
                }

                $importDepth = $depth;

                continue;
            }

            // Only a `use` at the level of the namespace imports: in a class body it uses a trait, after a closure it binds variables
            if ($id === T_USE && $depth === $importDepth && self::nextSignificant($tokens, $i + 1) !== '(') {
                [$names, $i] = self::readImport($tokens, $i);

                foreach ($names as $name) {
                    if (self::isIlluminate($name)) {
                        $found[] = [$name, $line];
                    }
                }

                continue;
            }

            $name = match ($id) {
                T_NAME_FULLY_QUALIFIED => substr($text, 1),
                T_NAME_QUALIFIED => $namespace === '' ? $text : null,
                default => null,
            };

            if ($name !== null && self::isIlluminate($name)) {
                $found[] = [$name, $line];
            }
        }

        return $found;
    }

    /**
     * One line per Illuminate reference of the given classes: `Expecting '<label>' not to use '<name>': <file>:<line>`.
     *
     * @param  list<string>  $classes  The classes to read, from the files of $layers
     * @return list<string>
     */
    public static function problems(Layers $layers, string $label, array $classes, string $root): array
    {
        $problems = [];

        foreach ($classes as $class) {
            $path = $layers->files[$class] ?? null;

            if ($path === null || ! is_file($path)) {
                continue;
            }

            $relative = $root !== '' && str_starts_with($path, rtrim($root, '/').'/') ? substr($path, strlen(rtrim($root, '/')) + 1) : $path;

            foreach (self::in((string) file_get_contents($path)) as [$name, $line]) {
                $problems[] = "Expecting '{$label}' not to use '{$name}': {$relative}:{$line}";
            }
        }

        return $problems;
    }

    private static function isIlluminate(string $name): bool
    {
        return $name === 'Illuminate' || str_starts_with($name, 'Illuminate\\');
    }

    /**
     * The next token that is neither blank nor a comment.
     *
     * @param  list<array{int, string, int}|string>  $tokens
     * @return array{int, string, int}|string|null
     */
    private static function nextSignificant(array $tokens, int $from): array|string|null
    {
        for ($i = $from, $count = count($tokens); $i < $count; $i++) {
            if (is_array($tokens[$i]) && in_array($tokens[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return $tokens[$i];
        }

        return null;
    }

    /**
     * @param  list<array{int, string, int}|string>  $tokens
     * @return array{string, int} The namespace, the position of its last token
     */
    private static function readNamespace(array $tokens, int $position): array
    {
        $name = '';
        $i = $position + 1;

        for ($count = count($tokens); $i < $count; $i++) {
            $token = $tokens[$i];

            if (is_array($token) && in_array($token[0], [T_STRING, T_NAME_QUALIFIED], true)) {
                $name .= $token[1];

                continue;
            }

            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            break;
        }

        return [$name, $i];
    }

    /**
     * @param  list<array{int, string, int}|string>  $tokens
     * @return array{list<string>, int} The full names imported, the position of the closing `;`
     */
    private static function readImport(array $tokens, int $position): array
    {
        $statement = '';
        $i = $position + 1;

        for ($count = count($tokens); $i < $count; $i++) {
            $token = $tokens[$i];

            if ($token === ';') {
                break;
            }

            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $statement .= is_array($token) ? (in_array($token[0], [T_AS, T_FUNCTION, T_CONST], true) ? ' '.$token[1].' ' : $token[1]) : $token;
        }

        $statement = (string) preg_replace('/^\s*(function|const)\s+/i', '', trim($statement));
        $prefix = '';
        $list = $statement;

        if (preg_match('/^(?<prefix>[^{]*)\{(?<list>.*)\}$/s', $statement, $group) === 1) {
            $prefix = $group['prefix'];
            $list = $group['list'];
        }

        $names = [];

        foreach (explode(',', $list) as $item) {
            $item = (string) preg_replace('/^\s*(function|const)\s+/i', '', trim($item));
            $parts = preg_split('/\s+as\s+/i', $item);
            $full = ltrim($prefix.trim((string) ($parts[0] ?? '')), '\\');

            if ($full !== '') {
                $names[] = $full;
            }
        }

        return [$names, $i];
    }
}
