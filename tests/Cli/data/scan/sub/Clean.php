<?php

declare(strict_types=1);
use Illuminate\Support\Facades\Route;

preg_match('/^\\d+$/D', '1');

$match = preg_match(...);
$where = Route::get('/', static fn () => 1)->where(...);
