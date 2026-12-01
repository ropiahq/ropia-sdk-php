<?php

declare(strict_types=1);

namespace Ropia\Tests;

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/Suite.php';
require __DIR__ . '/Canonical.php';
require __DIR__ . '/conformance.php';
require __DIR__ . '/FakeRopia.php';
require __DIR__ . '/ruleset.php';
require __DIR__ . '/delivery.php';

$suite = new Suite();
conformance($suite);
documents($suite);
patches($suite);
delivery($suite);
exit($suite->report());
