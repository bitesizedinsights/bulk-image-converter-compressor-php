<?php

declare(strict_types=1);

/*
 * Generates the marked blocks of llm.txt by reflection of the public API in src/.
 *
 * Usage: php scripts/llm.php [--check] [--dir=PATH]
 *   (no option)  rewrite the generated blocks; text outside the markers is kept byte for byte
 *   --check      write nothing, print the differences and exit 1 when a block is out of date
 *   --dir=PATH   directory holding the llm.txt files (default: the package root)
 *
 * Exit codes: 0 up to date or written, 1 drift (--check), 2 broken or missing markers or another error.
 *
 * Optional scripts/llm.config.php returns ['catalogs' => [block => ['enum' => class, 'file' => name]]]: such an enum
 * is listed case by case in the block of its own file instead of in the "enums" block.
 *
 * This file is identical in all packages. Canonical copy: the apify-create-php-wrapper skill, scripts/llm.php.
 */

namespace LlmTxt;

use Composer\Autoload\ClassLoader;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionEnum;
use ReflectionEnumBackedCase;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use RuntimeException;
use Throwable;
use UnitEnum;

const BLOCKS = ['facts', 'api', 'dto', 'enums', 'config', 'errors'];

final class DocComment
{
    public string $summary = '';

    /** @var array<string, array{type: string, text: string}> */
    public array $params = [];

    /** @var array{type: string, text: string}|null */
    public ?array $return = null;

    /** @var array{type: string, text: string}|null */
    public ?array $var = null;

    /** @var list<array{type: string, text: string}> */
    public array $throws = [];

    /** @var array<string, string> */
    public array $aliases = [];

    public bool $internal = false;

    public function __construct(string|false $comment)
    {
        if ($comment === false) {
            return;
        }

        $body = (string) preg_replace(['~^\s*/\*\*~', '~\*/\s*$~'], '', $comment);
        $description = [];
        $tags = [];

        foreach (preg_split('~\R~', $body) ?: [] as $line) {
            $line = rtrim((string) preg_replace('~^\s*\*( |$)?~', '', $line));

            if (str_starts_with(ltrim($line), '@')) {
                $tags[] = ltrim($line);
            } elseif ($tags !== []) {
                $tags[count($tags) - 1] .= ' '.trim($line);
            } else {
                $description[] = trim($line);
            }
        }

        $paragraphs = preg_split('~\n{2,}~', trim(implode("\n", $description))) ?: [''];
        $this->summary = collapse($paragraphs[0]);

        foreach ($tags as $tag) {
            [$name, $rest] = array_pad(preg_split('~\s+~', trim($tag), 2) ?: [], 2, '');
            $this->add($name, $rest);
        }
    }

    private function add(string $name, string $rest): void
    {
        if ($name === '@internal') {
            $this->internal = true;
        } elseif ($name === '@phpstan-type') {
            [$alias, $type] = array_pad(preg_split('~\s+=?\s*~', $rest, 2) ?: [], 2, '');
            $this->aliases[$alias] = collapse($type);
        } elseif (in_array($name, ['@param', '@return', '@var', '@throws'], true)) {
            [$type, $text] = splitType($rest);

            if ($name === '@param') {
                if (preg_match('~^(?:\.\.\.)?\$(\w+)\s*(.*)$~s', $text, $match) === 1) {
                    $this->params[$match[1]] = ['type' => $type, 'text' => collapse($match[2])];
                }
            } elseif ($name === '@throws') {
                $this->throws[] = ['type' => $type, 'text' => collapse($text)];
            } elseif ($name === '@return') {
                $this->return = ['type' => $type, 'text' => collapse($text)];
            } else {
                $this->var = ['type' => $type, 'text' => collapse($text)];
            }
        }
    }
}

function collapse(string $text): string
{
    $text = (string) preg_replace('~\{@(?:see|link)\s+([^}]+)\}~', '`$1`', $text);

    return trim((string) preg_replace('~\s+~', ' ', $text));
}

/**
 * Splits "type rest" at the first space outside brackets.
 *
 * @return array{string, string}
 */
function splitType(string $text): array
{
    $depth = 0;
    $length = strlen($text);

    for ($i = 0; $i < $length; $i++) {
        $char = $text[$i];

        if (str_contains('<({[', $char)) {
            $depth++;
        } elseif (str_contains('>)}]', $char)) {
            $depth--;
        } elseif ($depth === 0 && ctype_space($char) && ! in_array($text[$i - 1] ?? '', [':', '|', '&'], true)) {
            return [substr($text, 0, $i), trim(substr($text, $i))];
        }
    }

    return [$text, ''];
}

final class Generator
{
    /** @var array<string, mixed> */
    private array $composer;

    private string $namespace;

    /** @var list<ReflectionClass<object>> */
    private array $classes = [];

    /** @var array<string, string> */
    private array $aliases = [];

    /** @var array<string, array{enum: class-string<UnitEnum>, file: string}> */
    private array $catalogs;

    public function __construct(private readonly string $root)
    {
        $composer = json_decode((string) file_get_contents($root.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->composer = $composer;
        $prefixes = $composer['autoload']['psr-4'] ?? [];
        $namespace = array_search('src/', $prefixes, true);

        if (! is_string($namespace)) {
            throw new RuntimeException('composer.json has no PSR-4 prefix for src/');
        }

        $this->namespace = $namespace;
        $config = is_file($root.'/scripts/llm.config.php') ? require $root.'/scripts/llm.config.php' : [];
        $this->catalogs = $config['catalogs'] ?? [];
        $this->discover();
    }

    private function discover(): void
    {
        $directory = new RecursiveDirectoryIterator($this->root.'/src', FilesystemIterator::SKIP_DOTS);
        $names = [];

        foreach (new RecursiveIteratorIterator($directory) as $file) {
            $path = substr($file->getPathname(), strlen($this->root.'/src/'));

            if (str_ends_with($path, '.php') && ! str_starts_with($path, 'Support/')) {
                $names[] = $this->namespace.str_replace('/', '\\', substr($path, 0, -4));
            }
        }

        sort($names, SORT_STRING);

        foreach ($names as $name) {
            if (! class_exists($name) && ! interface_exists($name) && ! enum_exists($name)) {
                throw new RuntimeException("Cannot load {$name}");
            }

            $class = new ReflectionClass($name);
            $doc = new DocComment($class->getDocComment());
            $this->aliases += $doc->aliases;

            if (! $doc->internal) {
                $this->classes[] = $class;
            }
        }
    }

    /**
     * The files to maintain with their blocks.
     *
     * @return array<string, array<string, string>> file => block name => content
     */
    public function files(): array
    {
        $files = ['llm.txt' => []];

        foreach (BLOCKS as $block) {
            $files['llm.txt'][$block] = $this->{$block}();
        }

        foreach ($this->catalogs as $block => $catalog) {
            $files[$catalog['file']][$block] = $this->catalog($catalog['enum']);
        }

        return $files;
    }

    private function kind(ReflectionClass $class): string
    {
        return match (true) {
            $class->isEnum() => 'enums',
            $class->implementsInterface(Throwable::class) => 'errors',
            $class->getName() === $this->namespace.'Config' => 'config',
            str_starts_with($class->getName(), $this->namespace.'DTO\\') => 'dto',
            default => 'api',
        };
    }

    /** @return list<ReflectionClass<object>> */
    private function ofKind(string $kind): array
    {
        return array_values(array_filter($this->classes, fn (ReflectionClass $c): bool => $this->kind($c) === $kind));
    }

    private function facts(): string
    {
        $package = $this->composer['name'];
        $requires = [];

        foreach ($this->composer['require'] as $name => $constraint) {
            $requires[] = ($name === 'php' ? 'PHP' : "`{$name}`")." {$constraint}";
        }

        $namespace = rtrim($this->namespace, '\\');
        $lines = [
            "- Package: `{$package}`",
            "- Install: `composer require {$package}`",
            '- Requires: '.implode(', ', $requires),
            "- Namespace: `{$namespace}`, entry class `{$namespace}\\Client`",
        ];

        foreach ($this->ofKind('config') as $config) {
            foreach ($config->getConstructor()?->getParameters() ?? [] as $parameter) {
                $name = $parameter->getName();

                if (str_ends_with(strtolower($name), 'actorid') && $parameter->isDefaultValueAvailable()) {
                    $actor = $parameter->getDefaultValue();
                    $label = $name === 'actorId' ? 'Actor' : "Actor (`Config::\${$name}`)";
                    $lines[] = "- {$label}: `{$actor}` (https://apify.com/{$actor})";
                }
            }
        }

        return implode("\n", $lines);
    }

    private function api(): string
    {
        $classes = $this->ofKind('api');
        $client = $this->namespace.'Client';
        usort($classes, fn (ReflectionClass $a, ReflectionClass $b): int => [$a->getName() !== $client, $a->getName()]
            <=> [$b->getName() !== $client, $b->getName()]);
        $lines = [];

        foreach ($classes as $class) {
            foreach ($this->properties($class) as $property) {
                $line = "- `{$class->getShortName()}::\${$property['name']}: {$property['type']}`";
                $lines[] = $line.($property['text'] === '' ? '' : " - {$property['text']}");
            }

            foreach ($this->methods($class) as $method) {
                $doc = new DocComment($method->getDocComment());
                $line = "- `{$class->getShortName()}::".$this->signature($method, $doc).'`';
                $line .= $method->isStatic() ? ' (static)' : '';
                $lines[] = $line.($doc->summary === '' ? '' : " - {$doc->summary}");

                foreach ($method->getParameters() as $parameter) {
                    $param = $doc->params[$parameter->getName()] ?? null;

                    if ($param !== null) {
                        $detail = "  - `\${$parameter->getName()}` (`{$this->expand($param['type'])}`)";
                        $lines[] = $detail.($param['text'] === '' ? '' : ": {$param['text']}");
                    }
                }

                if ($doc->return !== null && $doc->return['text'] !== '') {
                    $lines[] = "  - Returns: {$doc->return['text']}";
                }

                if ($doc->throws !== []) {
                    $lines[] = '  - Throws: '.implode('; ', array_map(
                        static fn (array $t): string => "`{$t['type']}`"
                            .($t['text'] === '' ? '' : ' '.rtrim($t['text'], '.')),
                        $doc->throws,
                    ));
                }
            }
        }

        return implode("\n", $lines);
    }

    private function dto(): string
    {
        $lines = [];

        foreach ($this->ofKind('dto') as $class) {
            $doc = new DocComment($class->getDocComment());
            $traits = array_filter([
                $class->isFinal() ? 'final' : '',
                $class->isReadOnly() ? 'readonly' : '',
            ]);
            $line = "- `{$this->relative($class)}`";
            $facts = $traits === [] ? [] : [implode(' ', $traits)];

            foreach ($class->getInterfaceNames() as $interface) {
                $facts[] = $this->shorten($interface);
            }

            $line .= $facts === [] ? '' : ' ('.implode(', ', $facts).')';
            $lines[] = $line.($doc->summary === '' ? '' : " - {$doc->summary}");
            array_push($lines, ...$this->members($class));
        }

        return implode("\n", $lines);
    }

    private function enums(): string
    {
        $lines = [];
        $catalogued = array_column($this->catalogs, 'file', 'enum');

        foreach ($this->ofKind('enums') as $class) {
            $enum = new ReflectionEnum($class->getName());
            $cases = [];

            foreach ($enum->getCases() as $case) {
                $cases[] = $case->getName().($case instanceof ReflectionEnumBackedCase
                    ? ' ('.$this->export($case->getBackingValue()).')'
                    : '');
            }

            $list = isset($catalogued[$class->getName()])
                ? count($cases)." cases, all listed in {$catalogued[$class->getName()]}"
                : implode(', ', $cases);
            $lines[] = "- `{$this->relative($class)}`: {$list}";
            array_push($lines, ...$this->members($class));
        }

        return implode("\n", $lines);
    }

    private function config(): string
    {
        $lines = [];

        foreach ($this->ofKind('config') as $class) {
            $constructor = $class->getConstructor() ?? throw new RuntimeException('Config has no constructor');
            $doc = new DocComment($constructor->getDocComment());
            $signature = substr($this->signature($constructor, $doc), strlen('__construct'));
            $lines[] = "- `{$class->getShortName()}{$signature}`";
            $lines[] = '';
            $lines[] = '| Property | Type | Default | Meaning |';
            $lines[] = '|---|---|---|---|';

            foreach ($constructor->getParameters() as $parameter) {
                $cells = [
                    "`{$parameter->getName()}`",
                    '`'.$this->type($parameter->getType()).'`',
                    $parameter->isDefaultValueAvailable() ? '`'.$this->defaultValue($parameter).'`' : 'required',
                    $doc->params[$parameter->getName()]['text'] ?? '',
                ];
                $lines[] = '| '.implode(' | ', array_map(
                    static fn (string $cell): string => str_replace('|', '\\|', $cell),
                    $cells,
                )).' |';
            }
        }

        return implode("\n", $lines);
    }

    private function errors(): string
    {
        $classes = $this->ofKind('errors');
        $own = array_map(static fn (ReflectionClass $c): string => $c->getName(), $classes);
        $lines = [];
        $walk = function (?string $parent, int $depth) use (&$walk, &$lines, $classes, $own): void {
            foreach ($classes as $class) {
                $base = $class->getParentClass();
                $base = $base === false ? null : $base->getName();

                if ($parent === null ? in_array($base, $own, true) : $base !== $parent) {
                    continue;
                }

                $doc = new DocComment($class->getDocComment());
                $indent = str_repeat('  ', $depth);
                $line = $indent.'- `'.($depth === 0 ? $class->getName() : $class->getShortName()).'`';
                $line .= $depth === 0 && $base !== null ? " (extends `{$base}`)" : '';
                $properties = $this->properties($class);
                $line .= $properties === [] ? '' : ' - properties: '.implode(', ', array_map(
                    static fn (array $p): string => "`{$p['name']}: {$p['type']}`",
                    $properties,
                ));
                $lines[] = $line.($doc->summary === '' ? '' : ($properties === [] ? ' - ' : '. ').$doc->summary);
                $walk($class->getName(), $depth + 1);
            }
        };
        $walk(null, 0);

        return implode("\n", $lines);
    }

    /** @param  class-string<UnitEnum>  $enum */
    private function catalog(string $enum): string
    {
        $lines = [];

        foreach ($enum::cases() as $case) {
            $columns = ['`'.$case->name.'`'.(isset($case->value) ? ' ('.$this->export($case->value).')' : '')];

            foreach (['label', 'language', 'collectors'] as $method) {
                if (method_exists($case, $method)) {
                    $value = $case->{$method}();
                    $values = array_map(
                        static fn (mixed $v): string => (string) ($v instanceof UnitEnum ? $v->value ?? $v->name : $v),
                        is_array($value) ? $value : [$value],
                    );
                    $columns[] = "{$method}: ".implode(', ', $values);
                }
            }

            $lines[] = '- '.implode('; ', $columns);
        }

        return implode("\n", $lines);
    }

    /**
     * Public methods declared by the class itself, in declaration order.
     *
     * @param  ReflectionClass<object>  $class
     * @return list<ReflectionMethod>
     */
    private function methods(ReflectionClass $class): array
    {
        $methods = [];

        foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->getDeclaringClass()->getName() !== $class->getName()
                || $method->getFileName() !== $class->getFileName()
                || (str_starts_with($method->getName(), '__') && ! $method->isConstructor())
                || ($class->isEnum() && in_array($method->getName(), ['cases', 'from', 'tryFrom'], true))
                || (new DocComment($method->getDocComment()))->internal) {
                continue;
            }

            $methods[] = $method;
        }

        return $methods;
    }

    /**
     * @param  ReflectionClass<object>  $class
     * @return list<array{name: string, type: string, text: string}>
     */
    private function properties(ReflectionClass $class): array
    {
        $constructor = new DocComment($class->getConstructor()?->getDocComment() ?? false);
        $properties = [];

        foreach ($class->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->getDeclaringClass()->getName() !== $class->getName() || $property->isStatic()
                || ($class->isEnum() && in_array($property->getName(), ['name', 'value'], true))) {
                continue;
            }

            $own = new DocComment($property->getDocComment());

            if ($own->internal) {
                continue;
            }

            $tag = $own->var ?? ($property->isPromoted() ? $constructor->params[$property->getName()] ?? null : null);
            $properties[] = [
                'name' => $property->getName(),
                'type' => $tag === null ? $this->type($property->getType()) : $this->expand($tag['type']),
                'text' => $tag !== null && $tag['text'] !== '' ? $tag['text'] : $own->summary,
            ];
        }

        return $properties;
    }

    /**
     * @param  ReflectionClass<object>  $class
     * @return list<string>
     */
    private function members(ReflectionClass $class): array
    {
        $lines = [];

        foreach ($class->getReflectionConstants() as $constant) {
            if ($constant->isPublic() && ! $constant->isEnumCase()
                && $constant->getDeclaringClass()->getName() === $class->getName()) {
                $lines[] = "  - Constant `{$constant->getName()}`";
            }
        }

        $properties = $this->properties($class);

        if ($properties !== []) {
            $lines[] = '  - Properties: '.implode(', ', array_map(
                static fn (array $p): string => "`{$p['name']}: {$p['type']}`",
                $properties,
            ));

            foreach ($properties as $property) {
                if ($property['text'] !== '') {
                    $lines[] = "    - `{$property['name']}`: {$property['text']}";
                }
            }
        }

        $plain = [];
        $described = [];

        foreach ($this->methods($class) as $method) {
            // The constructor repeats the properties; jsonSerialize() is implied by JsonSerializable.
            if ($method->isConstructor() || $method->getName() === 'jsonSerialize') {
                continue;
            }

            $doc = new DocComment($method->getDocComment());
            $signature = '`'.($method->isStatic() ? 'static ' : '').$this->signature($method, $doc).'`';

            if ($doc->summary === '') {
                $plain[] = $signature;
            } else {
                $described[] = "  - {$signature} - {$doc->summary}";
            }
        }

        if ($plain !== []) {
            $lines[] = '  - Methods: '.implode(', ', $plain);
        }

        return [...$lines, ...$described];
    }

    private function signature(ReflectionMethod $method, DocComment $doc): string
    {
        $parameters = [];

        foreach ($method->getParameters() as $parameter) {
            $text = trim($this->type($parameter->getType()).' ');
            $text .= ' '.($parameter->isPassedByReference() ? '&' : '').($parameter->isVariadic() ? '...' : '');
            $text .= '$'.$parameter->getName();

            if ($parameter->isDefaultValueAvailable()) {
                $text .= ' = '.$this->defaultValue($parameter);
            }

            $parameters[] = ltrim($text);
        }

        $signature = $method->getName().'('.implode(', ', $parameters).')';

        if ($method->isConstructor()) {
            return $signature;
        }

        $return = $doc->return === null ? $this->type($method->getReturnType()) : $this->expand($doc->return['type']);

        return $return === '' ? $signature : "{$signature}: {$return}";
    }

    private function defaultValue(ReflectionParameter $parameter): string
    {
        if ($parameter->isDefaultValueConstant()) {
            $name = (string) $parameter->getDefaultValueConstantName();

            // Class constants are resolved (they may be private); enum cases and global constants keep their name.
            $value = $parameter->getDefaultValue();

            if ($value instanceof UnitEnum) {
                return $this->shorten($value::class).'::'.$value->name;
            }

            return str_contains($name, '::') ? $this->export($value) : $name;
        }

        return $this->export($parameter->getDefaultValue());
    }

    private function export(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            $value === [] => '[]',
            $value instanceof UnitEnum => $this->shorten($value::class).'::'.$value->name,
            is_object($value) => 'new '.$this->shorten($value::class),
            is_array($value) => '['.implode(', ', array_map($this->export(...), $value)).']',
            is_string($value) => "'".addcslashes($value, "'\\")."'",
            default => var_export($value, true),
        };
    }

    private function type(mixed $type): string
    {
        if ($type === null) {
            return '';
        }

        if ($type instanceof ReflectionNamedType) {
            $name = $this->shorten($type->getName());
            $nullable = $type->allowsNull() && ! in_array($name, ['mixed', 'null'], true);

            return ($nullable ? '?' : '').$name;
        }

        return (string) preg_replace_callback(
            '~[A-Za-z_][A-Za-z0-9_\\\\]*~',
            fn (array $match): string => $this->shorten($match[0]),
            (string) $type,
        );
    }

    private function shorten(string $name): string
    {
        if (! str_starts_with($name, $this->namespace)) {
            return $name;
        }

        return substr($name, (int) strrpos($name, '\\') + 1);
    }

    /** The class name below the package namespace, without the DTO\ prefix. */
    private function relative(ReflectionClass $class): string
    {
        $name = substr($class->getName(), strlen($this->namespace));

        return str_starts_with($name, 'DTO\\') ? substr($name, 4) : $name;
    }

    /** Replaces `@phpstan-type` aliases by their definition. */
    private function expand(string $type): string
    {
        foreach ($this->aliases as $alias => $definition) {
            $type = (string) preg_replace_callback(
                '~(?<![\w\\\\])'.preg_quote($alias, '~').'(?![\w\\\\:])~',
                static fn (): string => $definition,
                $type,
            );
        }

        return $type;
    }
}

/**
 * Replaces the content of every expected block. Each must appear exactly once as
 * "<!-- llm:generated name -->" ... "<!-- llm:end name -->", each marker alone on its line.
 *
 * @param  array<string, string>  $blocks
 * @return array{string, array<string, array{string, string}>} new text and the changed blocks (old, new)
 */
function splice(string $text, array $blocks, string $file): array
{
    $output = [];
    $changed = [];
    $seen = [];
    $open = null;
    $old = [];

    foreach (explode("\n", $text) as $number => $line) {
        $where = "{$file} line ".($number + 1);

        if (! str_contains($line, '<!-- llm:')) {
            if ($open === null) {
                $output[] = $line;
            } else {
                $old[] = $line;
            }

            continue;
        }

        if (preg_match('~^<!-- llm:(generated|end) ([a-z-]+) -->$~', rtrim($line, "\r"), $match) !== 1) {
            throw new RuntimeException("{$where}: malformed marker: {$line}");
        }

        [, $type, $name] = $match;

        if (! array_key_exists($name, $blocks)) {
            throw new RuntimeException("{$where}: unknown block '{$name}'");
        }

        if ($type === 'generated') {
            if ($open !== null) {
                throw new RuntimeException("{$where}: block '{$name}' starts inside block '{$open}'");
            }

            if (isset($seen[$name])) {
                throw new RuntimeException("{$where}: block '{$name}' appears twice");
            }

            $open = $name;
            $seen[$name] = true;
            $old = [];
            $output[] = $line;

            continue;
        }

        if ($open !== $name) {
            throw new RuntimeException("{$where}: end marker of '{$name}' without its start marker");
        }

        $before = implode("\n", $old);

        if ($before !== $blocks[$name]) {
            $changed[$name] = [$before, $blocks[$name]];
        }

        if ($blocks[$name] !== '') {
            $output[] = $blocks[$name];
        }

        $output[] = $line;
        $open = null;
    }

    if ($open !== null) {
        throw new RuntimeException("{$file}: block '{$open}' has no end marker");
    }

    $missing = array_diff(array_keys($blocks), array_keys($seen));

    if ($missing !== []) {
        throw new RuntimeException("{$file}: missing markers for block(s): ".implode(', ', $missing));
    }

    return [implode("\n", $output), $changed];
}

/** The lines that differ: "-" only in the file, "+" only in the generated text. */
function diff(string $old, string $new): string
{
    $old = explode("\n", $old);
    $new = explode("\n", $new);
    $lines = [
        ...array_map(static fn (string $l): string => "- {$l}", array_values(array_diff($old, $new))),
        ...array_map(static fn (string $l): string => "+ {$l}", array_values(array_diff($new, $old))),
    ];

    return $lines === [] ? '(same lines, different order or count)' : implode("\n", $lines);
}

/** @param  list<string>  $arguments */
function main(array $arguments): int
{
    $root = dirname(__DIR__);
    $directory = $root;
    $check = false;

    foreach ($arguments as $argument) {
        if ($argument === '--check') {
            $check = true;
        } elseif (str_starts_with($argument, '--dir=')) {
            $directory = substr($argument, 6);
        } else {
            fwrite(STDERR, "Unknown argument: {$argument}\nUsage: php scripts/llm.php [--check] [--dir=PATH]\n");

            return 2;
        }
    }

    try {
        require_once $root.'/vendor/autoload.php';

        if (! class_exists(ClassLoader::class)) {
            throw new RuntimeException('Run composer install first');
        }

        $results = [];

        // All files are checked before the first one is written.
        foreach ((new Generator($root))->files() as $file => $blocks) {
            if (! is_file("{$directory}/{$file}")) {
                throw new RuntimeException("{$file} does not exist");
            }

            $results[$file] = splice((string) file_get_contents("{$directory}/{$file}"), $blocks, $file);
        }
    } catch (Throwable $e) {
        fwrite(STDERR, "llm.php: {$e->getMessage()}\n");

        return 2;
    }

    $drift = false;

    foreach ($results as $file => [$text, $changed]) {
        if ($changed === []) {
            continue;
        }

        if (! $check) {
            file_put_contents("{$directory}/{$file}", $text);
            fwrite(STDOUT, "{$file}: updated ".implode(', ', array_keys($changed))."\n");

            continue;
        }

        $drift = true;

        foreach ($changed as $name => [$old, $new]) {
            fwrite(STDERR, "{$file}: block '{$name}' is out of date\n".diff($old, $new)."\n");
        }
    }

    if ($drift) {
        fwrite(STDERR, "Run `composer llm` and commit the result.\n");

        return 1;
    }

    return 0;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    exit(main(array_slice($argv, 1)));
}
