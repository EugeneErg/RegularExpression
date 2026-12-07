<?php

use EugeneErg\RegularExpression\RegularExpression;

function patterns(string $s): void
{
    preg_match('/[0-9][0-9][0-9][0-9]-(?:a|b)/', $s);
    preg_replace('#[0-9]+#i', '', $s);
    RegularExpression::fromPattern('/(?:x)+y/');
    new RegularExpression('[0-9]+', 'i');
    preg_match('/fine/', $s);
    preg_match($s, $s);
}

?>
-----
<?php

use EugeneErg\RegularExpression\RegularExpression;

function patterns(string $s): void
{
    preg_match('/\d{4}-[ab]/', $s);
    preg_replace('#\d+#', '', $s);
    RegularExpression::fromPattern('/x+y/');
    new RegularExpression('\d+', '');
    preg_match('/fine/', $s);
    preg_match($s, $s);
}

?>
