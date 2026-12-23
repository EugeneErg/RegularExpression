<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Integration;

use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use InvalidArgumentException;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Attribute;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;

use function array_filter;
use function array_keys;
use function array_map;
use function array_merge;
use function array_values;
use function count;
use function in_array;
use function is_int;
use function is_string;
use function ltrim;
use function preg_match;
use function sprintf;
use function strlen;
use function strrchr;
use function strtolower;

use const ARRAY_FILTER_USE_KEY;
use const PREG_SET_ORDER;
use const PREG_UNMATCHED_AS_NULL;

/**
 * The calls that are given a pattern: preg_*(), filter_var() and RegexIterator of PHP; composer/pcre,
 * nette/utils, spatie/regex, the strings of Laravel and Symfony, Symfony's Finder, the assertions of PHPUnit,
 * Pest, webmozart/assert, beberlei/assert and Respect\Validation; and the calls of the project's own it names.
 * The libraries need not be installed: classes are known by their names.
 *
 * @internal
 */
final class PatternCalls
{
    private const PREG = ['preg_match', 'preg_match_all', 'preg_replace', 'preg_replace_callback', 'preg_split', 'preg_grep', 'preg_filter', 'preg_replace_callback_array'];

    /**
     * Static methods: class => method => where the pattern is and its name.
     */
    private const STATIC = [
        'composer\\pcre\\preg' => self::COMPOSER,
        'composer\\pcre\\regex' => self::COMPOSER,
        'nette\\utils\\strings' => ['match' => [1, 'pattern'], 'matchall' => [1, 'pattern'], 'split' => [1, 'pattern'], 'replace' => [1, 'pattern']],
        'spatie\\regex\\regex' => ['match' => [0, 'pattern'], 'matchall' => [0, 'pattern'], 'replace' => [0, 'pattern']],
        'illuminate\\support\\str' => ['match' => [0, 'pattern'], 'matchall' => [0, 'pattern'], 'ismatch' => [0, 'pattern'], 'replacematches' => [0, 'pattern']],
        'webmozart\\assert\\assert' => self::ASSERTIONS,
        'assert\\assertion' => self::ASSERTIONS,
        'respect\\validation\\validator' => ['regex' => [0, 'regex']],
        'respect\\validation\\validatorbuilder' => ['regex' => [0, 'regex']],
        'phpunit\\framework\\assert' => self::PHPUNIT,
        'phpunit\\framework\\testcase' => self::PHPUNIT,
    ];

    /**
     * Methods of objects.
     */
    private const METHODS = [
        'illuminate\\support\\stringable' => [
            'match' => [0, 'pattern'], 'matchall' => [0, 'pattern'], 'ismatch' => [0, 'pattern'], 'test' => [0, 'pattern'],
            'replacematches' => [0, 'pattern'], 'split' => [0, 'pattern'],
        ],
        'symfony\\component\\string\\unicodestring' => self::SYMFONY_STRING,
        'symfony\\component\\string\\codepointstring' => self::SYMFONY_STRING,
        'symfony\\component\\string\\bytestring' => self::SYMFONY_STRING,
        'symfony\\component\\string\\abstractstring' => self::SYMFONY_STRING,
        'symfony\\component\\string\\abstractunicodestring' => self::SYMFONY_STRING,
        'symfony\\component\\finder\\finder' => [
            'name' => [0, 'patterns'], 'notname' => [0, 'patterns'], 'path' => [0, 'patterns'], 'notpath' => [0, 'patterns'],
            'contains' => [0, 'patterns'], 'notcontains' => [0, 'patterns'],
        ],
        'assert\\assertionchain' => ['regex' => [0, 'pattern'], 'notregex' => [0, 'pattern']],
        'assert\\lazyassertion' => ['regex' => [0, 'pattern'], 'notregex' => [0, 'pattern']],
        'respect\\validation\\validator' => ['regex' => [0, 'regex']],
        'respect\\validation\\validatorbuilder' => ['regex' => [0, 'regex']],
    ];

    private const CONSTRUCTORS = [
        'regexiterator' => [1, 'pattern'],
        'recursiveregexiterator' => [1, 'pattern'],
        'respect\\validation\\rules\\regex' => [0, 'regex'],
        'respect\\validation\\validators\\regex' => [0, 'regex'],
    ];

    private const COMPOSER = [
        'match' => [0, 'pattern'], 'matchstrictgroups' => [0, 'pattern'], 'matchwithoffsets' => [0, 'pattern'],
        'matchall' => [0, 'pattern'], 'matchallstrictgroups' => [0, 'pattern'], 'matchallwithoffsets' => [0, 'pattern'],
        'ismatch' => [0, 'pattern'], 'ismatchstrictgroups' => [0, 'pattern'], 'ismatchwithoffsets' => [0, 'pattern'],
        'ismatchall' => [0, 'pattern'], 'ismatchallstrictgroups' => [0, 'pattern'], 'ismatchallwithoffsets' => [0, 'pattern'],
        'replace' => [0, 'pattern'], 'replacecallback' => [0, 'pattern'], 'replacecallbackstrictgroups' => [0, 'pattern'],
        'replacecallbackarray' => [0, 'pattern'], 'split' => [0, 'pattern'], 'splitwithoffsets' => [0, 'pattern'], 'grep' => [0, 'pattern'],
    ];

    private const ASSERTIONS = [
        'regex' => [1, 'pattern'], 'notregex' => [1, 'pattern'], 'nullorregex' => [1, 'pattern'], 'nullornotregex' => [1, 'pattern'],
        'allregex' => [1, 'pattern'], 'allnotregex' => [1, 'pattern'], 'allnullorregex' => [1, 'pattern'], 'allnullornotregex' => [1, 'pattern'],
    ];

    private const SYMFONY_STRING = ['match' => [0, 'regexp'], 'replacematches' => [0, 'fromRegexp']];

    /**
     * PHPUnit's own names, taken on $this, self, static and parent whatever the class.
     */
    private const PHPUNIT = [
        'assertmatchesregularexpression' => [0, 'pattern'],
        'assertdoesnotmatchregularexpression' => [0, 'pattern'],
        'matchesregularexpression' => [0, 'pattern'],
        'assertregexp' => [0, 'pattern'],
        'assertnotregexp' => [0, 'pattern'],
        'expectoutputregex' => [0, 'expectedRegex'],
        'expectexceptionmessagematches' => [0, 'regularExpression'],
        'expectexceptionmessageregexp' => [0, 'regularExpression'],
        'expectuserdeprecationmessagematches' => [0, 'expectedUserDeprecationMessageRegularExpression'],
    ];

    /**
     * Nette's utf8: true adds the modifier u: where it is.
     */
    private const NETTE_UTF8 = ['match' => 5, 'matchall' => 6, 'split' => 5, 'replace' => 6];

    /**
     * @var array<string, int> the project's functions, by lowercased name => the place of the pattern
     */
    private array $functions = [];

    /**
     * @var array<string, array<string, int>> its methods: class => method => the place of the pattern
     */
    private array $methods = [];

    /**
     * @param list<string> $own the calls of the project's own: "App\Str::matches#1", the pattern being the
     *                          second argument; "App\matches", the first
     *
     * @throws InvalidArgumentException one names no function or method
     */
    public function __construct(array $own = [])
    {
        foreach ($own as $call) {
            if (preg_match('{^\\\\?((?:\\w+\\\\)*+\\w+)(?:::(\\w+))?(?:#(\\d{1,2}))?$}D', $call, $match, PREG_UNMATCHED_AS_NULL) !== 1) {
                throw new InvalidArgumentException(sprintf('"%s" names no call: write App\\Str::matches or App\\matches, and #1 after it when the pattern is the second argument.', $call));
            }

            $place = (int) ($match[3] ?? 0);

            if ($match[2] === null) {
                $this->functions[strtolower($match[1])] = $place;
            } else {
                $this->methods[strtolower($match[1])][strtolower($match[2])] = $place;
            }
        }
    }

    /**
     * The patterns a call is given, those of them known without running it.
     *
     * @return list<string>
     */
    public static function patterns(PatternCall $call, Values $values): array
    {
        $found = match ($call->kind) {
            PatternCall::KEYS => self::keys($call->pattern, $values),
            PatternCall::PATTERN_OR_KEYS => [...self::keys($call->pattern, $values), ...self::keys($call->pattern, $values) === [] ? self::values($call->pattern, $values) : []],
            PatternCall::MAYBE => array_values(array_filter(self::values($call->pattern, $values), self::compiles(...))),
            default => self::values($call->pattern, $values),
        };

        return array_map(static fn (string $pattern): string => $pattern . $call->modifiers, $found);
    }

    /**
     * What is wrong with the references in a replacement: a group the pattern does not have is replaced
     * by nothing, ${name} is put in as it is written.
     *
     * @return list<string>
     */
    public static function replacements(PatternCall $call, Values $values): array
    {
        $found = [];

        foreach (self::pairs($call, $values) as [$pattern, $replacement]) {
            $found = [...$found, ...self::references($pattern . $call->modifiers, $replacement)];
        }

        return $found;
    }

    /**
     * preg_quote($value) without the delimiter, in a pattern whose delimiter it does not escape: a value that has
     * it ends the pattern there.
     *
     * @return list<string>
     */
    public static function quoting(PatternCall $call, Values $values): array
    {
        $parts = self::parts($call->pattern);
        $first = $values->strings($parts[0]);
        $delimiter = count($first) === 1 ? ltrim($first[0])[0] ?? '' : '';

        // what preg_quote() escapes by itself, and what is no delimiter
        if (count($parts) < 2 || preg_match('{^[^\\w\\s\\\\.+*?\\[^\\]$(){}=!<>|:\\-#]$}D', $delimiter) !== 1) {
            return [];
        }

        $found = [];

        foreach ($parts as $part) {
            foreach (self::quotes($part, $values) as $quote) {
                $given = $quote->isFirstClassCallable() ? [] : $quote->getArgs();
                $known = isset($given[0]) ? $values->strings($given[0]->value) : [];

                if (count($given) > 1 || $known !== [] && !str_contains(implode('', $known), $delimiter)) {
                    continue;
                }

                $found[] = sprintf(
                    'preg_quote() without the delimiter leaves %1$s as it is, and the pattern given to %2$s() is delimited by it: a value with %1$s breaks the pattern. Write preg_quote(…, \'%3$s\').',
                    $delimiter,
                    $call->name,
                    $delimiter === "'" ? "\\'" : $delimiter,
                );
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * The calls of preg_quote() a part of a pattern is: itself, or for each value of implode('|', array_map(…)).
     *
     * @return list<FuncCall>
     */
    public static function quotes(Expr $expr, Values $values): array
    {
        if (!$expr instanceof FuncCall || !$expr->name instanceof Name) {
            return [];
        }

        $name = strtolower($expr->name->getLast());

        if ($name === 'preg_quote') {
            return [$expr];
        }

        if ($expr->isFirstClassCallable() || !in_array($name, ['implode', 'join', 'array_map'], true)) {
            return [];
        }

        $found = [];

        foreach ($expr->getArgs() as $index => $arg) {
            if ($name === 'array_map' && $index === 0) {
                $inner = $arg->value instanceof ArrowFunction ? $arg->value->expr : $arg->value;
                // array_map('preg_quote', $values): each is given alone
                $found = [...$found, ...$values->strings($inner) === ['preg_quote'] ? [new FuncCall(new Name('preg_quote'))] : self::quotes($inner, $values)];
            } elseif ($name !== 'array_map') {
                $found = [...$found, ...self::quotes($arg->value, $values)];
            }
        }

        return $found;
    }

    /**
     * What a string is put together from, in order.
     *
     * @return non-empty-list<Expr>
     */
    private static function parts(Expr $expr): array
    {
        if ($expr instanceof Concat) {
            return [...self::parts($expr->left), ...self::parts($expr->right)];
        }

        if (!$expr instanceof InterpolatedString || $expr->parts === []) {
            return [$expr];
        }

        return array_map(static fn (Expr|InterpolatedStringPart $part): Expr => $part instanceof InterpolatedStringPart ? new String_($part->value) : $part, array_values($expr->parts));
    }

    private static function compiles(string $pattern): bool
    {
        try {
            // a number and a glob are no patterns: without delimiters, or with a letter for one
            return (bool) RegularExpression::fromPattern($pattern);
        } catch (RegularExpressionException) {
            return false;
        }
    }

    /**
     * @return list<string>
     */
    private static function keys(Expr $expr, Values $values): array
    {
        if ($expr instanceof Array_) {
            // the values can be callbacks: only the keys are strings
            $keys = [];

            foreach ($expr->items as $item) {
                $keys = [...$keys, ...$item->key === null ? [] : $values->strings($item->key)];
            }

            return $keys;
        }

        return array_values(array_filter(array_keys($values->arrays($expr)[0] ?? []), is_string(...)));
    }

    /**
     * @return list<string>
     */
    private static function values(Expr $expr, Values $values): array
    {
        $strings = $values->strings($expr);

        if ($strings !== []) {
            return $strings;
        }

        if ($expr instanceof Array_) {
            return array_merge(...array_map(static fn (Node\ArrayItem $item): array => $item->unpack ? self::values($item->value, $values) : $values->strings($item->value), $expr->items));
        }

        return array_values($values->arrays($expr)[0] ?? []);
    }

    /**
     * @return list<array{string, string}> patterns and what is put in for them
     */
    private static function pairs(PatternCall $call, Values $values): array
    {
        if ($call->kind === PatternCall::PATTERN_OR_KEYS) {
            $given = array_filter($values->arrays($call->pattern)[0] ?? [], is_string(...), ARRAY_FILTER_USE_KEY);

            if ($given !== []) {
                $pairs = [];

                foreach ($given as $pattern => $replacement) {
                    $pairs[] = [$pattern, $replacement];
                }

                return $pairs;
            }
        }

        if ($call->replacement === null || $call->kind === PatternCall::KEYS) {
            return [];
        }

        $patterns = $values->strings($call->pattern);
        $replacements = $values->strings($call->replacement);

        if (count($patterns) === 1 && count($replacements) === 1) {
            return [[$patterns[0], $replacements[0]]];
        }

        if ($patterns !== []) {
            return [];
        }

        $given = $values->arrays($call->pattern)[0] ?? [];
        $put = $values->arrays($call->replacement)[0] ?? [];
        $pairs = [];

        foreach ($given as $index => $pattern) {
            // one replacement for all, or each its own, at its place
            $replacement = count($replacements) === 1 ? $replacements[0] : (is_int($index) ? $put[$index] ?? null : null);

            if ($replacement !== null) {
                $pairs[] = [$pattern, $replacement];
            }
        }

        return $pairs;
    }

    /**
     * @return list<string>
     */
    private static function references(string $source, string $replacement): array
    {
        $groups = Groups::known($source);

        if ($groups === null) {
            return [];
        }

        $found = [];
        // as PHP reads it: \1, $1 and ${1}, of one or two digits; not after a backslash
        preg_match_all('{\\\\\\\\|\\\\\\$|(?:\\\\|\\$)([0-9]{1,2}+)|\\$\\{([0-9]{1,2}+)\\}|\\$\\{([A-Za-z_]\\w*+)\\}}', $replacement, $references, PREG_SET_ORDER|PREG_UNMATCHED_AS_NULL);

        foreach ($references as $reference) {
            $number = $reference[1] ?? $reference[2];
            $name = $reference[3];

            if ($name !== null && isset($groups[$name])) {
                $place = array_search($name, $groups, true);
                $found[] = sprintf(
                    '%s in the replacement for %s is put in as it is written: a replacement takes groups by number only%s.',
                    $reference[0],
                    Checks::shown($source),
                    is_int($place) ? ', write ${' . $place . '}' : '',
                );
            } elseif ($number !== null && !isset($groups[(int) $number])) {
                $short = $reference[1] !== null && strlen($number) === 2 && isset($groups[(int) $number[0]]);
                $found[] = sprintf(
                    '%s in the replacement for %s is a group the pattern does not have: it is replaced by nothing%s.',
                    $reference[0],
                    Checks::shown($source),
                    $short ? sprintf('. For group %1$s and the digit %2$s write ${%1$s}%2$s', $number[0], $number[1]) : '',
                );
            }
        }

        return $found;
    }

    /**
     * @param array<Arg> $args
     */
    private static function argument(array $args, int $position, string|null $name): Expr|null
    {
        foreach ($args as $index => $arg) {
            if ($arg->unpack) {
                return null;
            }

            if ($arg->name !== null ? $arg->name->toString() === $name : $index === $position) {
                return $arg->value;
            }
        }

        return null;
    }

    /**
     * The value of an array written in the code, by its key.
     */
    private static function item(Expr|null $expr, string $key, Values $values): Expr|null
    {
        foreach ($expr instanceof Array_ ? $expr->items : [] as $item) {
            if ($item->key !== null && $values->strings($item->key) === [$key]) {
                return $item->value;
            }
        }

        return null;
    }

    /**
     * Whether a chain starts with expect(…), as in expect($x)->not->toMatch('/…/').
     */
    private static function expected(Expr $expr): bool
    {
        while ($expr instanceof MethodCall || $expr instanceof PropertyFetch) {
            $expr = $expr->var;
        }

        return $expr instanceof FuncCall && $expr->name instanceof Name && $expr->name->toLowerString() === 'expect';
    }

    private static function short(string $class): string
    {
        return ltrim((string) strrchr('\\' . $class, '\\'), '\\');
    }

    /**
     * Whether the call only asks if the pattern matches: an assertion, or isMatch() without a place for the match.
     */
    private static function tests(string $name, int $arguments): bool
    {
        $method = strtolower(ltrim((string) strrchr(':' . $name, ':'), ':'));

        return preg_match('{^(?:is|to)match$|^test$}D', $method) === 1 && $arguments < 3
            || preg_match('{^assert(?:not|matches|doesnotmatch)?reg}', $method) === 1
            || str_ends_with($method, 'regex') && $method !== 'expectoutputregex';
    }

    /**
     * The call the node is, when it is one that is given a pattern.
     */
    public function of(Node $node, Values $values): PatternCall|null
    {
        if ($node instanceof CallLike && $node->isFirstClassCallable()) {
            return null;
        }

        return match (true) {
            $node instanceof FuncCall => $this->function($node, $values),
            $node instanceof StaticCall => $this->staticMethod($node, $values),
            $node instanceof MethodCall, $node instanceof NullsafeMethodCall => $this->method($node, $values),
            $node instanceof New_ && $node->class instanceof Name => $this->constructor($values->resolve($node->class), $node->getArgs()),
            $node instanceof Attribute => $this->constructor($values->resolve($node->name), $node->args),
            default => null,
        };
    }

    private function function(FuncCall $call, Values $values): PatternCall|null
    {
        $function = $call->name;

        if (!$function instanceof Name) {
            return null;
        }

        $name = strtolower($function->getLast());
        $args = $call->getArgs();

        if (in_array($name, self::PREG, true)) {
            $pattern = self::argument($args, 0, 'pattern');

            return $pattern === null ? null : new PatternCall(
                $name,
                $pattern,
                $name === 'preg_replace_callback_array' ? PatternCall::KEYS : PatternCall::PATTERN,
                in_array($name, ['preg_replace', 'preg_filter'], true) ? self::argument($args, 1, 'replacement') : null,
                native: true,
                test: $name === 'preg_match' && count($args) < 3,
            );
        }

        if ($name === 'filter_var') {
            $filter = self::argument($args, 1, 'filter');
            $regexp = $filter instanceof ConstFetch && $filter->name->getLast() === 'FILTER_VALIDATE_REGEXP'
                ? self::item(self::item(self::argument($args, 2, 'options'), 'options', $values), 'regexp', $values)
                : null;

            return $regexp === null ? null : new PatternCall($name, $regexp);
        }

        // PHPUnit's functions, whose names are its own
        if (isset(self::PHPUNIT[$name])) {
            return $this->call($function->getLast(), $args, self::PHPUNIT[$name]);
        }

        // an unqualified name in a namespace is the namespace's function first
        $namespaced = $function->getAttribute('namespacedName');
        $own = $namespaced instanceof Name ? $namespaced->toLowerString() : $function->toLowerString();

        foreach ([$own, $name] as $known) {
            if (isset($this->functions[$known])) {
                return $this->call($function->getLast(), $args, [$this->functions[$known], null]);
            }
        }

        return null;
    }

    private function staticMethod(StaticCall $call, Values $values): PatternCall|null
    {
        $named = $call->class;

        if (!$named instanceof Name || !$call->name instanceof Identifier) {
            return null;
        }

        $method = $call->name->toLowerString();
        $class = strtolower($values->resolve($named));
        $name = self::short($values->resolve($named)) . '::' . $call->name->toString();
        $args = $call->getArgs();
        $place = self::STATIC[$class][$method] ?? ($named->isSpecialClassName() ? self::PHPUNIT[$method] ?? null : null);

        if ($place === null) {
            return isset($this->methods[$class][$method]) ? $this->call($name, $args, [$this->methods[$class][$method], null]) : null;
        }

        return match ($class) {
            'composer\\pcre\\preg', 'composer\\pcre\\regex' => $this->call(
                $name,
                $args,
                $place,
                $method === 'replacecallbackarray' ? PatternCall::KEYS : PatternCall::PATTERN,
                $method === 'replace' ? self::argument($args, 1, 'replacement') : null,
            ),
            'nette\\utils\\strings' => $this->nette($name, $method, $args, $place),
            'spatie\\regex\\regex' => $this->call($name, $args, $place, PatternCall::PATTERN, $method === 'replace' ? self::argument($args, 1, 'replacement') : null),
            'illuminate\\support\\str' => $this->call($name, $args, $place, PatternCall::PATTERN, $method === 'replacematches' ? self::argument($args, 1, 'replace') : null),
            default => $this->call($name, $args, $place),
        };
    }

    /**
     * @param array<Arg> $args
     * @param array{int, string} $place
     */
    private function nette(string $name, string $method, array $args, array $place): PatternCall|null
    {
        $utf8 = self::argument($args, self::NETTE_UTF8[$method] ?? 99, 'utf8');

        return $this->call(
            $name,
            $args,
            $place,
            $method === 'replace' ? PatternCall::PATTERN_OR_KEYS : PatternCall::PATTERN,
            $method === 'replace' ? self::argument($args, 2, 'replacement') : null,
            $utf8 instanceof ConstFetch && $utf8->name->toLowerString() === 'true' ? 'u' : '',
        );
    }

    private function method(MethodCall|NullsafeMethodCall $call, Values $values): PatternCall|null
    {
        if (!$call->name instanceof Identifier) {
            return null;
        }

        $method = $call->name->toLowerString();
        $name = $call->name->toString();
        $args = $call->getArgs();

        if (isset(self::PHPUNIT[$method]) && $call->var instanceof Variable && $call->var->name === 'this') {
            return $this->call($name, $args, self::PHPUNIT[$method]);
        }

        if ($method === 'tomatch' && self::expected($call->var)) {
            return $this->call($name, $args, [0, 'expression']);
        }

        // most calls are of no interest: the type is asked for only when the name fits
        foreach ([self::METHODS, $this->methods] as $classes) {
            foreach ($classes as $methods) {
                if (isset($methods[$method])) {
                    return $this->methodOf($values->classes($call->var), $method, $name, $args);
                }
            }
        }

        return null;
    }

    /**
     * @param list<string> $classes
     * @param array<Arg> $args
     */
    private function methodOf(array $classes, string $method, string $name, array $args): PatternCall|null
    {
        foreach ($classes as $class) {
            $class = strtolower($class);
            $full = self::short($class) . '::' . $name;
            $place = self::METHODS[$class][$method] ?? null;

            if ($place === null) {
                if (isset($this->methods[$class][$method])) {
                    return $this->call($name, $args, [$this->methods[$class][$method], null]);
                }

                continue;
            }

            return match ($class) {
                'symfony\\component\\finder\\finder' => $this->call('Finder::' . $name, $args, $place, PatternCall::MAYBE),
                'illuminate\\support\\stringable' => $this->call(
                    'Stringable::' . $name,
                    $args,
                    $place,
                    $method === 'split' ? PatternCall::MAYBE : PatternCall::PATTERN,
                    $method === 'replacematches' ? self::argument($args, 1, 'replace') : null,
                ),
                // these match characters: u is theirs
                'symfony\\component\\string\\unicodestring', 'symfony\\component\\string\\codepointstring', 'symfony\\component\\string\\abstractunicodestring' => $this->call($name, $args, $place, modifiers: 'u'),
                default => $this->call($full, $args, $place),
            };
        }

        return null;
    }

    /**
     * @param array<Arg> $args
     */
    private function constructor(string $class, array $args): PatternCall|null
    {
        $place = self::CONSTRUCTORS[strtolower($class)] ?? null;

        return $place === null ? null : $this->call(self::short($class), $args, $place);
    }

    /**
     * @param array<Arg> $args
     * @param array{int, string|null} $place
     * @param PatternCall::* $kind
     */
    private function call(string $name, array $args, array $place, string $kind = PatternCall::PATTERN, Expr|null $replacement = null, string $modifiers = ''): PatternCall|null
    {
        $pattern = self::argument($args, $place[0], $place[1]);

        return $pattern === null ? null : new PatternCall($name, $pattern, $kind, $replacement, $modifiers, test: self::tests($name, count($args)));
    }
}
