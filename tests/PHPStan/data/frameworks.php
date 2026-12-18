<?php

declare(strict_types=1);

namespace Tests\PHPStan\Data;

use EugeneErg\Assert\Assert as Rules;
use EugeneErg\Assert\Attributes\Regex;
use EugeneErg\Assert\Chain;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Symfony\Component\Routing\Attribute\Route as RouteAttribute;
use Symfony\Component\Validator\Constraints as Assert;

function laravel(Route $route): void
{
    $route->where('id', '[0-9]+');
    $route->where('code', '[A-z]+');
    $route->where(['slug' => '[a-z-]+', 'page' => '(\\d+']);
    RouteFacade::pattern('id', '^(a+)+$');

    $rules = [
        'email' => 'required|regex:/^[jpg|png]$/D',
        'name' => ['required', 'not_regex:/^\\d+$/D'],
        'code' => 'required|regex:/^(a|b)$/D',
        'fine' => ['regex:/^(a|b)$/D'],
    ];
}

function form(
    #[Assert\Regex('/^[A-z]+$/D')]
    string $name,
    #[Assert\Regex(pattern: '/^(/')]
    string $code,
): void {
}

#[RouteAttribute('/user/{id}', requirements: ['id' => '\\d+', 'x' => 'a\\bb'])]
function show(): void
{
}

function constraint(): Assert\Regex
{
    return new Assert\Regex('/\\p{L}+/');
}

function rules(mixed $value, string $pattern, Chain $chain): void
{
    Rules::regex($value, '/^[A-z]+$/D');
    Rules::regex($value, pattern: '~(~u');
    $chain->regex('/^(a+)+$/');
    $chain->regex(pattern: '/^\\d+$/D');
    $chain->regex(Rules::ref('pattern'));
    Rules::regex($value, $pattern);
    Rules::that($value)->regex('/^[A-z]$/D');
    Rules::key('code')->regex(pattern: '/^\\d+$/D');
}

function regexAttribute(): Regex
{
    return new Regex('/(/');
}

final class frameworks
{
    public function __construct(
        #[Regex('/^[A-z]+$/u')]
        public string $code,
        #[Regex(pattern: '/^\\d+$/D')]
        public string $number,
    ) {
    }
}
