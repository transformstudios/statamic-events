<?php

namespace TransformStudios\Events\Http\Controllers;

use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Foundation\Bus\DispatchesJobs;
use Illuminate\Foundation\Validation\ValidatesRequests;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Spatie\IcalendarGenerator\Components\Calendar;
use Spatie\IcalendarGenerator\Components\Event as ICalendarEvent;
use Statamic\Entries\Entry;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Support\Arr;
use Statamic\Support\Str;
use TransformStudios\Events\EventFactory;
use TransformStudios\Events\Events;

class IcsController extends Controller
{
    use AuthorizesRequests;
    use DispatchesJobs;
    use ValidatesRequests;

    public function __invoke(Request $request)
    {
        try {
            $date = $request->filled('date') ? CarbonImmutable::parse($request->input('date')) : null;
        } catch (InvalidFormatException $e) {
            abort(404, 'Event not found');
        }

        $handle = $request->string('collection', 'events');
        $eventId = $request->input('event');
        $entry = $eventId ? $this->publishedEntry($eventId) : null;

        if ($date && $entry) {
            $event = EventFactory::createFromEntry($entry);

            abort_unless($iCalendarEvent = $event->toICalendarEvent($date), 404);

            return $this->downloadIcs($iCalendarEvent, $event->title);
        }

        if ($date) {
            $events = Events::fromCollection(handle: $handle)
                ->between($date->startOfDay(), $date->endOfDay())
                ->map(fn (Entry $entry) => EventFactory::createFromEntry($entry)->toICalendarEvent($date))
                ->all();

            return $this->downloadIcs($events);
        }

        if ($entry) {
            return $this->downloadIcs(
                EventFactory::createFromEntry($entry)->toICalendarEvents(),
                $entry->title
            );
        }
    }

    private function downloadIcs(ICalendarEvent|array $event, string $title = 'events')
    {
        // have to use long function syntax so we can echo within it
        return response()->streamDownload(
            function () use ($event) {
                echo Calendar::create()->event(Arr::wrap($event))->get();
            },
            Str::slugify($title).'.ics',
            ['Content-Type' => 'text/calendar; charset=utf-8']
        );
    }

    private function publishedEntry(string $id): Entry
    {
        abort_if(($entry = EntryFacade::find($id))?->status() !== 'published', 404);

        return $entry;
    }
}
