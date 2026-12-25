<?php

namespace BankImport;

/**
 * Time left for repeating a step within one request (docs/specs/tryb-uzgadniaj.md §39.3, WY-2): a request that
 * reaches PHP's max_execution_time ends in the middle with error 500, so the next step starts only when the
 * longest step so far would still fit. Measured by the clock, so waiting for the database counts too.
 */
final class TimeBudget
{
    /** Share of the time limit that may be used; the rest is for finishing the request. */
    public const SAFE_PERCENT = 80;
    /** Assumed limit when PHP has none: PHP's own default for web requests. */
    public const DEFAULT_SECONDS = 30;
    /** A longer PHP limit is not used up: web servers and proxies commonly give up waiting after a minute. */
    public const MAX_SECONDS = 60;

    private float $endsAt;
    private float $lastAsked;
    private float $longestStep = 0.0;
    /** @var callable(): float */
    private $clock;

    /**
     * @param float         $startedAt        start of the request; the time until the first question counts as a step
     * @param int           $maxExecutionTime PHP's limit in seconds, 0 = none
     * @param callable|null $clock            seconds as microtime(true) gives them
     */
    public function __construct(float $startedAt, int $maxExecutionTime, ?callable $clock = null)
    {
        $seconds = $maxExecutionTime > 0 ? min($maxExecutionTime, self::MAX_SECONDS) : self::DEFAULT_SECONDS;
        $this->endsAt = $startedAt + $seconds * self::SAFE_PERCENT / 100;
        $this->lastAsked = $startedAt;
        $this->clock = $clock ?? static fn(): float => microtime(true);
    }

    public static function ofRequest(): self
    {
        return new self((float) $_SERVER['REQUEST_TIME_FLOAT'], (int) ini_get('max_execution_time'));
    }

    /** Asked before each step: whether it fits when it takes as long as the longest one so far. */
    public function allowsAnother(): bool
    {
        $now = ($this->clock)();
        $this->longestStep = max($this->longestStep, $now - $this->lastAsked);
        $this->lastAsked = $now;
        return $now + $this->longestStep <= $this->endsAt;
    }
}
