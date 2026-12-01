<?php

declare(strict_types=1);

namespace Ropia\Tests;

use ErrorException;

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/Suite.php';
require __DIR__ . '/helpers.php';
require __DIR__ . '/Canonical.php';
require __DIR__ . '/conformance.php';
require __DIR__ . '/FakeStream.php';
require __DIR__ . '/FakeRopia.php';
require __DIR__ . '/ruleset.php';
require __DIR__ . '/delivery.php';
require __DIR__ . '/store.php';
require __DIR__ . '/client.php';
require __DIR__ . '/events.php';
require __DIR__ . '/streaming.php';
require __DIR__ . '/connecting.php';
require __DIR__ . '/reporting.php';

// A warning in a customer's log is a defect, so the suite treats one as a failure.
set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
    if ((error_reporting() & $level) === 0) {
        return false;
    }

    throw new ErrorException($message, 0, $level, $file, $line);
});

$suite = new Suite();
conformance($suite);
documents($suite);
patches($suite);
aSparseDocumentIsRead($suite);
delivery($suite);
store($suite);
client($suite);
events($suite);
streaming($suite);
connecting($suite);
reporting($suite);
exit($suite->report());
