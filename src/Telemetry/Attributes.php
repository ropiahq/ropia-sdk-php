<?php

declare(strict_types=1);

namespace Ropia\Telemetry;

/**
 * Which attribute names the contexts carried, and of what type.
 *
 * Names and types only. No value from a context is ever read in here, which is
 * what lets the console show that a rule is matching on `country` without
 * Ropia ever learning that someone is in Ghana.
 */
final class Attributes
{
    private const MAX_ATTRIBUTES = 200;
    private const MAX_NESTING = 8;
    private const MAX_KEY_LENGTH = 200;

    /** @param array<string, int> $seen How many contexts carried each, by type and name. */
    public function __construct(private array $seen = [])
    {
    }

    /**
     * Walks one context.
     *
     * @param array<string, mixed> $context
     */
    public function look(array $context): void
    {
        $this->walk('', $context, 0);
    }

    /** Takes in what another process counted. */
    public function absorb(self $other): void
    {
        foreach ($other->seen as $id => $count) {
            if (isset($this->seen[$id])) {
                $this->seen[$id] += $count;
            } elseif (count($this->seen) < self::MAX_ATTRIBUTES) {
                $this->seen[$id] = $count;
            }
        }
    }

    /**
     * @param int $contexts How many contexts were looked at, which is the most
     * any one attribute can have been seen in.
     * @return list<array{key: string, seenCount: int, type: string}>
     */
    public function reported(int $contexts): array
    {
        $reported = [];
        foreach ($this->seen as $id => $count) {
            $split = strpos($id, "\n");
            $key = substr($id, (int) $split + 1);
            if ($key !== '' && strlen($key) <= self::MAX_KEY_LENGTH) {
                $reported[] = ['key' => $key, 'seenCount' => min($count, $contexts), 'type' => substr($id, 0, (int) $split)];
            }
        }

        return $reported;
    }

    /** @return array<string, int> */
    public function held(): array
    {
        return $this->seen;
    }

    /** @param array<string, mixed> $object */
    private function walk(string $prefix, array $object, int $depth): void
    {
        foreach ($object as $key => $value) {
            if (is_array($value)) {
                if (!array_is_list($value) && $depth < self::MAX_NESTING) {
                    $this->walk($prefix . $key . '.', $value, $depth + 1);
                }
                continue;
            }
            $type = match (true) {
                is_string($value) => 'string',
                is_int($value), is_float($value) => 'number',
                is_bool($value) => 'boolean',
                default => null,
            };
            if ($type === null) {
                continue;
            }
            $id = $type . "\n" . $prefix . $key;
            if (isset($this->seen[$id])) {
                $this->seen[$id]++;
            } elseif (count($this->seen) < self::MAX_ATTRIBUTES) {
                $this->seen[$id] = 1;
            }
        }
    }
}
