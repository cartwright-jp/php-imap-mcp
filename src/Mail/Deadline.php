<?php

declare(strict_types=1);

namespace Cartwright\ImapMcp\Mail;

use Closure;

/**
 * The request's time budget (config runtime.request_budget_sec, SPEC.md 9), so long operations can stop
 * early and return partial results with a cursor instead of hitting PHP's time limit.
 */
final class Deadline
{
    /** @var Closure(): float */
    private readonly Closure $clock;

    /**
     * @param (Closure(): float)|null $clock the current time in seconds; microtime(true) unless a test passes its own
     */
    public function __construct(private readonly float $expiresAt, ?Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    /**
     * @param (Closure(): float)|null $clock see __construct()
     */
    public static function in(float $seconds, ?Closure $clock = null): self
    {
        $clock ??= static fn (): float => microtime(true);

        return new self($clock() + $seconds, $clock);
    }

    /**
     * Seconds left; changes with the clock, so every call reads it again.
     *
     * @phpstan-impure
     */
    public function remaining(): float
    {
        return $this->expiresAt - ($this->clock)();
    }
}
