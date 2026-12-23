<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Cli;

use EugeneErg\RegularExpression\Integration\PatternCalls;
use EugeneErg\RegularExpression\Integration\Values;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\BinaryOp\Coalesce;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Match_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\StaticPropertyFetch;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Identifier;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\MatchArm;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\VarLikeIdentifier;
use WeakMap;

use function array_key_exists;
use function array_map;
use function array_merge;
use function array_pop;
use function array_slice;
use function array_unique;
use function array_values;
use function count;
use function implode;
use function in_array;
use function is_int;
use function is_string;
use function preg_match;
use function preg_quote;
use function strtolower;
use function vsprintf;

use const PREG_SET_ORDER;

/**
 * What the code alone tells of its values, without a static analyser: literals and what is put together
 * from them, constants of the files read, variables written once, private properties never written, arrays
 * of these, and the classes of new objects and of the fluent calls that make them.
 *
 * @internal
 */
final class SourceValues implements Values
{
    /**
     * Static methods that make an object: class => methods => its class. An object's own methods return
     * another of the same, as fluent ones do.
     */
    private const MAKERS = [
        'Illuminate\\Support\\Facades\\Route' => [['get', 'post', 'put', 'patch', 'delete', 'options', 'any', 'match', 'redirect', 'permanentredirect', 'view', 'fallback'], 'Illuminate\\Routing\\Route'],
        'Illuminate\\Support\\Str' => [['of'], 'Illuminate\\Support\\Stringable'],
        'Symfony\\Component\\Finder\\Finder' => [['create'], 'Symfony\\Component\\Finder\\Finder'],
        'Assert\\Assert' => [['that', 'thatall', 'thatnullor', 'lazy'], 'Assert\\AssertionChain'],
        'Respect\\Validation\\Validator' => [[], 'Respect\\Validation\\Validator'],
        'Respect\\Validation\\ValidatorBuilder' => [[], 'Respect\\Validation\\ValidatorBuilder'],
        'EugeneErg\\Assert\\Assert' => [['that', 'key'], 'EugeneErg\\Assert\\Chain'],
    ];

    private const MAKING_FUNCTIONS = [
        'str' => 'Illuminate\\Support\\Stringable',
        'symfony\\component\\string\\u' => 'Symfony\\Component\\String\\UnicodeString',
        'symfony\\component\\string\\b' => 'Symfony\\Component\\String\\ByteString',
        'assert\\that' => 'Assert\\AssertionChain',
        'assert\\thatall' => 'Assert\\AssertionChain',
        'assert\\thatnullor' => 'Assert\\AssertionChain',
    ];

    private const FLUENT = [
        'Illuminate\\Routing\\Route', 'Illuminate\\Support\\Stringable', 'Symfony\\Component\\Finder\\Finder',
        'Symfony\\Component\\String\\UnicodeString', 'Symfony\\Component\\String\\ByteString', 'Symfony\\Component\\String\\CodePointString',
        'Assert\\AssertionChain', 'Respect\\Validation\\Validator', 'Respect\\Validation\\ValidatorBuilder', 'EugeneErg\\Assert\\Chain',
    ];

    /**
     * the values a pattern can have at most: one built in a loop is not read.
     */
    private const MOST = 32;

    /**
     * the class the code being read is in, for self:: and static::
     */
    private string|null $class = null;

    /**
     * @var list<array{string|null, ClassLike|SourceScope|null}> the classes around, with their properties
     */
    private array $classes = [];

    /**
     * @var list<FunctionLike|SourceScope> the scopes around, read when asked for
     */
    private array $scopes;

    /**
     * @var WeakMap<Expr, array<string, array<mixed>|null>> what the values kept were read as
     */
    private WeakMap $known;

    /**
     * @var list<string> what values not known that preg_quote() is given are supposed to be; none: they are not known
     */
    private array $supposed = [];

    /**
     * @param array<Node> $statements the file
     */
    public function __construct(private readonly SourceIndex $index, array $statements = [])
    {
        $this->scopes = [SourceScope::file($statements)];

        /** @var WeakMap<Expr, array<string, array<mixed>|null>> $known */
        $known = new WeakMap();
        $this->known = $known;
    }

    /**
     * The same values, where one not known that is given to preg_quote() is the next of these texts, which need
     * no quoting: '/^' . preg_quote($name, '/') . ':/' is then known but for the name.
     *
     * @param list<string> $texts
     */
    public function supposing(array $texts): self
    {
        $values = clone $this;
        $values->supposed = $texts;

        /** @var WeakMap<Expr, array<string, array<mixed>|null>> $known */
        $known = new WeakMap();
        $values->known = $known;

        return $values;
    }

    /**
     * The node is being walked into: what follows is read in its scope.
     */
    public function enter(Node $node): void
    {
        if ($node instanceof ClassLike) {
            $this->classes[] = [$this->class, $node];
            $this->class = $node->namespacedName?->toString();
        } elseif ($node instanceof FunctionLike) {
            $this->scopes[] = $node;
        }
    }

    public function leave(Node $node): void
    {
        if ($node instanceof ClassLike) {
            [$this->class] = array_pop($this->classes) ?? [null];
        } elseif ($node instanceof FunctionLike) {
            array_pop($this->scopes);
        }
    }

    public function strings(Expr $expr): array
    {
        $found = match (true) {
            $expr instanceof String_ => [$expr->value],
            $expr instanceof Concat => $this->joined([$this->strings($expr->left), $this->strings($expr->right)]),
            $expr instanceof InterpolatedString => $this->joined(array_map(
                fn (Expr|InterpolatedStringPart $part): array => $part instanceof InterpolatedStringPart ? [$part->value] : $this->strings($part),
                $expr->parts,
            )),
            $expr instanceof Ternary => $this->either([$expr->if ?? $expr->cond, $expr->else]),
            $expr instanceof Coalesce => $this->either([$expr->left, $expr->right]),
            $expr instanceof Match_ => $this->either(array_map(static fn (MatchArm $arm): Expr => $arm->body, $expr->arms)),
            $expr instanceof Assign => $this->strings($expr->expr),
            $expr instanceof FuncCall => $this->called($expr),
            $expr instanceof ArrayDimFetch && $expr->dim !== null => $this->picked($expr->var, $expr->dim),
            default => $this->keptStrings($expr),
        };

        $found = array_values(array_unique($found));

        return count($found) <= self::MOST ? $found : [];
    }

    public function arrays(Expr $expr): array
    {
        if (!$expr instanceof Array_) {
            $place = $this->place($expr);

            return $place === null || $place->how !== SourcePlace::VALUE ? [] : $this->at($place, 'arrays', $this->arrays(...)) ?? [];
        }

        $array = [];
        $next = 0;

        foreach ($expr->items as $item) {
            if ($item->unpack || $item->byRef) {
                return [];
            }

            // a value not known is left out, the others stay at their places
            $keys = match (true) {
                $item->key === null => [$next],
                $item->key instanceof Int_ => [$item->key->value],
                default => $this->strings($item->key),
            };
            $next = isset($keys[0]) && is_int($keys[0]) ? max($next, $keys[0] + 1) : $next;
            $values = $this->strings($item->value);

            if (count($keys) === 1 && count($values) === 1) {
                $array[$keys[0]] = $values[0];
            }
        }

        return [$array];
    }

    public function classes(Expr $expr): array
    {
        if ($expr instanceof New_ && $expr->class instanceof Name) {
            return [$this->resolve($expr->class)];
        }

        if ($expr instanceof Variable && $expr->name === 'this') {
            return $this->class === null ? [] : [$this->class];
        }

        if ($expr instanceof StaticCall && $expr->class instanceof Name && $expr->name instanceof Identifier) {
            [$methods, $made] = self::MAKERS[$this->resolve($expr->class)] ?? [null, ''];

            return $methods === null || $methods !== [] && !in_array($expr->name->toLowerString(), $methods, true) ? [] : [$made];
        }

        if ($expr instanceof FuncCall && $expr->name instanceof Name) {
            $made = self::MAKING_FUNCTIONS[$expr->name->toLowerString()] ?? null;

            return $made === null ? [] : [$made];
        }

        if ($expr instanceof MethodCall) {
            return array_values(array_filter($this->classes($expr->var), static fn (string $class): bool => in_array($class, self::FLUENT, true)));
        }

        // $finder = new Finder(); $finder->name(…)
        $place = $expr instanceof Variable && is_string($expr->name) ? $this->scope()->of($expr->name) : null;

        return $place === null || $place->how !== SourcePlace::VALUE ? [] : $this->at($place, 'classes', $this->classes(...)) ?? [];
    }

    public function resolve(Name $name): string
    {
        return match ($name->toLowerString()) {
            'self', 'static' => $this->class ?? $name->toString(),
            'parent' => $this->class === null ? $name->toString() : $this->index->parent($this->class) ?? $name->toString(),
            default => $name->toString(),
        };
    }

    public function pattern(Expr $expr): string|null
    {
        return null;
    }

    /**
     * The value at a known place of a known array: self::PATTERNS['email'].
     *
     * @return list<string>
     */
    private function picked(Expr $array, Expr $place): array
    {
        $keys = $place instanceof Int_ ? [$place->value] : $this->strings($place);
        $value = count($keys) === 1 ? $this->arrays($array)[0][$keys[0]] ?? null : null;

        return $value === null ? [] : [$value];
    }

    /**
     * The keys of an array that are strings, whatever its values.
     *
     * @return list<string>
     */
    private function keys(Expr $expr): array
    {
        if (!$expr instanceof Array_) {
            $place = $this->place($expr);

            return $place === null || $place->how !== SourcePlace::VALUE ? [] : $this->at($place, 'keys', $this->keys(...)) ?? [];
        }

        $keys = [];

        foreach ($expr->items as $item) {
            $keys = [...$keys, ...$item->key === null ? [] : $this->strings($item->key)];
        }

        return $keys;
    }

    /**
     * Where the value a constant, a variable or a private property keeps is written.
     */
    private function place(Expr $expr): SourcePlace|null
    {
        if ($expr instanceof ClassConstFetch && $expr->class instanceof Name && $expr->name instanceof Identifier) {
            $found = $this->index->classConstant($this->resolve($expr->class), $expr->name->toString());

            return $found === null ? null : new SourcePlace($found[0], class: $found[1]);
        }

        if ($expr instanceof ConstFetch) {
            $namespaced = $expr->name->getAttribute('namespacedName');
            $value = ($namespaced instanceof Name ? $this->index->constant($namespaced->toString()) : null) ?? $this->index->constant($expr->name->toString());

            return $value === null ? null : new SourcePlace($value);
        }

        return match (true) {
            $expr instanceof Variable && is_string($expr->name) => $this->scope()->of($expr->name),
            $expr instanceof PropertyFetch && $expr->var instanceof Variable && $expr->var->name === 'this' && $expr->name instanceof Identifier => $this->properties()?->of($expr->name->toString()),
            $expr instanceof StaticPropertyFetch && $expr->class instanceof Name && $expr->class->isSpecialClassName() && $expr->name instanceof VarLikeIdentifier => $this->properties()?->of($expr->name->toString()),
            default => null,
        };
    }

    /**
     * Reads a value where it is written: self:: is the class it is in, a variable of a closure is of the function
     * around. Read once; one made of itself, as in $a = $a . 'x', has no value known.
     *
     * @template T of array
     *
     * @param string $what the kind of value read
     * @param callable(Expr): T $read
     *
     * @return T|null
     */
    private function at(SourcePlace $place, string $what, callable $read): array|null
    {
        $known = $this->known[$place->value] ?? [];

        if (array_key_exists($what, $known)) {
            /** @var T|null */
            return $known[$what];
        }

        $this->known[$place->value] = [...$known, $what => null];
        $class = $this->class;
        $this->class = $place->class ?? $class;
        $this->scopes[] = $place->scope ?? $this->scope();

        try {
            $value = $read($place->value);
        } finally {
            array_pop($this->scopes);
            $this->class = $class;
        }

        $this->known[$place->value] = [...$this->known[$place->value] ?? [], $what => $value];

        return $value;
    }

    /**
     * @return list<string>
     */
    private function keptStrings(Expr $expr): array
    {
        $place = $this->place($expr);

        return $place === null ? [] : $this->at($place, $place->how, match ($place->how) {
            SourcePlace::EACH => fn (Expr $array): array => array_values($this->arrays($array)[0] ?? []),
            SourcePlace::EACH_KEY => $this->keys(...),
            default => $this->strings(...),
        }) ?? [];
    }

    private function scope(): SourceScope
    {
        $outer = SourceScope::file([]);

        foreach ($this->scopes as $index => $scope) {
            if (!$scope instanceof SourceScope) {
                $scope = SourceScope::function($scope, $outer);
                $this->scopes[$index] = $scope;
            }

            $outer = $scope;
        }

        return $outer;
    }

    private function properties(): SourceScope|null
    {
        $last = count($this->classes) - 1;

        if ($last < 0) {
            return null;
        }

        $scope = $this->classes[$last][1];

        if ($scope instanceof ClassLike) {
            $scope = SourceScope::class($scope);
            $this->classes[$last][1] = $scope;
        }

        return $scope;
    }

    /**
     * What functions that put strings together give of constant ones.
     *
     * @return list<string>
     */
    private function called(FuncCall $call): array
    {
        $function = $call->name;

        if (!$function instanceof Name || $call->isFirstClassCallable()) {
            return [];
        }

        $args = $call->getArgs();

        foreach ($args as $arg) {
            if ($arg->unpack || $arg->name !== null) {
                return [];
            }
        }

        $name = $function->getLast();

        switch (strtolower($name)) {
            case 'preg_quote':
                $strings = $args === [] ? [] : $this->strings($args[0]->value);
                $delimiters = isset($args[1]) ? $this->strings($args[1]->value) : [null];

                if ($strings === [] && $this->supposed !== []) {
                    return [array_shift($this->supposed)];
                }

                return count($delimiters) !== 1 ? [] : array_map(static fn (string $string): string => preg_quote($string, $delimiters[0]), $strings);

            case 'implode':
            case 'join':
                $separators = count($args) === 2 ? $this->strings($args[0]->value) : [];
                $list = count($args) === 2 ? $this->whole($args[1]->value) : null;

                // implode('|', array_map(preg_quote(…), $names)): two of them
                if ($list === null && count($this->supposed) > 1 && isset($args[1]) && PatternCalls::quotes($args[1]->value, $this) !== []) {
                    $list = array_splice($this->supposed, 0, 2);
                }

                return count($separators) !== 1 || $list === null ? [] : [implode($separators[0], $list)];

            case 'sprintf':
                $given = [];

                foreach ($args as $arg) {
                    $strings = $this->strings($arg->value);

                    if (count($strings) !== 1) {
                        return [];
                    }

                    $given[] = $strings[0];
                }

                $format = $given[0] ?? '%';

                // %s only, as many as are given: the rest is not guessed
                return preg_match('{^(?:[^%]|%%|%(?:\\d+\\$)?s)*+$}D', $format) === 1 && preg_match_all('{%%|(%(?:\\d+\\$)?s)}', $format, $places, PREG_SET_ORDER) !== false
                    && count(array_filter($places, static fn (array $place): bool => isset($place[1]))) <= count($given) - 1
                    && !str_contains($format, '$') ? [vsprintf($format, array_slice($given, 1))] : [];

            default:
                return [];
        }
    }

    /**
     * An array all of whose values are known.
     *
     * @return array<int|string, string>|null
     */
    private function whole(Expr $expr): array|null
    {
        if ($expr instanceof Array_) {
            $array = $this->arrays($expr)[0] ?? [];

            return $array !== [] && count($array) === count($expr->items) ? $array : null;
        }

        $place = $this->place($expr);

        // some of the values not known: none, so that a part is not taken for all
        return $place === null || $place->how !== SourcePlace::VALUE ? null : ($this->at($place, 'whole', fn (Expr $value): array => ['whole' => $this->whole($value)])['whole'] ?? null);
    }

    /**
     * @param array<list<string>> $parts
     *
     * @return list<string>
     */
    private function joined(array $parts): array
    {
        $found = [''];

        foreach ($parts as $strings) {
            if ($strings === [] || count($found) * count($strings) > self::MOST) {
                return [];
            }

            $longer = [];

            foreach ($found as $start) {
                foreach ($strings as $string) {
                    $longer[] = $start . $string;
                }
            }

            $found = $longer;
        }

        return $found;
    }

    /**
     * @param array<Expr> $choices
     *
     * @return list<string>
     */
    private function either(array $choices): array
    {
        $found = [];

        foreach ($choices as $choice) {
            // match (…) { default => throw … }: no value
            if ($choice instanceof Expr\Throw_) {
                continue;
            }

            $strings = $this->strings($choice);

            if ($strings === []) {
                return [];
            }

            $found = array_merge($found, $strings);
        }

        return $found;
    }
}
