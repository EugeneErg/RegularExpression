<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Cli\Mcp;

use EugeneErg\RegularExpression\Automata\Comparer;
use EugeneErg\RegularExpression\Cli\Relation;
use EugeneErg\RegularExpression\Ecma262\Issue;
use EugeneErg\RegularExpression\Ecma262\Translator;
use EugeneErg\RegularExpression\Ecma262\UntranslatableException;
use EugeneErg\RegularExpression\Explain\Explainer;
use EugeneErg\RegularExpression\Format\Formatter;
use EugeneErg\RegularExpression\Generation\StringGenerator;
use EugeneErg\RegularExpression\InvalidPatternException;
use EugeneErg\RegularExpression\Lint\Finding;
use EugeneErg\RegularExpression\Lint\Linter;
use EugeneErg\RegularExpression\Optimize\Optimizer;
use EugeneErg\RegularExpression\Pcre\Requirements;
use EugeneErg\RegularExpression\ReDoS\Detector;
use EugeneErg\RegularExpression\ReDoS\Vulnerability;
use EugeneErg\RegularExpression\RegularExpressionException;
use EugeneErg\RegularExpression\Transpile\Dialect;
use EugeneErg\RegularExpression\Transpile\Transpiler;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Throwable;

use function array_column;
use function array_map;
use function count;
use function implode;
use function in_array;
use function ord;
use function preg_match;
use function preg_replace_callback;
use function sprintf;

use const PCRE_VERSION;

/**
 * What a coding agent may ask of the library: each tool reads its arguments and answers with data. None
 * touches a file or the network.
 *
 * @internal
 */
final class Tools
{
    private const MOST_STRINGS = 50;

    private const LONGEST = 10_000;

    private const SECONDS = 2.0;

    private const EXAMPLES_SECONDS = 5.0;

    private const PATTERN = ['type' => 'string', 'description' => 'A PCRE pattern as preg_match() takes it, with delimiters and modifiers: /^\\d+$/D'];

    /**
     * The tools, in the order they are listed.
     *
     * @return array<string, array{title: string, description: string, properties: array<string, array<string, mixed>>, required: list<string>}>
     */
    public static function definitions(): array
    {
        return [
            'regex_check' => [
                'title' => 'Check a pattern',
                'description' => 'Whether PHP compiles a pattern, its likely mistakes with fixes, and strings that make PCRE give up (ReDoS), each tried on PCRE. Call it for every pattern written or changed.',
                'properties' => ['pattern' => self::PATTERN],
                'required' => ['pattern'],
            ],
            'regex_test' => [
                'title' => 'Run a pattern',
                'description' => 'What a pattern matches in the strings given, run by PCRE: the first match of each, with its groups and byte offsets; a group not listed was not set.',
                'properties' => [
                    'pattern' => self::PATTERN,
                    'subjects' => ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 1, 'maxItems' => self::MOST_STRINGS, 'description' => 'The strings to search'],
                ],
                'required' => ['pattern', 'subjects'],
            ],
            'regex_compare' => [
                'title' => 'Compare two patterns',
                'description' => 'Whether two patterns match the same: proven for every string, or refuted with the shortest string that tells them apart. Call it after rewriting a pattern that must keep its meaning.',
                'properties' => [
                    'first' => self::PATTERN,
                    'second' => self::PATTERN,
                    'groups' => ['type' => 'boolean', 'default' => true, 'description' => 'false: only the whole match must be the same, not the groups'],
                ],
                'required' => ['first', 'second'],
            ],
            'regex_examples' => [
                'title' => 'Make strings for a pattern',
                'description' => 'Strings a pattern matches as a whole and near misses it does not, each checked by PCRE: to see what it accepts, or for the data of a test.',
                'properties' => [
                    'pattern' => self::PATTERN,
                    'count' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MOST_STRINGS, 'default' => 5, 'description' => 'How many of each kind'],
                    'min_length' => ['type' => 'integer', 'minimum' => 0, 'maximum' => self::LONGEST],
                    'max_length' => ['type' => 'integer', 'minimum' => 0, 'maximum' => self::LONGEST],
                    'seed' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 0x7FFFFFFF, 'description' => 'The same seed gives the same strings'],
                ],
                'required' => ['pattern'],
            ],
            'regex_explain' => [
                'title' => 'Explain a pattern',
                'description' => 'A pattern part by part in plain English, and the PCRE2 release it needs.',
                'properties' => ['pattern' => self::PATTERN],
                'required' => ['pattern'],
            ],
            'regex_simplify' => [
                'title' => 'Simplify a pattern',
                'description' => 'The same pattern written shorter, and what was changed; "proven" says it matches the same for every string.',
                'properties' => ['pattern' => self::PATTERN],
                'required' => ['pattern'],
            ],
            'regex_format' => [
                'title' => 'Lay a long pattern out over lines',
                'description' => 'The same pattern with the x modifier, groups and branches one under another; each line says what it is. Write patterns that are hard to read so.',
                'properties' => [
                    'pattern' => self::PATTERN,
                    'comments' => ['type' => 'boolean', 'default' => true, 'description' => 'Each line in words'],
                ],
                'required' => ['pattern'],
            ],
            'regex_transpile' => [
                'title' => 'Write a PHP pattern for another language',
                'description' => 'A PCRE pattern for JavaScript, Python, Go or Rust with the same matches, or the constructs the language has no equivalent of. Call it instead of copying a pattern.',
                'properties' => [
                    'pattern' => self::PATTERN,
                    'to' => ['type' => 'string', 'enum' => array_column(Dialect::cases(), 'value')],
                ],
                'required' => ['pattern', 'to'],
            ],
            'regex_from_javascript' => [
                'title' => 'Write a JavaScript pattern for PHP',
                'description' => 'A pattern of JavaScript, JSON Schema or OpenAPI as a PCRE pattern with the same matches.',
                'properties' => [
                    'pattern' => ['type' => 'string', 'description' => 'As new RegExp() takes it, without slashes: ^\\d+$'],
                    'flags' => ['type' => 'string', 'default' => 'u', 'description' => 'The flags of RegExp; JSON Schema has u'],
                ],
                'required' => ['pattern'],
            ],
        ];
    }

    /**
     * A string for JSON, which has no bytes: one that is not UTF-8 is written as PHP code.
     */
    private static function text(string $text): string
    {
        return preg_match('//u', $text) === 1
            ? $text
            : 'PHP "' . preg_replace_callback(
                '{[^ -~]|["$\\\\]}',
                static fn (array $byte): string => in_array($byte[0], ['"', '$', '\\'], true) ? '\\' . $byte[0] : sprintf('\\x%02X', ord($byte[0])),
                $text,
            ) . '"';
    }

    /**
     * @return list<array<string, int|string>>
     */
    private static function issues(UntranslatableException $exception): array
    {
        return array_map(static fn (Issue $issue): array => [
            'offset' => $issue->offset,
            'length' => $issue->length,
            'construct' => $issue->construct,
            'reason' => $issue->reason,
        ], $exception->issues);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws InvalidArguments
     * @throws RegularExpressionException
     */
    public function call(string $name, Arguments $arguments): array
    {
        return match ($name) {
            'regex_check' => $this->check($arguments),
            'regex_test' => $this->test($arguments),
            'regex_compare' => $this->compare($arguments),
            'regex_examples' => $this->examples($arguments),
            'regex_explain' => $this->explain($arguments),
            'regex_simplify' => $this->simplify($arguments),
            'regex_format' => ['pattern' => self::text((string) (new Formatter(comments: $arguments->boolean('comments', true)))->format($arguments->pattern('pattern')))],
            'regex_transpile' => $this->transpile($arguments),
            'regex_from_javascript' => $this->fromJavaScript($arguments),
            default => throw new InvalidArguments('no tool ' . $name),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function check(Arguments $arguments): array
    {
        try {
            $regex = $arguments->pattern('pattern');
        } catch (InvalidPatternException $exception) {
            return ['valid' => false, 'error' => $exception->getMessage(), 'pcre' => PCRE_VERSION];
        }

        return [
            'valid' => true,
            'findings' => array_map(static fn (Finding $finding): array => [
                'severity' => $finding->severity,
                'rule' => $finding->rule,
                'part' => self::text($finding->part),
                'message' => $finding->message,
                ...$finding->fix === null ? [] : ['fix' => self::text($finding->fix)],
                ...$finding->offset === null ? [] : ['offset' => $finding->offset],
            ], Linter::default()->without('redos')->lint($regex)),
            'redos' => array_map(static fn (Vulnerability $vulnerability): array => [
                'kind' => $vulnerability->kind,
                'part' => self::text($vulnerability->part),
                'reason' => $vulnerability->reason,
                'attack' => self::text($vulnerability->attack),
                'fix' => self::text($vulnerability->fix),
                'shortest_input' => $vulnerability->shortest,
            ], (new Detector())->find($regex, self::SECONDS)),
            'pcre' => PCRE_VERSION,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function test(Arguments $arguments): array
    {
        $regex = $arguments->pattern('pattern');
        $results = [];

        foreach ($arguments->strings('subjects', self::MOST_STRINGS) as $subject) {
            try {
                $match = $regex->match($subject);
            } catch (RegularExpressionException $exception) {
                $results[] = ['subject' => $subject, 'error' => $exception->getMessage()];

                continue;
            }

            if ($match === null) {
                $results[] = ['subject' => $subject, 'matched' => false];

                continue;
            }

            $groups = [];

            foreach ($match->captures as $group => $capture) {
                $groups[(string) $group] = ['text' => self::text($capture->text), 'offset' => $capture->offset];
            }

            $results[] = ['subject' => $subject, 'matched' => true, 'groups' => (object) $groups];
        }

        return ['results' => $results];
    }

    /**
     * @return array<string, mixed>
     */
    private function compare(Arguments $arguments): array
    {
        $first = $arguments->pattern('first');
        $second = $arguments->pattern('second');
        $comparer = new Comparer();
        $comparison = $comparer->same($first, $second, $arguments->boolean('groups', true));

        return match ($comparison->holds) {
            true => ['same' => true, 'proven' => true],
            null => ['same' => null, 'reason' => $comparison->reason],
            false => [
                'same' => false,
                'example' => self::text($comparison->subject ?? ''),
                ...$comparison->offset === 0 ? [] : ['offset' => $comparison->offset],
                'relation' => Relation::of($comparer, $first, $second),
            ],
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function examples(Arguments $arguments): array
    {
        $regex = $arguments->pattern('pattern');
        $count = $arguments->integer('count', self::MOST_STRINGS) ?? 5;
        $min = $arguments->integer('min_length', self::LONGEST);
        $max = $arguments->integer('max_length', self::LONGEST);
        $seed = $arguments->integer('seed', 0x7FFFFFFF);

        if ($min !== null && $max !== null && $min > $max) {
            throw new InvalidArguments('min_length: more than max_length');
        }

        $generator = new StringGenerator(randomizer: $seed === null ? null : new Randomizer(new Mt19937($seed)));
        $answer = [];
        $until = microtime(true) + self::EXAMPLES_SECONDS;

        foreach (['matching' => $generator->generate(...), 'not_matching' => $generator->generateNonMatching(...)] as $kind => $make) {
            $strings = [];

            for ($i = 0; $i < 3 * $count && count($strings) < $count; ++$i) {
                if (microtime(true) > $until) {
                    $answer['note_' . $kind] = 'stopped: this pattern takes too long';

                    break;
                }

                try {
                    $string = self::text($make($regex, $min, $max));

                    if (!in_array($string, $strings, true)) {
                        $strings[] = $string;
                    }
                } catch (Throwable $exception) {
                    // no string of this kind, or none of this length
                    $answer['note_' . $kind] = $exception->getMessage();

                    break;
                }
            }

            $answer[$kind] = $strings;
        }

        return $answer;
    }

    /**
     * @return array<string, mixed>
     */
    private function explain(Arguments $arguments): array
    {
        $regex = $arguments->pattern('pattern');

        return ['explanation' => (new Explainer())->explain($regex), 'needs_pcre2' => (new Requirements())->minimum($regex)];
    }

    /**
     * @return array<string, mixed>
     */
    private function simplify(Arguments $arguments): array
    {
        $optimization = Optimizer::default()->optimize($arguments->pattern('pattern'));

        return ['pattern' => self::text((string) $optimization->optimized), 'changes' => $optimization->changes, 'proven' => $optimization->proven || !$optimization->changed()];
    }

    /**
     * @return array<string, mixed>
     */
    private function transpile(Arguments $arguments): array
    {
        $dialect = Dialect::tryFrom($arguments->string('to'))
            ?? throw new InvalidArguments('to: one of ' . implode(', ', array_column(Dialect::cases(), 'value')) . ' is needed');

        try {
            $transpilation = (new Transpiler())->transpile($arguments->pattern('pattern'), $dialect);
        } catch (UntranslatableException $exception) {
            return ['possible' => false, 'issues' => self::issues($exception)];
        }

        return ['possible' => true, 'pattern' => $transpilation->pattern, 'code' => $transpilation->code, 'notes' => $transpilation->notes];
    }

    /**
     * @return array<string, mixed>
     */
    private function fromJavaScript(Arguments $arguments): array
    {
        try {
            $regex = (new Translator())->toPcre($arguments->string('pattern'), $arguments->string('flags', 'u'));
        } catch (UntranslatableException $exception) {
            return ['possible' => false, 'issues' => self::issues($exception)];
        }

        return ['possible' => true, 'pattern' => (string) $regex];
    }
}
