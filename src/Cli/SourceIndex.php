<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Cli;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassConst;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Const_;
use PhpParser\Node\Stmt\Enum_;
use PhpParser\Node\Stmt\Interface_;
use PhpParser\Node\Stmt\TraitUse;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;

use function array_map;
use function strtolower;

/**
 * The constants of the files read, of classes and of their own, for patterns kept in them.
 *
 * @internal
 */
final class SourceIndex
{
    /**
     * @var array<string, array<string, Expr>> the constants of each class, by its lowercased name
     */
    private array $classes = [];

    /**
     * @var array<string, list<string>> what each class extends, implements and uses
     */
    private array $parents = [];

    /**
     * @var array<string, Expr> the constants outside classes, by full name
     */
    private array $constants = [];

    /**
     * @param array<Node> $statements names resolved
     */
    public static function of(array $statements): self
    {
        $index = new self();
        $index->add($statements);

        return $index;
    }

    /**
     * @param array<Node> $statements names resolved
     */
    public function add(array $statements): void
    {
        (new NodeTraverser(new class($this) extends NodeVisitorAbstract {
            public function __construct(private readonly SourceIndex $index)
            {
            }

            public function enterNode(Node $node): null
            {
                $this->index->read($node);

                return null;
            }
        }))->traverse($statements);
    }

    /**
     * @internal
     */
    public function read(Node $node): void
    {
        if ($node instanceof Const_) {
            foreach ($node->consts as $constant) {
                $this->constants[($constant->namespacedName ?? $constant->name)->toString()] = $constant->value;
            }
        }

        if (!$node instanceof ClassLike || $node->namespacedName === null) {
            return;
        }

        $class = strtolower($node->namespacedName->toString());
        $this->classes[$class] = [];
        $parents = match (true) {
            $node instanceof Class_ => [...$node->extends === null ? [] : [$node->extends], ...$node->implements],
            $node instanceof Interface_ => $node->extends,
            $node instanceof Enum_ => $node->implements,
            default => [],
        };

        foreach ($node->stmts as $statement) {
            if ($statement instanceof TraitUse) {
                $parents = [...$parents, ...$statement->traits];
            } elseif ($statement instanceof ClassConst) {
                foreach ($statement->consts as $constant) {
                    $this->classes[$class][$constant->name->toString()] = $constant->value;
                }
            }
        }

        $this->parents[$class] = array_map(static fn (Name $name): string => $name->toString(), array_values($parents));
    }

    public function constant(string $name): Expr|null
    {
        return $this->constants[$name] ?? null;
    }

    /**
     * The value of a constant of a class, and the class it is written in.
     *
     * @return array{Expr, string}|null
     */
    public function classConstant(string $class, string $name, int $depth = 0): array|null
    {
        $key = strtolower($class);

        if (isset($this->classes[$key][$name])) {
            return [$this->classes[$key][$name], $class];
        }

        foreach ($depth < 16 ? $this->parents[$key] ?? [] : [] as $parent) {
            $found = $this->classConstant($parent, $name, $depth + 1);

            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * The class a class extends, for parent::.
     */
    public function parent(string $class): string|null
    {
        return $this->parents[strtolower($class)][0] ?? null;
    }
}
