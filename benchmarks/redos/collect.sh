#!/bin/sh
# The patterns of the projects, one JSON object a line: collect.sh <directory>
set -e
here=$(cd "$(dirname "$0")" && pwd)
mkdir -p "$1" && cd "$1"
: > all.jsonl

for project in composer/composer nette/utils guzzle/guzzle Seldaek/monolog twigphp/Twig laravel/framework WordPress/WordPress \
    phpmyadmin/phpmyadmin symfony/symfony drupal/drupal PrestaShop/PrestaShop magento/magento2 mediawiki/core joomla/joomla-cms \
    matomo-org/matomo nextcloud/server cakephp/cakephp yiisoft/yii2 PHP-CS-Fixer/PHP-CS-Fixer rectorphp/rector-src \
    sebastianbergmann/phpunit phpstan/phpstan-src filamentphp/filament nikic/PHP-Parser doctrine/orm slimphp/Slim moodle/moodle
do
    git clone -q --depth 1 "https://github.com/$project" project
    php -d memory_limit=2G "$here/collect.php" project "$project" >> all.jsonl
    rm -rf project
done

sort -u all.jsonl > patterns.jsonl
wc -l patterns.jsonl
