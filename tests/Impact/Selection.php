<?php

namespace Tests\Impact;

/**
 * The tests a set of changes picked, and why: one line per changed path, so a person can see a
 * surprising choice and correct the rule behind it.
 */
final class Selection
{
    public bool $everything = false;

    /** @var array<string, true> */
    private array $tests = [];

    /** @var list<string> */
    private array $reasons = [];

    /**
     * @param  list<string>  $tests
     */
    public function add(string $path, array $tests, string $why): void
    {
        foreach ($tests as $test) {
            $this->tests[$test] = true;
        }

        $this->reasons[] = "{$path}: {$why}";
    }

    public function addEverything(string $path, string $why): void
    {
        $this->everything = true;
        $this->reasons[] = "{$path}: every test, {$why}";
    }

    public function isEmpty(): bool
    {
        return ! $this->everything && $this->tests === [];
    }

    /**
     * @return list<string>
     */
    public function tests(): array
    {
        $tests = array_keys($this->tests);
        sort($tests);

        return $tests;
    }

    /**
     * @return list<string>
     */
    public function reasons(): array
    {
        return $this->reasons;
    }
}
