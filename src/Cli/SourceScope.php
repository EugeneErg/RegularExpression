<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Cli;

use PhpParser\Node;
use PhpParser\Node\ClosureUse;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\List_;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticPropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Catch_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\Global_;
use PhpParser\Node\Stmt\Property;
use PhpParser\Node\Stmt\Static_;
use PhpParser\Node\Stmt\Unset_;
use PhpParser\Node\VarLikeIdentifier;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitorAbstract;

use function in_array;
use function is_string;

/**
 * What the names in a function, a class or a file are given: a variable written once, a private property
 * never written, have one value known from the code. Written twice, or in a way not followed, none.
 *
 * @internal
 */
final class SourceScope
{
    /**
     * functions that change what they are given: name => which argument.
     */
    private const CHANGING = ['array_push' => 0, 'array_unshift' => 0, 'array_splice' => 0, 'settype' => 0, 'parse_str' => 1, 'preg_match' => 2, 'preg_match_all' => 2, 'exec' => 1];

    /**
     * @var array<string, false|SourcePlace> what each name is given; false when not known
     */
    private array $given = [];

    /**
     * names can be written by a name kept in a variable: nothing is known.
     */
    private bool $lost = false;

    /**
     * @param array<Node> $nodes
     * @param self|null $outer the scope an arrow function and a closure's use() read from
     * @param list<string>|null $shared the names taken from the outer scope; null: every one, as in an arrow function
     */
    private function __construct(array $nodes, private readonly self|null $outer = null, private readonly array|null $shared = null, private readonly bool $class = false)
    {
        $this->walk($nodes);
    }

    /**
     * @param array<Node> $statements
     */
    public static function file(array $statements): self
    {
        return new self($statements);
    }

    public static function function(FunctionLike $function, self|null $outer): self
    {
        $shared = [];

        if ($function instanceof Closure) {
            foreach ($function->uses as $use) {
                if (!$use->byRef && is_string($use->var->name)) {
                    $shared[] = $use->var->name;
                }
            }
        }

        $scope = new self(
            $function instanceof ArrowFunction ? [$function->expr] : $function->getStmts() ?? [],
            $outer,
            $function instanceof ArrowFunction ? null : $shared,
        );

        foreach ($function->getParams() as $parameter) {
            if ($parameter->var instanceof Variable && is_string($parameter->var->name)) {
                $scope->given[$parameter->var->name] = false;
            }
        }

        return $scope;
    }

    /**
     * The private properties of a class.
     */
    public static function class(ClassLike $class): self
    {
        $scope = new self([], class: true);

        foreach ($class->stmts as $statement) {
            if ($statement instanceof Property && $statement->isPrivate()) {
                foreach ($statement->props as $property) {
                    if ($property->default !== null) {
                        $scope->given[$property->name->toString()] = new SourcePlace($property->default);
                    }
                }
            }
        }

        $scope->walk([$class]);

        return $scope;
    }

    /**
     * What a name has, when it is known.
     */
    public function of(string $name): SourcePlace|null
    {
        if ($this->lost) {
            return null;
        }

        if (isset($this->given[$name])) {
            return $this->given[$name] === false ? null : $this->given[$name];
        }

        return $this->shared === null || in_array($name, $this->shared, true) ? $this->outer?->of($name) : null;
    }

    /**
     * @internal
     */
    public function read(Node $node): void
    {
        $changed = match (true) {
            $node instanceof AssignOp => [$node->var],
            $node instanceof AssignRef => [$node->var, $node->expr],
            $node instanceof Global_, $node instanceof Unset_ => $node->vars,
            $node instanceof Catch_ => [$node->var],
            $node instanceof FuncCall => [$this->changed($node)],
            // a closure that takes the variable by reference
            $node instanceof Closure => array_map(static fn (ClosureUse $use): Variable|null => $use->byRef ? $use->var : null, $node->uses),
            default => [],
        };

        foreach ($changed as $target) {
            if ($target !== null) {
                $this->unknown($target);
            }
        }

        if ($node instanceof Assign) {
            $this->write($node->var, $node->expr, SourcePlace::VALUE);
        } elseif ($node instanceof Foreach_) {
            $this->each($node);
        } elseif ($node instanceof Static_) {
            $this->statics($node);
        }
    }

    /**
     * @param array<Node> $nodes
     */
    private function walk(array $nodes): void
    {
        (new NodeTraverser(new class($this, $this->class) extends NodeVisitorAbstract {
            private bool $inside = false;

            public function __construct(private readonly SourceScope $scope, private readonly bool $class)
            {
            }

            public function enterNode(Node $node): int|null
            {
                // a function and a class have scopes of their own; the properties are the class's in all of it
                if ($node instanceof ClassLike && ($this->inside || !$this->class) || $node instanceof FunctionLike && !$this->class) {
                    $this->scope->read($node);

                    return NodeVisitor::DONT_TRAVERSE_CHILDREN;
                }

                $this->inside = true;
                $this->scope->read($node);

                return null;
            }
        }))->traverse($nodes);
    }

    private function each(Foreach_ $loop): void
    {
        if ($loop->byRef) {
            $this->unknown($loop->valueVar);
            $this->unknown($loop->expr);
        } else {
            $this->write($loop->valueVar, $loop->expr, SourcePlace::EACH);
        }

        if ($loop->keyVar !== null) {
            $this->write($loop->keyVar, $loop->expr, SourcePlace::EACH_KEY);
        }
    }

    private function statics(Static_ $static): void
    {
        foreach ($static->vars as $variable) {
            if ($variable->default === null) {
                $this->unknown($variable->var);
            } else {
                $this->write($variable->var, $variable->default, SourcePlace::VALUE);
            }
        }
    }

    /**
     * The argument a function writes to.
     */
    private function changed(FuncCall $call): Expr|null
    {
        $name = $call->name instanceof Name ? $call->name->getLast() : '';
        $name = strtolower($name);

        if ($name === 'extract' && !$this->class) {
            $this->lost = true;
        }

        $place = self::CHANGING[$name] ?? null;

        return $place === null || $call->isFirstClassCallable() ? null : ($call->getArgs()[$place] ?? null)?->value;
    }

    /**
     * @param SourcePlace::* $how
     */
    private function write(Expr $target, Expr $value, string $how): void
    {
        $name = $this->name($target);

        // a property written has the values of every method's own: only one never written is known
        if ($name === null || $this->class || isset($this->given[$name]) || $target instanceof ArrayDimFetch) {
            $this->unknown($target);
        } else {
            $this->given[$name] = new SourcePlace($value, $how, $this);
        }
    }

    private function unknown(Expr $target): void
    {
        if ($target instanceof List_ || $target instanceof Expr\Array_) {
            foreach ($target->items as $item) {
                if ($item !== null) {
                    $this->unknown($item->value);
                }
            }

            return;
        }

        $name = $this->name($target);

        if ($name !== null) {
            $this->given[$name] = false;
        } elseif (!$this->class && $target instanceof Variable) {
            $this->lost = true;
        }
    }

    /**
     * The name written to: of the variable, or of the property in a class's scope.
     */
    private function name(Expr $target): string|null
    {
        while ($target instanceof ArrayDimFetch) {
            $target = $target->var;
        }

        if ($this->class) {
            return match (true) {
                $target instanceof PropertyFetch && $target->name instanceof Identifier,
                $target instanceof StaticPropertyFetch && $target->name instanceof VarLikeIdentifier => $target->name->toString(),
                default => null,
            };
        }

        return $target instanceof Variable && is_string($target->name) ? $target->name : null;
    }
}
