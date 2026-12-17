<?php

namespace TransformStudios\Events\Types;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use RRule\RRule;
use RRule\RSet;
use TransformStudios\Events\Dictionaries\MonthDayRecurrence;

class RecurringEvent extends Event
{
    public function onSpecificDays(): array
    {
        $dictionary = app(MonthDayRecurrence::class);

        return collect($this->event->value('specific_days'))
            ->map(fn (string $key) => $dictionary->get($key)?->data())
            ->filter()
            ->all();
    }

    public function interval(): int
    {
        return (int) ($this->event->value('interval') ?? 1);
    }

    /**
     * @return ICalendarEvent[]
     */
    public function toICalendarEvents(): array
    {
        $rule = $this->rule();

        // DTSTART must be the first occurrence, which start_date isn't when specific_days or exclude_dates skip it.
        if (is_null($first = $rule[0])) {
            return [];
        }

        return [
            $this->decorate($this->buildICalendarEvent(CarbonImmutable::instance($first)))
                ->rruleAsString($this->icsRule($rule))
                ->doNotRepeatOn($this->icsExcludedDates($rule), withTime: ! $this->isAllDay()),
        ];
    }

    protected function rule(bool $useEnd = false): RSet
    {
        $dtstart = $useEnd ? $this->end() : $this->start();

        $rule = [
            'dtstart' => $dtstart,
            'freq' => $this->frequency(),
            'interval' => $this->interval(),
        ];

        if ($end = $this->event->value('end_date')) {
            $rule['until'] = CarbonImmutable::parse($end)->shiftTimezone($this->timezoneName())->endOfDay();
        }

        if (! empty($days = Arr::pluck($this->onSpecificDays(), 'rrule'))) {
            $rule['byday'] = $days;
        }

        return tap(
            (new RSet)->addRRule($rule),
            fn (RSet $rset) => collect($this->event->value('exclude_dates'))
                ->pluck('date')
                ->filter()
                ->map(fn (string $date) => $this->toCarbonImmutable($date)->setTimeFrom($dtstart))
                ->each(fn (CarbonImmutable $date) => $rset->addExDate($date))
        );
    }

    private function frequency(): int
    {
        return match ($this->event->value('recurrence')) {
            'daily' => RRule::DAILY,
            'weekly' => RRule::WEEKLY,
            'monthly' => RRule::MONTHLY,
            'yearly' => RRule::YEARLY,
            'every' => $this->periodToFrequency(),
            default => RRule::DAILY
        };
    }

    private function icsExcludedDates(RSet $rule): array
    {
        return collect($rule->getExDates())
            ->map(fn (DateTimeInterface $date) => CarbonImmutable::instance($date))
            // RFC 5545: DATE values take no TZID, and spatie only leaves it off for UTC.
            ->when($this->isAllDay(), fn (Collection $dates) => $dates->map->shiftTimezone('UTC'))
            ->all();
    }

    // Built by hand: spatie only writes a UTC UNTIL from 3.3.6, which needs PHP 8.4.
    private function icsRule(RSet $rule): string
    {
        $parts = $rule->getRRules()[0]->getRule();

        return collect([
            'FREQ' => collect(RRule::FREQUENCIES)->search($parts['FREQ']),
            'INTERVAL' => $parts['INTERVAL'],
            'BYDAY' => implode(',', $parts['BYDAY'] ?? []),
            'UNTIL' => $this->icsUntil($parts['UNTIL']),
        ])->filter()->map(fn (string|int $value, string $key) => "{$key}={$value}")->implode(';');
    }

    private function icsUntil(?CarbonImmutable $until): ?string
    {
        if (is_null($until)) {
            return null;
        }

        return $this->isAllDay() ? $until->format('Ymd') : $until->utc()->format('Ymd\THis\Z');
    }

    private function periodToFrequency(): int
    {
        return match ($this->event->value('period')) {
            'days' => RRule::DAILY,
            'weeks' => RRule::WEEKLY,
            'months' => RRule::MONTHLY,
            'years' => RRule::YEARLY,
            default => RRule::DAILY
        };
    }
}
