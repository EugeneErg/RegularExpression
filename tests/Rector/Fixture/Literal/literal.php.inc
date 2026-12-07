<?php

function literal(string $s, int &$count): void
{
    preg_replace('/, /', '; ', $s);
    preg_replace('/abc/i', 'x', $s, -1, $count);
    preg_split('/::/', $s);
    preg_replace('/a.c/', 'x', $s);
    preg_replace('/abc/', '$0!', $s);
    preg_replace('/abc/u', 'x', $s);
    preg_replace('/abc/', 'x', $s, 1);
    preg_split('/,/', $s, -1, PREG_SPLIT_NO_EMPTY);
    preg_split('/,/i', $s);
}

?>
-----
<?php

function literal(string $s, int &$count): void
{
    str_replace(', ', '; ', $s);
    str_ireplace('abc', 'x', $s, $count);
    explode('::', $s);
    preg_replace('/a.c/', 'x', $s);
    preg_replace('/abc/', '$0!', $s);
    preg_replace('/abc/u', 'x', $s);
    preg_replace('/abc/', 'x', $s, 1);
    preg_split('/,/', $s, -1, PREG_SPLIT_NO_EMPTY);
    preg_split('/,/i', $s);
}

?>
