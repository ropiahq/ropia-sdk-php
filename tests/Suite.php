<?php

declare(strict_types=1);

namespace Ropia\Tests;

/** A plain test runner: enough to say which check failed and why, with nothing to install. */
final class Suite
{
    private int $passed = 0;

    /** @var list<string> */
    private array $failures = [];

    private string $group = '';

    public function group(string $name): void
    {
        $this->group = $name;
    }

    /** Records one check. */
    public function check(bool $held, string $what, string $detail = ''): void
    {
        if ($held) {
            $this->passed++;

            return;
        }
        $this->failures[] = rtrim($this->group . ': ' . $what . ($detail === '' ? '' : ' — ' . $detail));
    }

    /** Records that two values must be the same, printing both when they are not. */
    public function same(mixed $expected, mixed $actual, string $what): void
    {
        $this->check(
            $expected === $actual,
            $what,
            $expected === $actual ? '' : 'expected ' . self::show($expected) . ', got ' . self::show($actual),
        );
    }

    /** Prints the result and returns the exit status: 0 when everything passed. */
    public function report(): int
    {
        foreach ($this->failures as $failure) {
            echo "FAIL  $failure\n";
        }
        $failed = count($this->failures);
        echo sprintf("%d checks, %d passed, %d failed\n", $this->passed + $failed, $this->passed, $failed);

        return $failed === 0 ? 0 : 1;
    }

    private static function show(mixed $value): string
    {
        return is_string($value) ? '"' . $value . '"' : (string) json_encode($value);
    }
}
