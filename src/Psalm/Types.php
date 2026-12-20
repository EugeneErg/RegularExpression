<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Psalm;

use EugeneErg\RegularExpression\Capture;
use EugeneErg\RegularExpression\Integration\Groups;
use EugeneErg\RegularExpression\Integration\LibraryPatterns;
use EugeneErg\RegularExpression\MatchResult;
use EugeneErg\RegularExpression\Psalm\Issue\UnknownRegularExpressionGroup;
use EugeneErg\RegularExpression\RegularExpression;
use PhpParser\Node\Expr;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\AfterClassLikeVisitInterface;
use Psalm\Plugin\EventHandler\Event\AfterClassLikeVisitEvent;
use Psalm\Plugin\EventHandler\Event\MethodReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\MethodReturnTypeProviderInterface;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Type;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use function count;
use function in_array;

/**
 * The types that know the groups: RegularExpression and MatchResult get, for Psalm only, a
 * template of the pattern, RegularExpression<'/(?<user>\w+)@/'>, which the methods carry on to
 * match() and from match() to group().
 *
 * @internal
 */
final class Types implements AfterClassLikeVisitInterface, MethodReturnTypeProviderInterface
{
    private const TEMPLATE = 'TPattern';

    /**
     * the template, covariant and string by default: RegularExpression<'/a/'> is a RegularExpression.
     */
    public static function afterClassLikeVisit(AfterClassLikeVisitEvent $event): void
    {
        $storage = $event->getStorage();

        if (!in_array($storage->name, [RegularExpression::class, MatchResult::class], true) || $storage->template_types !== null) {
            return;
        }

        $storage->template_types = [self::TEMPLATE => [$storage->name => Type::getString()]];
        $storage->template_covariants = [0 => true];
        $storage->template_defaults = [self::TEMPLATE => Type::getString()];

        if ($storage->name === RegularExpression::class) {
            self::replacement($storage);
        }
    }

    public static function getClassLikeNames(): array
    {
        return [RegularExpression::class, MatchResult::class];
    }

    public static function getMethodReturnType(MethodReturnTypeProviderEvent $event): Union|null
    {
        $method = $event->getMethodNameLowercase();
        $pattern = self::pattern($event->getTemplateTypeParameters());

        if ($event->getFqClasslikeName() === RegularExpression::class) {
            return match ($method) {
                'frompattern', 'literal', 'template', 'withmodifiers', 'prefixed' => self::made($event),
                'match' => $pattern === null ? null : new Union([self::of(MatchResult::class, $pattern), Type::getNull()->getSingleAtomic()]),
                'matchall' => $pattern === null ? null : Type::getList(new Union([self::of(MatchResult::class, $pattern)])),
                default => null,
            };
        }

        return $pattern === null || !in_array($method, ['group', 'capture', 'has'], true) ? null : self::group($event, $method, $pattern);
    }

    /**
     * The type of a pattern this library is given, for new RegularExpression(…) too.
     */
    public static function regularExpression(Expr $expr, NodeValues $values): Union|null
    {
        $regex = LibraryPatterns::of($expr, $values);

        return $regex instanceof RegularExpression ? new Union([self::of(RegularExpression::class, (string) $regex)]) : null;
    }

    /**
     * replace(…, callable(MatchResult<TPattern>): string|string): the callback of a known pattern
     * gets a match that knows its groups, and a closure with an untyped parameter is given that type.
     */
    private static function replacement(ClassLikeStorage $storage): void
    {
        $parameter = $storage->methods['replace']->params[1] ?? null;

        if ($parameter?->type === null) {
            return;
        }

        $match = new Union([new TGenericObject(MatchResult::class, [
            new Union([new TTemplateParam(self::TEMPLATE, Type::getString(), RegularExpression::class)]),
        ])]);
        $atomics = [];

        foreach ($parameter->type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TCallable && $atomic->params !== null) {
                $params = [];

                foreach ($atomic->params as $param) {
                    $params[] = $param->type !== null && $param->type->hasNamedObjectType() ? $param->setType($match) : $param;
                }

                $atomic = $atomic->replace($params, $atomic->return_type);
            }

            $atomics[] = $atomic;
        }

        $parameter->type = new Union($atomics);
    }

    private static function made(MethodReturnTypeProviderEvent $event): Union|null
    {
        return self::regularExpression($event->getStmt(), new NodeValues($event->getSource()));
    }

    private static function group(MethodReturnTypeProviderEvent $event, string $method, string $pattern): Union|null
    {
        $arg = $event->getCallArgs()[0] ?? null;
        $type = $arg === null ? null : $event->getSource()->getNodeTypeProvider()->getType($arg->value);
        $value = match (true) {
            $type === null => null,
            $type->isSingleIntLiteral() => $type->getSingleIntLiteral()->value,
            $type->isSingleStringLiteral() => $type->getSingleStringLiteral()->value,
            default => null,
        };

        if ($value === null) {
            return null;
        }

        $unknown = Groups::unknown($pattern, $value);

        if ($unknown !== null) {
            IssueBuffer::maybeAdd(new UnknownRegularExpressionGroup($unknown, $event->getCodeLocation()), $event->getSource()->getSuppressedIssues());
        }

        $sure = Groups::of($pattern)[$value] ?? null;
        $found = $method === 'capture' ? new TNamedObject(Capture::class) : Type::getString()->getSingleAtomic();

        return match (true) {
            $method === 'has' => $sure === null ? Type::getFalse() : ($sure ? Type::getTrue() : null),
            $sure === null => Type::getNull(),
            $sure => new Union([$found]),
            default => new Union([$found, Type::getNull()->getSingleAtomic()]),
        };
    }

    /**
     * @param list<Union>|null $parameters
     */
    private static function pattern(array|null $parameters): string|null
    {
        $type = $parameters[0] ?? null;

        if ($type === null || count($type->getAtomicTypes()) !== 1) {
            return null;
        }

        $atomic = $type->getSingleAtomic();

        return $atomic instanceof TLiteralString ? $atomic->value : null;
    }

    private static function of(string $class, string $pattern): TGenericObject
    {
        return new TGenericObject($class, [new Union([Type::getAtomicStringFromLiteral($pattern)])]);
    }
}
