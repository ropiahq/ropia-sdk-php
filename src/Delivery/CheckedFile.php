<?php

declare(strict_types=1);

namespace Ropia\Delivery;

/** A file of its own: the ruleset and its mtime can change between two reads. */
final class CheckedFile
{
    public function __construct(private readonly string $path)
    {
    }

    public function read(): ?Checked
    {
        $parts = explode(' ', (string) @file_get_contents($this->path));

        return count($parts) === 3 && is_numeric($parts[2])
            ? new Checked($parts[0], (int) $parts[1], (float) $parts[2])
            : null;
    }

    /** Only while holding the ruleset's lock. */
    public function keep(Checked $word): void
    {
        $kept = $this->read();
        if ($kept?->environmentKey === $word->environmentKey && !$word->isLaterThan($kept->at)) {
            return;
        }
        $incoming = $this->path . '.' . getmypid();
        $written = $word->environmentKey . ' ' . $word->version . ' ' . sprintf('%.3F', $word->at);
        if (@file_put_contents($incoming, $written) === strlen($written)) {
            @chmod($incoming, 0600);
            if (@rename($incoming, $this->path)) {
                return;
            }
        }
        @unlink($incoming);
    }
}
