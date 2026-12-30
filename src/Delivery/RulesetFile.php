<?php

declare(strict_types=1);

namespace Ropia\Delivery;

final class RulesetFile
{
    public function __construct(private readonly string $path)
    {
    }

    public function read(): ?Snapshot
    {
        $held = @file_get_contents($this->path);
        if ($held === false || $held === '') {
            return null;
        }
        // No classes: a file the SDK did not write could otherwise build objects.
        $parts = @unserialize($held, ['allowed_classes' => false]);
        if (!is_array($parts) || !is_array($parts['document'] ?? null)) {
            return null;
        }

        // The mtime is when this was confirmed, so confirming only touches the file.
        return new Snapshot(
            $parts['document'],
            (float) @filemtime($this->path),
            revision: isset($parts['revision']) && is_int($parts['revision']) ? $parts['revision'] : 0,
        );
    }

    public function put(Snapshot $snapshot, int $revision): bool
    {
        $written = (string) serialize([
            'document' => $snapshot->document,
            // An earlier version sharing this directory reads it without looking.
            'pointerUrl' => null,
            'revision' => $revision,
        ]);
        $incoming = $this->path . '.' . getmypid();
        if (@file_put_contents($incoming, $written, LOCK_EX) === strlen($written)) {
            @chmod($incoming, 0600);
            if (@rename($incoming, $this->path)) {
                return true;
            }
        }
        @unlink($incoming);

        return false;
    }

    /** Only while holding the lock, or it is said of a file just replaced. */
    public function confirm(): void
    {
        @touch($this->path);
    }
}
