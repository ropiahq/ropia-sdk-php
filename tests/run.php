<?php

declare(strict_types=1);

namespace Ropia\Tests;

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/Suite.php';
require __DIR__ . '/conformance.php';

$suite = new Suite();
conformance($suite);
exit($suite->report());
