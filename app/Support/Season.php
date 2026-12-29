<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * A finance season. Every team's season runs August 1 to July 31.
 * Identified by the year it starts in: 2026 is Aug 1, 2026 to Jul 31, 2027.
 */
final class Season
{
    public function __construct(public readonly int $startYear) {}

    public static function current(): self
    {
        return self::forDate(CarbonImmutable::now());
    }

    public static function forDate(CarbonInterface $date): self
    {
        return new self($date->month >= 8 ? $date->year : $date->year - 1);
    }

    public function start(): CarbonImmutable
    {
        return CarbonImmutable::create($this->startYear, 8, 1)->startOfDay();
    }

    public function end(): CarbonImmutable
    {
        return CarbonImmutable::create($this->startYear + 1, 7, 31)->endOfDay();
    }

    public function contains(CarbonInterface $date): bool
    {
        return $date->betweenIncluded($this->start(), $this->end());
    }

    /** e.g. "2026–27" */
    public function label(): string
    {
        return $this->startYear.'–'.substr((string) ($this->startYear + 1), -2);
    }

    public function toArray(): array
    {
        return [
            'start_year' => $this->startYear,
            'label' => $this->label(),
            'start' => $this->start()->toDateString(),
            'end' => $this->end()->toDateString(),
        ];
    }
}
