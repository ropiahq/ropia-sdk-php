<?php

declare(strict_types=1);

namespace Ropia\Delivery;

/**
 * A store that also keeps the word each heartbeat brings, so that workers
 * sharing it do not see their rules age.
 */
interface Dated extends Store
{
    /** Ignore word about other rules than those held, or older than the word kept. */
    public function checked(Checked $word): void;
}
