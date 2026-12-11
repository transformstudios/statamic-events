<?php

namespace TransformStudios\Events\Tests\UpdateScripts;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Mockery;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Events\EntrySaved;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
use TransformStudios\Events\UpdateScripts\MigrateLocationFields;

function createEvent(string $id, array $data = []): EntryContract
{
    return tap(
        Entry::make()
            ->collection('events')
            ->slug($id)
            ->id($id)
            ->data(['title' => 'Event', 'start_date' => now()->toDateString(), ...$data])
    )->save();
}

beforeEach(function () {
    $this->info = [];
    $this->warnings = [];
    $this->console = Mockery::mock(Command::class)->shouldIgnoreMissing();
    $this->console->shouldReceive('info')->zeroOrMoreTimes()->andReturnUsing(function ($message) {
        $this->info[] = $message;
    });
    $this->console->shouldReceive('warn')->zeroOrMoreTimes()->andReturnUsing(function ($message) {
        $this->warnings[] = $message;
    });
    $this->script = new MigrateLocationFields('transformstudios/events', $this->console);
});

test('migrates address to location name', function () {
    createEvent('address-id', [
        'address' => '123 Main St',
    ]);

    $this->script->update();

    $entry = Entry::find('address-id');

    expect($entry->get('location'))->toBe(['name' => '123 Main St'])
        ->and($entry->get('address'))->toBeNull();
});

test('migrates non-URL string location to location name', function () {
    createEvent('string-location-id', [
        'location' => 'City Hall',
    ]);

    $this->script->update();

    $entry = Entry::find('string-location-id');

    expect($entry->get('location'))->toBe(['name' => 'City Hall']);
});

test('migrates URL string location to online_url', function () {
    createEvent('url-location-id', [
        'location' => 'https://zoom.us/j/123',
    ]);

    $this->script->update();

    $entry = Entry::find('url-location-id');

    expect($entry->get('online_url'))->toBe('https://zoom.us/j/123')
        ->and($entry->get('location'))->toBeNull();
});

test('migrates link to online_url', function () {
    createEvent('link-id', [
        'link' => 'https://example.com/join',
    ]);

    $this->script->update();

    $entry = Entry::find('link-id');

    expect($entry->get('online_url'))->toBe('https://example.com/join')
        ->and($entry->get('link'))->toBeNull();
});

test('migrates top-level coordinates under location', function () {
    createEvent('coords-id', [
        'coordinates' => [
            'latitude' => 40,
            'longitude' => 50,
        ],
    ]);

    $this->script->update();

    $entry = Entry::find('coords-id');

    expect($entry->get('location'))->toBe([
        'coordinates' => [
            'latitude' => 40,
            'longitude' => 50,
        ],
    ])->and($entry->get('coordinates'))->toBeNull();
});

test('migrates address link and coordinates together', function () {
    createEvent('combo-id', [
        'address' => '123 Main St',
        'link' => 'https://example.com/join',
        'coordinates' => [
            'latitude' => 40,
            'longitude' => 50,
        ],
    ]);

    $this->script->update();

    $entry = Entry::find('combo-id');

    expect($entry->get('location'))->toBe([
        'name' => '123 Main St',
        'coordinates' => [
            'latitude' => 40,
            'longitude' => 50,
        ],
    ])
        ->and($entry->get('online_url'))->toBe('https://example.com/join')
        ->and($entry->get('address'))->toBeNull()
        ->and($entry->get('link'))->toBeNull()
        ->and($entry->get('coordinates'))->toBeNull();
});

test('combines non-URL location and address into location name', function () {
    createEvent('combined-name-id', [
        'address' => '123 Main St',
        'location' => 'City Hall',
    ]);

    $this->script->update();

    $entry = Entry::find('combined-name-id');

    expect($entry->get('location'))->toBe(['name' => 'City Hall, 123 Main St'])
        ->and($entry->get('address'))->toBeNull()
        ->and($this->warnings)->toBeEmpty();
});

test('prefers link over URL location and logs the dropped URL', function () {
    Log::spy();

    createEvent('link-wins-id', [
        'link' => 'https://example.com/join',
        'location' => 'https://zoom.us/j/123',
    ]);

    $this->script->update();

    $entry = Entry::find('link-wins-id');

    expect($entry->get('online_url'))->toBe('https://example.com/join')
        ->and($entry->get('location'))->toBeNull()
        ->and($entry->get('link'))->toBeNull();

    Log::shouldHaveReceived('warning')
        ->with('Events: dropped URL location during 7.0 migration', ['entry' => 'link-wins-id', 'location' => 'https://zoom.us/j/123'])
        ->once();
});

test('prefers online_url and leaves a different link in place', function () {
    createEvent('online-wins-id', [
        'online_url' => 'https://zoom.us/j/already',
        'link' => 'https://example.com/join',
    ]);

    $this->script->update();

    $entry = Entry::find('online-wins-id');

    expect($entry->get('online_url'))->toBe('https://zoom.us/j/already')
        ->and($entry->get('link'))->toBe('https://example.com/join')
        ->and($this->warnings)->toBeEmpty();
});

test('prefers online_url over URL location and logs the dropped URL', function () {
    Log::spy();

    createEvent('online-over-location-id', [
        'online_url' => 'https://zoom.us/j/already',
        'location' => 'https://zoom.us/j/123',
    ]);

    $this->script->update();

    $entry = Entry::find('online-over-location-id');

    expect($entry->get('online_url'))->toBe('https://zoom.us/j/already')
        ->and($entry->get('location'))->toBeNull();

    Log::shouldHaveReceived('warning')
        ->with('Events: dropped URL location during 7.0 migration', ['entry' => 'online-over-location-id', 'location' => 'https://zoom.us/j/123'])
        ->once();
});

test('leaves array-shaped location untouched', function () {
    createEvent('prime-location-id', [
        'location' => [
            'details' => 'Virtual',
            'coordinates' => [
                'latitude' => 40,
                'longitude' => 50,
            ],
        ],
        'link' => 'https://example.com/join',
    ]);

    $this->script->update();

    $entry = Entry::find('prime-location-id');

    expect($entry->get('location'))->toBe([
        'details' => 'Virtual',
        'coordinates' => [
            'latitude' => 40,
            'longitude' => 50,
        ],
    ])
        ->and($entry->get('online_url'))->toBe('https://example.com/join')
        ->and($entry->get('link'))->toBeNull();
});

test('does not save entries with nothing to migrate', function () {
    createEvent('noop-id', [
        'start_time' => '11:00',
        'end_time' => '12:00',
    ]);

    $saved = 0;
    Event::listen(EntrySaved::class, function ($event) use (&$saved) {
        if ($event->entry->id() === 'noop-id') {
            $saved++;
        }
    });

    $this->script->update();

    expect($saved)->toBe(0)
        ->and(Entry::find('noop-id')->get('location'))->toBeNull()
        ->and(Entry::find('noop-id')->get('online_url'))->toBeNull();
});

test('migrates localized entries', function () {
    Site::setSites([
        'default' => ['name' => 'English', 'locale' => 'en_US', 'url' => '/'],
        'fr' => ['name' => 'French', 'locale' => 'fr_FR', 'url' => '/fr/'],
    ]);

    $this->collection->sites(['default', 'fr'])->save();

    $origin = Entry::make()
        ->collection('events')
        ->locale('default')
        ->slug('localized-event')
        ->id('localized-origin-id')
        ->data([
            'title' => 'Localized Event',
            'start_date' => now()->toDateString(),
            'address' => '123 Main St',
            'link' => 'https://example.com/en',
        ]);
    $origin->save();

    $localized = $origin->makeLocalization('fr');
    $localized->id('localized-fr-id');
    $localized->data([
        'title' => 'Événement',
        'address' => '456 Rue Principale',
        'link' => 'https://example.com/fr',
    ]);
    $localized->save();

    $this->script->update();

    expect(Entry::find('localized-origin-id')->get('location'))->toBe(['name' => '123 Main St'])
        ->and(Entry::find('localized-origin-id')->get('online_url'))->toBe('https://example.com/en')
        ->and(Entry::find('localized-fr-id')->get('location'))->toBe(['name' => '456 Rue Principale'])
        ->and(Entry::find('localized-fr-id')->get('online_url'))->toBe('https://example.com/fr');
});

test('drops link when it matches online_url', function () {
    createEvent('matching-online-id', [
        'online_url' => 'https://zoom.us/j/same',
        'link' => 'https://zoom.us/j/same',
    ]);

    $this->script->update();

    $entry = Entry::find('matching-online-id');

    expect($entry->get('online_url'))->toBe('https://zoom.us/j/same')
        ->and($entry->get('link'))->toBeNull()
        ->and($this->warnings)->toBeEmpty();
});

test('skips array-shaped location with legacy address or coordinates', function () {
    Log::spy();

    createEvent('prime-legacy-id', [
        'location' => ['details' => 'Virtual'],
        'address' => '123 Main St',
    ]);

    $this->script->update();

    $entry = Entry::find('prime-legacy-id');

    expect($entry->get('location'))->toBe(['details' => 'Virtual'])
        ->and($entry->get('address'))->toBe('123 Main St')
        ->and($this->warnings)->toBe(['Skipped 1 entry and dropped 0 URL locations; details are in the log.']);

    Log::shouldHaveReceived('warning')
        ->with('Events: skipped entry during 7.0 migration', ['entry' => 'prime-legacy-id', 'reason' => 'location is already a group; address or coordinates left in place'])
        ->once();
});

test('summarizes the run instead of listing entries', function () {
    createEvent('summary-address-id', ['address' => '123 Main St']);
    createEvent('summary-dropped-id', [
        'link' => 'https://example.com/join',
        'location' => 'https://zoom.us/j/123',
    ]);
    createEvent('summary-skipped-id', [
        'location' => ['details' => 'Virtual'],
        'address' => '123 Main St',
    ]);
    createEvent('summary-untouched-id');

    $this->script->update();

    expect($this->info)->toBe(['Migrated 2 event entries for 7.0.'])
        ->and($this->warnings)->toBe(['Skipped 1 entry and dropped 1 URL location; details are in the log.']);
});

test('localized location keeps origin coordinates', function () {
    Site::setSites([
        'default' => ['name' => 'English', 'locale' => 'en_US', 'url' => '/'],
        'fr' => ['name' => 'French', 'locale' => 'fr_FR', 'url' => '/fr/'],
    ]);

    $this->collection->sites(['default', 'fr'])->save();

    $origin = Entry::make()
        ->collection('events')
        ->locale('default')
        ->slug('localized-coords-event')
        ->id('coords-origin-id')
        ->data([
            'title' => 'Localized Coordinates Event',
            'start_date' => now()->toDateString(),
            'address' => '123 Main St',
            'coordinates' => ['latitude' => 40, 'longitude' => 50],
        ]);
    $origin->save();

    $localized = $origin->makeLocalization('fr');
    $localized->id('coords-fr-id');
    $localized->set('address', '456 Rue Principale');
    $localized->save();

    $this->script->update();

    expect(Entry::find('coords-fr-id')->get('location'))->toBe([
        'name' => '456 Rue Principale',
        'coordinates' => ['latitude' => 40, 'longitude' => 50],
    ]);
});
