<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Twelve months that start on the same day every year, e.g. 6 April 2026 to 5 April 2027.
 */
final readonly class FinancialYear
{
    private function __construct(
        public CarbonImmutable $start,
        public CarbonImmutable $end,
    ) {
    }

    /**
     * The financial year a date falls in. Only the day and month of $startsOn count; without it the
     * financial year is the calendar year.
     */
    public static function containing(CarbonInterface $date, ?CarbonInterface $startsOn): self
    {
        $day = CarbonImmutable::parse($date->toDateString());
        $start = $day->setDate($day->year, $startsOn->month ?? 1, $startsOn->day ?? 1);

        return self::startingOn($start->gt($day) ? $start->subYear() : $start);
    }

    private static function startingOn(CarbonImmutable $start): self
    {
        return new self($start, $start->addYear()->subDay());
    }

    public function previous(): self
    {
        return self::startingOn($this->start->subYear());
    }

    public function next(): self
    {
        return self::startingOn($this->start->addYear());
    }

    public function isCalendarYear(): bool
    {
        return $this->start->dayOfYear === 1;
    }

    /**
     * "2026/27", or "2026" for a calendar year.
     */
    public function label(): string
    {
        return $this->isCalendarYear()
            ? (string) $this->start->year
            : $this->start->year . '/' . $this->end->format('y');
    }
}
