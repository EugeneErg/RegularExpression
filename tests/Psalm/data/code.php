<?php

declare(strict_types=1);

namespace Tests\Psalm\Data;

use EugeneErg\RegularExpression\RegularExpression;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Symfony\Component\Routing\Attribute\Route as RouteAttribute;
use Symfony\Component\Validator\Constraints as Assert;

function library(): void
{
    new RegularExpression('(');
    RegularExpression::fromPattern('/^(a+)+$/');
    RegularExpression::fromPattern('/[A-z]+/');
    RegularExpression::fromPattern('/a/')->withModifiers('Q');
    RegularExpression::fromPattern('/fine/');
}

/**
 * @return array<string, string>
 */
function laravel(Route $route): array
{
    $route->where('code', '[A-z]+');
    RouteFacade::pattern('id', '(\\d+');

    return ['code' => 'required|regex:/^(a|b)$/D'];
}

final class code
{
    #[Assert\Regex('/^[A-z]+$/D')]
    public string $name = '';

    #[RouteAttribute('/user/{x}', requirements: ['x' => 'a\\bb'])]
    public function show(#[Assert\Regex(pattern: '/^(/')] string $code): void
    {
    }
}

function preg(string $text): void
{
    preg_match('/^[A-z]$/D', $text);
    preg_replace('/(a)/', '$2', $text);
}
