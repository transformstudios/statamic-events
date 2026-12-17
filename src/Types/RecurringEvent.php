<?php

namespace TransformStudios\Events\Types;

use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use RRule\RRule;
use RRule\RSet;
use Spatie\IcalendarGenerator\Enums\RecurrenceFrequency;
use Statamic\Fields\Values;

class RecurringEvent extends Event
{
    public function onSpecificDays(): array
    {
        return $this->specific_days ?? [];
    }

    public function interval(): int
    {
        return $this->interval ?? 1;
    }

    /**
     * @return ICalendarEvent[]
     */
    public function toICalendarEvents(): array
    {
        // DTSTART must be the first occurrence, which start_date isn't when specific_days skip it.
        if (is_null($first = $this->rule()[0])) {
            return [];
        }

        $event = $this->decorate($this->buildICalendarEvent(CarbonImmutable::instance($first)))
            ->rruleAsString($this->icsRule());

        if (! empty($dates = $this->excludedDates())) {
            $event->doNotRepeatOn($dates, withTime: ! $this->isAllDay());
        }

        return [$event];
    }

    protected function rule(bool $useEnd = false): RSet
    {
        $dtstart = $useEnd ? $this->end() : $this->start();

        $rule = [
            'dtstart' => $dtstart,
            'freq' => $this->frequency(),
            'interval' => $this->interval(),
        ];

        if ($end = $this->end_date) {
            $rule['until'] = CarbonImmutable::parse($end)->shiftTimezone($this->timezoneName())->endOfDay();
        }

        if (! empty($days = $this->byDays())) {
            $rule['byday'] = $days;
        }

        return tap(
            (new RSet)->addRRule($rule),
            fn (RSet $rset) => collect($this->exclude_dates)
                ->filter->date
                ->map(fn (Values $dateRow) => $this->toCarbonImmutable($dateRow->date)->setTimeFrom($dtstart))
                ->each(fn (CarbonImmutable $date) => $rset->addExDate($date))
        );
    }

    private function byDays(): array
    {
        return Arr::pluck($this->onSpecificDays(), 'rrule');
    }

    private function excludedDates(): array
    {
        return collect($this->exclude_dates)
            ->filter->date
            ->map(fn (Values $dateRow) => $this->toCarbonImmutable($dateRow->date))
            ->map->setTimeFromTimeString($this->startTime())
            // RFC 5545: DATE values take no TZID, and spatie only leaves it off for UTC.
            ->when($this->isAllDay(), fn (Collection $dates) => $dates->map->shiftTimezone('UTC'))
            ->all();
    }

    private function frequency(): int
    {
        return match ($this->recurrence->value()) {
            'daily' => RRule::DAILY,
            'weekly' => RRule::WEEKLY,
            'monthly' => RRule::MONTHLY,
            'yearly' => RRule::YEARLY,
            'every' => $this->periodToFrequency(),
            default => RRule::DAILY
        };
    }

    private function frequencyToRecurrence(): RecurrenceFrequency
    {
        return match ($this->frequency()) {
            RRule::DAILY => RecurrenceFrequency::Daily,
            RRule::WEEKLY => RecurrenceFrequency::Weekly,
            RRule::MONTHLY => RecurrenceFrequency::Monthly,
            RRule::YEARLY => RecurrenceFrequency::Yearly,
            default => RecurrenceFrequency::Daily
        };
    }

    // Built by hand: spatie only writes a UTC UNTIL from 3.3.6, which needs PHP 8.4.
    private function icsRule(): string
    {
        $rule = [
            'FREQ' => $this->frequencyToRecurrence()->value,
            'INTERVAL' => $this->interval(),
        ];

        if (! empty($days = $this->byDays())) {
            $rule['BYDAY'] = implode(',', $days);
        }

        if ($end = $this->end_date) {
            $until = CarbonImmutable::parse($end)->shiftTimezone($this->timezoneName())->endOfDay();

            $rule['UNTIL'] = $this->isAllDay() ? $until->format('Ymd') : $until->utc()->format('Ymd\THis\Z');
        }

        return collect($rule)->map(fn (string|int $value, string $key) => "{$key}={$value}")->implode(';');
    }

    private function periodToFrequency(): int
    {
        return match ($this->period->value()) {
            'days' => RRule::DAILY,
            'weeks' => RRule::WEEKLY,
            'months' => RRule::MONTHLY,
            'years' => RRule::YEARLY,
            default => RRule::DAILY
        };
    }
}
