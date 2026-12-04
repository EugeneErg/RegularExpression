<?php

declare(strict_types=1);
// Patterns written as one string literal as the first argument of a preg_* call in a library's source:
// a corpus nobody picked for this benchmark. Prints JSON lines {"pattern": "...", "file": "..."}.
$seen = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($argv[1], FilesystemIterator::SKIP_DOTS));

foreach ($it as $file) {
    if ($file->getExtension() !== 'php' || preg_match('{/(?:tests?|Tests?|fixtures?)/}', $file->getPathname())) {
        continue;
    }
    $tokens = token_get_all((string) file_get_contents($file->getPathname()));

    foreach ($tokens as $i => $t) {
        if (!is_array($t) || $t[0] !== T_STRING || !preg_match('{^preg_(?:match|match_all|replace|replace_callback|split|grep)$}', $t[1])) {
            continue;
        }
        $j = $i + 1;

        while (isset($tokens[$j]) && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
            ++$j;
        }

        if (($tokens[$j] ?? null) !== '(') {
            continue;
        }
        ++$j;

        while (isset($tokens[$j]) && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
            ++$j;
        }
        $arg = $tokens[$j] ?? null;
        $next = $tokens[$j + 1] ?? null;

        while (is_array($next) && $next[0] === T_WHITESPACE) {
            ++$j;
            $next = $tokens[$j + 1] ?? null;
        }

        if (!is_array($arg) || $arg[0] !== T_CONSTANT_ENCAPSED_STRING || $next !== ',') {
            continue;
        }
        $pattern = eval('return ' . $arg[1] . ';');

        if (!is_string($pattern) || isset($seen[$pattern]) || @preg_match($pattern, '') === false) {
            continue;
        }
        $seen[$pattern] = true;
        echo json_encode(['pattern' => $pattern, 'file' => substr($file->getPathname(), strlen($argv[1]) + 1)], JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE), "\n";
    }
}
