<?php

namespace TransformStudios\Events\Tests;

use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
use TransformStudios\Events\Events;

beforeEach(function () {
    Site::setSites([
        'default' => ['name' => 'English', 'locale' => 'en_US', 'url' => '/'],
        'ar' => ['name' => 'Arabic', 'locale' => 'ar', 'url' => '/ar/'],
    ]);

    $this->collection->sites(['default', 'ar'])->save();

    Carbon::setTestNow('2026-08-15 10:00:00');
});

test('includes localized events that inherit start_date from the origin', function () {
    $origin = Entry::make()
        ->collection('events')
        ->locale('default')
        ->slug('art-collective')
        ->data([
            'title' => 'Collective Art Activities',
            'start_date' => '2026-08-31',
            'start_time' => '14:00',
            'end_time' => '16:00',
            'timezone' => 'America/Los_Angeles',
        ]);
    $origin->save();

    $localized = $origin->makeLocalization('ar');
    $localized->set('title', 'أنشطة فنية جماعية');
    $localized->save();

    expect($localized->has('start_date'))->toBeFalse()
        ->and($localized->get('start_date'))->toBeNull()
        ->and($localized->value('start_date'))->toBe('2026-08-31');

    Site::setCurrent('ar');

    $occurrences = Events::fromCollection('events')
        ->site('ar')
        ->between(
            CarbonImmutable::parse('2026-08-01')->startOfDay(),
            CarbonImmutable::parse('2026-08-31')->endOfDay()
        );

    expect($occurrences)->toHaveCount(1)
        ->and($occurrences->first()->title)->toBe('أنشطة فنية جماعية')
        ->and($occurrences->first()->start->toDateString())->toBe('2026-08-31');
});

test('localized events use the timezone of the origin', function () {
    $origin = Entry::make()
        ->collection('events')
        ->locale('default')
        ->slug('art-collective')
        ->data([
            'title' => 'Collective Art Activities',
            'start_date' => '2026-08-31',
            'start_time' => '14:00',
            'end_time' => '16:00',
            'timezone' => 'America/Los_Angeles',
        ]);
    $origin->save();

    $origin->makeLocalization('ar')->save();

    Site::setCurrent('ar');

    $occurrence = Events::fromCollection('events')
        ->site('ar')
        ->between(
            CarbonImmutable::parse('2026-08-31')->startOfDay(),
            CarbonImmutable::parse('2026-08-31')->endOfDay()
        )
        ->first();

    expect($occurrence->locale())->toBe('ar')
        ->and($occurrence->start->toIso8601String())->toBe('2026-08-31T21:00:00+00:00');
});

test('still drops localized events whose origin start date is in the past', function () {
    $origin = Entry::make()
        ->collection('events')
        ->locale('default')
        ->slug('past-event')
        ->data([
            'title' => 'Past Event',
            'start_date' => '2026-07-01',
            'start_time' => '14:00',
        ]);
    $origin->save();

    $localized = $origin->makeLocalization('ar');
    $localized->set('title', 'حدث سابق');
    $localized->save();

    Site::setCurrent('ar');

    expect(
        Events::fromCollection('events')->site('ar')->upcoming(1)
    )->toBeEmpty();
});

test('localized ics inherits location and online url from the origin', function () {
    $origin = Entry::make()
        ->collection('events')
        ->locale('default')
        ->slug('hybrid-event')
        ->data([
            'title' => 'Hybrid Event',
            'start_date' => '2026-08-31',
            'start_time' => '14:00',
            'end_time' => '16:00',
            'location' => [
                'name' => 'City Hall',
                'coordinates' => ['latitude' => 40, 'longitude' => 50],
            ],
            'online_url' => 'https://zoom.us/j/123',
        ]);
    $origin->save();

    $localized = $origin->makeLocalization('ar');
    $localized->set('title', 'حدث مختلط');
    $localized->save();

    $content = $this->get(route('statamic.events.ics.show', [
        'date' => '2026-08-31',
        'event' => $localized->id(),
    ]))->streamedContent();

    expect($content)
        ->toContain('LOCATION:City Hall')
        ->toContain('GEO:40;50')
        ->toContain('URL:https://zoom.us/j/123');
});
