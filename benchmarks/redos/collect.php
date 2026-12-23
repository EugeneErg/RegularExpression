<?php

declare(strict_types=1);

// The patterns given to calls in the PHP files of a directory, as regex scan finds them.

use EugeneErg\RegularExpression\Cli\Scanner;
use EugeneErg\RegularExpression\Cli\SourceIndex;
use EugeneErg\RegularExpression\Cli\SourceValues;
use EugeneErg\RegularExpression\Integration\PatternCalls;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;

require __DIR__ . '/../../vendor/autoload.php';

$parser = (new ParserFactory())->createForNewestSupportedVersion();
$parse = static function (string $file) use ($parser): array {
    try {
        return (new NodeTraverser(new NameResolver()))->traverse($parser->parse((string) file_get_contents($file)) ?? []);
    } catch (Throwable) {
        return [];
    }
};
$files = Scanner::files([$argv[1]]);
$index = new SourceIndex();

foreach ($files as $file) {
    if (preg_match('{\\bconst\\b}i', (string) file_get_contents($file)) === 1) {
        $index->add($parse($file));
    }
}

foreach ($files as $file) {
    $statements = $parse($file);
    (new NodeTraverser(new class(new SourceValues($index, $statements)) extends NodeVisitorAbstract {
        private PatternCalls $calls;

        public function __construct(private SourceValues $values)
        {
            $this->calls = new PatternCalls();
        }

        public function enterNode(Node $node): null
        {
            $this->values->enter($node);
            $call = $this->calls->of($node, $this->values);

            foreach ($call === null ? [] : PatternCalls::patterns($call, $this->values) as $pattern) {
                // in base64: not every pattern is UTF-8
                echo json_encode(['pattern' => base64_encode($pattern)]), "\n";
            }

            return null;
        }

        public function leaveNode(Node $node): null
        {
            $this->values->leave($node);

            return null;
        }
    }))->traverse($statements);
}
