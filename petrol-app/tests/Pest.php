<?php

use Tests\ConcurrencyTestCase;
use Tests\TestCase;

pest()->extend(TestCase::class)->in('Feature', 'Unit');
pest()->extend(ConcurrencyTestCase::class)->in('Concurrency');

require_once __DIR__.'/Helpers.php';
