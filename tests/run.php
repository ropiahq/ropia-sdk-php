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
require __DIR__ . '/config-types.php';
require __DIR__ . '/delivery.php';
require __DIR__ . '/schedule.php';
require __DIR__ . '/proving.php';
require __DIR__ . '/store.php';
require __DIR__ . '/options.php';
require __DIR__ . '/client.php';
require __DIR__ . '/killing.php';
require __DIR__ . '/allowing.php';
require __DIR__ . '/freshness.php';
require __DIR__ . '/shared-freshness.php';
require __DIR__ . '/busy-workers.php';
require __DIR__ . '/events.php';
require __DIR__ . '/streaming.php';
require __DIR__ . '/bindings.php';
require __DIR__ . '/writes.php';
require __DIR__ . '/patching.php';
require __DIR__ . '/frames.php';
require __DIR__ . '/connecting.php';
require __DIR__ . '/reporting.php';
require __DIR__ . '/privacy.php';
require __DIR__ . '/pooling.php';
require __DIR__ . '/poolfile.php';
require __DIR__ . '/batches.php';
require __DIR__ . '/tracking.php';
require __DIR__ . '/device.php';
require __DIR__ . '/signing.php';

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
configValuesKeepTheirType($suite);
maintenanceEndsWhenItSays($suite);
delivery($suite);
proofsWaitForAQuietMoment($suite);
store($suite);
clientOptions($suite);
client($suite);
killing($suite);
allowing($suite);
freshness($suite);
busyWorkers($suite);
sharedFreshness($suite);
events($suite);
streaming($suite);
bindings($suite);
writes($suite);
patching($suite);
frames($suite);
proving($suite);
connecting($suite);
reporting($suite);
privacy($suite);
pooling($suite);
poolfile($suite);
batches($suite);
tracking($suite);
device($suite);
signing($suite);
signedFactsAreMatchedOn($suite);
exit($suite->report());
