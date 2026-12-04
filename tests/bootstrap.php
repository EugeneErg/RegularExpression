<?php

declare(strict_types=1);
use PHPStan\Testing\RuleTestCase;

require __DIR__ . '/../vendor/autoload.php';

// phpstan/phpstan loads its classes from the phar through its own bootstrap; a phar installed without
// it (a bare release asset) is loaded here, for the tests of the PHPStan extension
if (!class_exists(RuleTestCase::class)) {
    $phar = __DIR__ . '/../vendor/phpstan/phpstan/phpstan.phar';

    if (is_file($phar)) {
        Phar::loadPhar($phar, 'phpstan.phar');

        require_once 'phar://phpstan.phar/vendor/autoload.php';
    }
}
