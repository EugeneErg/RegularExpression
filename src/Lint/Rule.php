<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Lint;

/**
 * A rule of the linter: a NodeRule judges the nodes of the tree one by one, a PatternRule the
 * pattern as a whole. Write one and give it to the linter:
 *
 *     $linter = Linter::default()->with(new MyRule());
 */
interface Rule
{
    /**
     * The codes of the findings it can report, such as "class.suspiciousRange": Linter::without()
     * leaves a rule out when all of them are.
     *
     * @return non-empty-list<string>
     */
    public function codes(): array;
}
