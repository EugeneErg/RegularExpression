<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\PHPStan;

use EugeneErg\RegularExpression\Analysis\Vulnerability;
use EugeneErg\RegularExpression\RegularExpression;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

use function sprintf;

use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * A pattern of constant strings that PCRE can be made to backtrack without end on: an input that
 * proves it is in the message. Off with the parameter regularExpression.reDoS: false.
 *
 * @implements Rule<Expr>
 */
final class ReDoSRule implements Rule
{
    /**
     * @var array<string, list<string>> the messages for each pattern searched
     */
    private array $found = [];

    public function __construct(private readonly bool $enabled = true, private readonly float $seconds = 1.0)
    {
    }

    public function getNodeType(): string
    {
        return Expr::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!$this->enabled) {
            return [];
        }

        $regex = Patterns::of($node, $scope);

        if (!$regex instanceof RegularExpression) {
            return [];
        }

        $source = (string) $regex;
        $this->found[$source] ??= array_map(
            static fn (Vulnerability $vulnerability): string => sprintf(
                '%s can backtrack without end (%s ReDoS) at %s: %s. An input of %d characters exhausts the backtrack limit: %s. %s avoids it, if the repeat never has to give characters back.',
                $source,
                $vulnerability->kind,
                $vulnerability->part,
                $vulnerability->reason,
                mb_strlen($vulnerability->attack, 'UTF-8'),
                json_encode(mb_strlen($vulnerability->attack, 'UTF-8') > 40 ? mb_substr($vulnerability->attack, 0, 20, 'UTF-8') . '…' . mb_substr($vulnerability->attack, -10, null, 'UTF-8') : $vulnerability->attack, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR),
                $vulnerability->fix,
            ),
            $regex->findReDoS($this->seconds),
        );

        return array_map(
            static fn (string $message) => RuleErrorBuilder::message($message)->identifier('regularExpression.reDoS')->build(),
            $this->found[$source],
        );
    }
}
