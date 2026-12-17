<?php

namespace TransformStudios\Events\Tests\Types;

use Carbon\Carbon;
use Spatie\IcalendarGenerator\Components\Calendar;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Facades\Entry;
use TransformStudios\Events\EventFactory;
use TransformStudios\Events\Events;
use TransformStudios\Events\Types\RecurringEvent;
use TransformStudios\Events\Types\SingleDayEvent;

test('falls back to default timezone when entry has invalid timezone value', function () {
    $recurringEntry = Entry::make()
        ->collection('events')
        ->data([
            'start_date' => Carbon::now()->toDateString(),
            'start_time' => '11:00',
            'recurrence' => 'daily',
            'end_date' => Carbon::now()->addDays(2)->toDateString(),
            'timezone' => 'est',
        ]);

    $event = EventFactory::createFromEntry($recurringEntry);

    expect($event->nextOccurrences())->not->toBeEmpty();
});

test('can create recurring event', function () {
    $recurringEntry = Entry::make()
        ->collection('events')
        ->data([
            'start_date' => Carbon::now()->toDateString(),
            'start_time' => '11:00',
            'recurrence' => 'daily',
        ]);

    $event = EventFactory::createFromEntry($recurringEntry);

    expect($event instanceof RecurringEvent)->toBeTrue();
    expect($event->isRecurring())->toBeTrue();
    expect($event->isMultiDay())->toBeFalse();
});

test('wont create recurring event when multi day', function () {
    $recurringEntry = Entry::make()
        ->collection('events')
        ->data([
            'start_date' => Carbon::now()->toDateString(),
            'start_time' => '11:00',
            'recurrence' => 'multi_day',
        ]);

    $event = EventFactory::createFromEntry($recurringEntry);

    expect($event instanceof SingleDayEvent)->toBeTrue();
    expect($event->isRecurring())->toBeFalse();
    expect($event->isMultiDay())->toBeFalse();
});

test('can show last occurrence when no end time', function () {
    Carbon::setTestNow(now()->setTimeFromTimeString('10:00'));

    $recurringEntry = tap(Entry::make()
        ->collection('events')
        ->data([
            'start_date' => Carbon::now()->addDays(1)->toDateString(),
            'start_time' => '22:00',
            'recurrence' => 'daily',
            'end_date' => Carbon::now()->addDays(2)->toDateString(),
            'timezone' => 'America/Chicago',
        ]))->save();

    $occurrences = Events::fromCollection(handle: 'events')
        ->between(Carbon::now(), Carbon::now()->addDays(5)->endOfDay());

    expect($occurrences)->toHaveCount(2);
});

test('can generate monthly by day occurrences', function () {
    Carbon::setTestNow(Carbon::parse('Jan 29 2025 10:00am'));

    $recurringEntry = tap(Entry::make()
        ->collection('events')
        ->data([
            'start_date' => Carbon::now()->addDays(1)->toDateString(),
            'start_time' => '22:00',
            'recurrence' => 'monthly',
            'end_date' => Carbon::now()->addMonths(3)->toDateString(),
            'timezone' => 'America/Chicago',
            'specific_days' => ['first_sunday', 'last_wednesday'],
        ]))->save();

    $occurrences = Events::fromCollection(handle: 'events')
        ->between(Carbon::now(), Carbon::now()->addMonths(4));

    expect($occurrences)->toHaveCount(5);
});

test('recurring ics writes specific days as BYDAY', function () {
    expect(officeHoursIcs())->toContain('RRULE:FREQ=MONTHLY;INTERVAL=1;BYDAY=2TU;UNTIL=20271231T235959Z');
});

test('recurring ics writes exclude dates as EXDATE', function () {
    expect(officeHoursIcs())->toContain("EXDATE;TZID=Europe/London;VALUE=DATE-TIME:20270810T100000\r\n");
});

test('all day recurring ics writes exclude dates as dates', function () {
    expect(officeHoursIcs(['all_day' => true]))->toContain("EXDATE;VALUE=DATE:20270810\r\n");
});

test('recurring ics starts on the first occurrence when the start date is not one', function () {
    expect(officeHoursIcs(['start_date' => '2027-01-01']))->toContain('DTSTART;TZID=Europe/London:20270112T100000');
});

test('occurrences skip exclude dates', function () {
    $dates = officeHours()
        ->occurrencesBetween('2027-01-01', '2027-12-31')
        ->map(fn (EntryContract $occurrence) => $occurrence->start->toDateString());

    expect($dates)->toHaveCount(11)->not->toContain('2027-08-10');
});

test('next occurrences skip exclude dates', function () {
    Carbon::setTestNow('2027-07-20 12:00');

    expect(officeHours()->nextOccurrences()->first()->start->toDateString())->toBe('2027-09-14');
});

test('does not occur on an exclude date', function () {
    expect(officeHours()->occursOnDate('2027-08-10'))->toBeFalse();
});

test('recurring ics starts after an excluded start date', function () {
    expect(officeHoursIcs(['exclude_dates' => [['date' => '2027-01-12']]]))
        ->toContain('DTSTART;TZID=Europe/London:20270209T100000');
});

function officeHoursIcs(array $data = []): string
{
    return Calendar::create()->event(officeHours($data)->toICalendarEvents())->get();
}

function officeHours(array $data = []): RecurringEvent
{
    return EventFactory::createFromEntry(Entry::make()
        ->collection('events')
        ->id('office-hours')
        ->data([
            'title' => 'Office Hours',
            'recurrence' => 'monthly',
            'specific_days' => ['second_tuesday'],
            'start_date' => '2027-01-12',
            'end_date' => '2027-12-31',
            'start_time' => '10:00',
            'end_time' => '11:00',
            'timezone' => 'Europe/London',
            'exclude_dates' => [['date' => '2027-08-10']],
            ...$data,
        ]));
}
