<?php

declare(strict_types=1);

use EugeneErg\RegularExpression\Rector\LiteralPregToStringFunctionRector;
use Rector\Config\RectorConfig;

return RectorConfig::configure()->withRules([LiteralPregToStringFunctionRector::class]);
