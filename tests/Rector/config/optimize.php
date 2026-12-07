<?php

declare(strict_types=1);

use EugeneErg\RegularExpression\Rector\OptimizeRegularExpressionRector;
use Rector\Config\RectorConfig;

return RectorConfig::configure()->withRules([OptimizeRegularExpressionRector::class]);
