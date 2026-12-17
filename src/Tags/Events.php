<?php

namespace TransformStudios\Events\Tags;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Carbon\CarbonPeriod;
use Carbon\CarbonPeriodImmutable;
use Closure;
use Illuminate\Support\Collection;
use Statamic\Contracts\Query\Builder;
use Statamic\Entries\Entry;
use Statamic\Entries\EntryCollection;
use Statamic\Facades\Compare;
use Statamic\Facades\Site;
use Statamic\Support\Arr;
use Statamic\Tags\Concerns\OutputsItems;
use Statamic\Tags\Tags;
use TransformStudios\Events\Events as Generator;

class Events extends Tags
{
    use OutputsItems;

    public function between(): EntryCollection|array
    {
        return $this->output($this->generator()->between(
            from: CarbonImmutable::parse($this->params->get('from', now()))->startOfDay(),
            to: CarbonImmutable::parse($this->params->get('to'))->endOfDay()
        ));
    }

    public function calendar(): Collection
    {
        $currentLocale = CarbonImmutable::getLocale();
        CarbonImmutable::setLocale(Site::current()->locale());

        $month = $this->params->get('month', now()->englishMonth);
        $year = $this->params->get('year', now()->year);
        $timezone = Generator::resolveTimezone($this->params->get('timezone'));

        $from = parse_date($month.' '.$year)->shiftTimezone($timezone)->startOfMonth()->startOfWeek();
        $to = parse_date($month.' '.$year)->shiftTimezone($timezone)->endOfMonth()->endOfWeek();

        $emptyDates = $this->makeEmptyDates(from: $from, to: $to);

        $occurrences = $this
            ->generator()
            ->between(from: $from, to: $to)
            ->groupBy($this->spanningDays())
            // Drop days outside the grid so merge() can't append stray cells.
            ->only($emptyDates->keys())
            ->map(fn (EntryCollection $occurrences, string $date) => $this->day(date: $date, occurrences: $occurrences));

        $days = $this->output($emptyDates->merge($occurrences)->values());

        CarbonImmutable::setLocale($currentLocale);

        return $days;
    }

    public function daysOfWeek(): Collection
    {
        /*
            have to do this because Statamic sets the Carbon locale
            to the `lang` of the site, instead of the `locale`
        */
        $currentLocale = Carbon::getLocale();
        Carbon::setLocale(Site::current()->locale());

        $days = collect(CarbonPeriod::dates(now()->startOfWeek(), now()->endOfWeek()))
            ->map(fn (Carbon $date) => [
                'short' => $date->translatedFormat('D')[0],
                'medium' => $date->translatedFormat('D'),
                'long' => $date->translatedFormat('l'),
            ]);

        Carbon::setLocale($currentLocale);

        return $days;
    }

    public function downloadLink(): string
    {
        return route(
            'statamic.events.ics.show',
            Arr::removeNullValues([
                'collection' => $this->params->get('collection', 'events'),
                'date' => $this->params->has('date') ? CarbonImmutable::parse($this->params->get('date'))->toDateString() : null,
                'event' => $this->params->get('event'),
            ])
        );
    }

    public function in(): EntryCollection|array
    {
        return $this->output($this->generator()->between(
            from: now()->startOfDay(),
            to: now()->modify($this->params->get('next'))->endOfDay()
        ));
    }

    public function nowOrParam(): string
    {
        $monthYear = request('month', now()->englishMonth).' '.request('year', now()->year);

        $month = Carbon::parse($monthYear);

        if ($modify = $this->params->get('modify')) {
            $month->modify($modify);
        }

        return $month->format(format: $this->params->get('format'));
    }

    public function today(): EntryCollection|array
    {
        return $this->output(
            $this
                ->generator()
                ->between(
                    from: $this->params->bool(['ignore_finished', 'ignore_past']) ? now() : now()->startOfDay(),
                    to: now()->endOfDay()
                )
        );
    }

    public function upcoming(): EntryCollection|array
    {
        $limit = $this->params->int('limit');
        $occurrences = $this->generator()->upcoming($limit);

        if ($this->params->has('paginate')) {
            return $this->output($occurrences);
        }

        return $this->output($occurrences->take($limit));
    }

    private function addSpanningStartEnd(string $date, EntryCollection $occurrences): EntryCollection
    {
        return $occurrences->map(function (Entry $occurrence) use ($date) {
            if (! $occurrence->getSupplement('spanning')) {
                return $occurrence;
            }

            $start = $occurrence->getSupplement('start');
            $carbonDate = Carbon::parse($date)->shiftTimezone($start->timezone);
            $occurrence
                ->setSupplement('spanning_start', $start->isSameDay($carbonDate))
                ->setSupplement('spanning_end', $occurrence->getSupplement('end')->isSameDay($carbonDate));

            return clone $occurrence;
        });
    }

    private function day(string $date, EntryCollection $occurrences): array
    {
        return [
            'date' => $date,
            'occurrences' => $this->addSpanningStartEnd($date, $occurrences),
        ];
    }

    private function explodeTerms(array|Builder|string $terms): array
    {
        if (is_string($terms)) {
            return array_filter(explode('|', $terms));
        }

        if (Compare::isQueryBuilder($terms)) {
            return $terms->get();
        }

        return $terms;
    }

    private function generator(): Generator
    {
        return new Generator($this->params);
    }

    private function makeEmptyDates(CarbonInterface $from, CarbonInterface $to): Collection
    {
        $dates = collect();
        $currentDay = $from->copy()->toMutable();

        foreach (range(0, CarbonImmutable::parse($to)->diffInDays($from)) as $ignore) {
            $date = $currentDay->toDateString();
            $dates->put($date, [
                'date' => $date,
                'no_results' => true,
                'no_occurrences' => true,
                'empty' => true,
            ]);
            $currentDay->addDay();
        }

        return $dates;
    }

    private function spanningDays(): Closure
    {
        return function (Entry $occurrence) {
            $spanningDays = CarbonPeriodImmutable::between(
                $occurrence->getSupplement('start')->startOfDay(),
                $occurrence->getSupplement('end')->endOfDay()
            )->toArray();

            return collect($spanningDays)->map(fn (CarbonImmutable $date) => $date->toDateString())->all();
        };
    }
}
