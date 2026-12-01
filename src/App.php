<?php

declare(strict_types=1);

namespace Ropia;

use InvalidArgumentException;

/** How this process names itself in the console's SDK Health. */
final class App
{
    private const NAME = '/^[A-Za-z0-9._-]{1,100}$/';
    private const REGION = '/^[A-Za-z0-9._-]{0,64}$/';
    private const PRINTABLE = '/^[\x20-\x7e]+$/';

    /**
     * @param string $name Your application's name, as the console shows it:
     * 1 to 100 of `A-Z a-z 0-9 . _ -`.
     * @param string|null $instanceId Identifies this running copy of your
     * application. Defaults to the host name, which is one value for a whole
     * pool of workers; do not put the process id in it, or Ropia would count
     * every worker as its own runtime.
     * @param string|null $instanceName Shown in the console instead of the
     * instance id.
     * @param string|null $region Where this copy runs, such as `eu-west-1`.
     * @throws InvalidArgumentException If any of them is not the shape the
     * console can show, said plainly enough to fix without looking anything up.
     */
    public function __construct(
        public readonly string $name,
        public readonly ?string $instanceId = null,
        public readonly ?string $instanceName = null,
        public readonly ?string $region = null,
    ) {
        if (preg_match(self::NAME, $name) !== 1) {
            throw new InvalidArgumentException('app name must be 1 to 100 characters, and only letters, digits, full stops, underscores and hyphens.');
        }
        if ($instanceId !== null && (preg_match(self::PRINTABLE, $instanceId) !== 1 || strlen($instanceId) > 200)) {
            throw new InvalidArgumentException('app instanceId must be 1 to 200 plain characters.');
        }
        if ($instanceName !== null && (preg_match(self::PRINTABLE, $instanceName) !== 1 || strlen($instanceName) > 100)) {
            throw new InvalidArgumentException('app instanceName must be 1 to 100 plain characters.');
        }
        if ($region !== null && preg_match(self::REGION, $region) !== 1) {
            throw new InvalidArgumentException('app region must be at most 64 characters, and only letters, digits, full stops, underscores and hyphens.');
        }
    }

    /**
     * What to report as this pool's host id, unless a worker has already
     * settled one.
     *
     * @return string What the application named, else this machine's host
     * name, which every worker on it shares. A machine that will not say its
     * name gets a made-up id, which the store then keeps so the workers still
     * agree on one.
     */
    public function proposedHostId(): string
    {
        if ($this->instanceId !== null) {
            return $this->instanceId;
        }
        $host = gethostname();
        if ($host === false || $host === '') {
            return 'php-' . bin2hex(random_bytes(8));
        }

        return substr((string) preg_replace('/[^\x20-\x7e]/', '_', $host), 0, 200);
    }
}
