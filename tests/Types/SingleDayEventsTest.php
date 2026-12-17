<?php

namespace TransformStudios\Events\Tests\Types;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\CarbonTimeZone;
use Illuminate\Support\Facades\Date;
use Statamic\Facades\Entry;
use TransformStudios\Events\EventFactory;
use TransformStudios\Events\Types\SingleDayEvent;

test('can create single event', function () {
    $entry = Entry::make()
        ->collection('events')
        ->data([
            'start_date' => Carbon::now()->toDateString(),
            'start_time' => '11:00',
            'end_time' => '12:00',
            'timezone' => 'America/Vancouver',
        ]);

    $event = EventFactory::createFromEntry($entry);

    expect($event instanceof SingleDayEvent)->toBeTrue();
    expect($event->isRecurring())->toBeFalse();
    expect($event->isMultiDay())->toBeFalse();
    expect($event->hasEndTime())->toBeTrue();
    expect($event->start()->timezone)->toEqual(new CarbonTimeZone('America/Vancouver'));
    expect($event->end()->timezone)->toEqual(new CarbonTimeZone('America/Vancouver'));
});

test('falls back to default timezone when entry has invalid timezone value', function () {
    $entry = Entry::make()
        ->collection('events')
        ->data([
            'start_date' => Carbon::now()->toDateString(),
            'start_time' => '11:00',
            'end_time' => '12:00',
            'timezone' => 'est',
        ]);

    $event = EventFactory::createFromEntry($entry);

    expect($event->start()->timezone)->toEqual(new CarbonTimeZone('UTC'));
    expect($event->end()->timezone)->toEqual(new CarbonTimeZone('UTC'));
});

test('can create single all day event', function () {
    $entry = Entry::make()
        ->collection('events')
        ->data([
            'start_date' => Carbon::now()->toDateString(),
            'all_day' => true,
        ]);

    $event = EventFactory::createFromEntry($entry);

    expect($event instanceof SingleDayEvent)->toBeTrue();
    expect($event->isAllDay())->toBeTrue();
});

test('end is end of day when no end time', function () {
    Carbon::setTestNow(now());

    $entry = Entry::make()
        ->collection('events')
        ->data([
            'start_date' => Carbon::now()->toDateString(),
            'start_time' => '11:00',
        ]);

    $event = EventFactory::createFromEntry($entry);

    expect($event->endTime())->toEqual('23:59:59');
    $nextOccurrences = $event->nextOccurrences();

    expect($nextOccurrences[0]->has_end_time)->toBeFalse();
    expect($nextOccurrences[0]->end)->toEqual(now()->endOfDay()->setMicrosecond(0));
});

test('empty occurrences if now after end date', function () {
    $recurringEntry = Entry::make()
        ->collection('events')
        ->data([
            'start_date' => Carbon::now()->toDateString(),
            'start_time' => '11:00',
            'end_time' => '12:00',
        ]);

    $event = EventFactory::createFromEntry($recurringEntry);

    Carbon::setTestNow(now()->addDays(1));
    $nextOccurrences = $event->nextOccurrences();

    expect($nextOccurrences)->toBeEmpty();
});

test('can generate next day if now is before', function () {
    $startDate = CarbonImmutable::now()->setTimeFromTimeString('11:00');

    $recurringEntry = Entry::make()
        ->collection('events')
        ->data([
            'start_date' => $startDate->toDateString(),
            'start_time' => '11:00',
            'end_time' => '12:00',
        ]);

    $event = EventFactory::createFromEntry($recurringEntry);

    Carbon::setTestNow($startDate->setTimeFromTimeString('10:59:00'));

    $nextOccurrences = $event->nextOccurrences(2);

    expect($nextOccurrences)->toHaveCount(1);

    expect($nextOccurrences->first()->start)->toEqual($startDate);
});

test('can generate next occurrence if now is during', function () {
    $startDate = CarbonImmutable::now()->setTimeFromTimeString('11:00');
    $single = Entry::make()
        ->collection('events')
        ->data([
            'start_date' => $startDate->toDateString(),
            'start_time' => '11:00',
            'end_time' => '12:00',
        ]);

    $singleNoEndTime = Entry::make()
        ->collection('events')
        ->data([
            'start_date' => $startDate->toDateString(),
            'start_time' => '11:00',
        ]);

    Carbon::setTestNow($startDate->addMinutes(10));

    $event = EventFactory::createFromEntry($single);
    $noEndTimeEvent = EventFactory::createFromEntry($singleNoEndTime);
    $nextOccurrences = $event->nextOccurrences();

    expect($nextOccurrences[0]->start)->toEqual($startDate);
    expect($noEndTimeEvent->nextOccurrences()[0]->start)->toEqual($startDate);
});

test('can supplement no end time', function () {
    $startDate = CarbonImmutable::now()->setTimeFromTimeString('11:00');
    $noEndTimeEntry = Entry::make()
        ->collection('events')
        ->data([
            'start_date' => $startDate->toDateString(),
            'start_time' => '11:00',
        ]);

    Carbon::setTestNow($startDate->addMinutes(10));

    $event = EventFactory::createFromEntry($noEndTimeEntry);
    $nextOccurrences = $event->nextOccurrences();

    expect($nextOccurrences[0]->has_end_time)->toBeFalse();
});

it('queries occurrences based on timezone', function () {
    $utcDate = Date::parse('2026-03-26 11am')->toImmutable();
    $laDate = $utcDate->shiftTimezone('America/Los_Angeles');

    $entry = makeEvent([
        'start_date' => '2026-03-26',
        'timezone' => 'America/Los_Angeles',
        'start_time' => '05:00',
        'end_time' => '23:00',
    ]);

    $events1 = EventFactory::createFromEntry($entry)->occurrencesBetween($utcDate->startOfDay(), $utcDate->endOfDay());
    $events2 = EventFactory::createFromEntry($entry)->occurrencesBetween($laDate->startOfDay(), $laDate->endOfDay());

    expect($events1)->toHaveCount(1);
    expect($events2)->toHaveCount(1);
});

it('retrieves occurrences that span days in different timezone than event', function ($from, $to, $count) {
    $entry = Entry::make()
        ->collection('events')
        ->data([
            'start_date' => '2026-03-26',
            'timezone' => 'America/Los_Angeles',
            'start_time' => '05:00',
            'end_time' => '23:00',
        ]);

    expect(EventFactory::createFromEntry($entry))->occurrencesBetween($from, $to)->toHaveCount($count);
})->with([
    [CarbonImmutable::parse('2026-03-26 00:00'), CarbonImmutable::parse('2026-03-27 23:59:59'), 1],
    [CarbonImmutable::parse('2026-03-26 00:00'), CarbonImmutable::parse('2026-03-26 23:59:59'), 1],
]);

test('evening event is still upcoming after the utc date rolls over', function () {
    $entry = Entry::make()
        ->collection('events')
        ->data([
            'start_date' => '2026-10-02',
            'start_time' => '19:00',
            'end_time' => '21:00',
            'timezone' => 'America/Los_Angeles',
        ]);

    $event = EventFactory::createFromEntry($entry);

    Carbon::setTestNow(CarbonImmutable::parse('2026-10-03 01:00:00'));

    $next = $event->nextOccurrences();

    expect($next)->toHaveCount(1)
        ->and($next->first()->start->format('Y-m-d H:i'))->toBe('2026-10-02 19:00')
        ->and($next->first()->start->timezone->getName())->toBe('America/Los_Angeles');

    Carbon::setTestNow(CarbonImmutable::parse('2026-10-03 05:00:00'));

    expect($event->nextOccurrences())->toBeEmpty();
});
