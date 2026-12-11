<?php

namespace TransformStudios\Events\UpdateScripts;

use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Statamic\Entries\Entry;
use Statamic\Facades\Entry as Entries;
use Statamic\UpdateScripts\UpdateScript;
use TransformStudios\Events\Events;

class MigrateLocationFields extends UpdateScript
{
    public function shouldUpdate($newVersion, $oldVersion)
    {
        return $this->isUpdatingTo('7.0');
    }

    public function update()
    {
        $skipped = collect(Events::setting('collections', ['events']))
            ->flatMap(fn (string $collection) => Entries::query()->where('collection', $collection)->get())
            ->map(fn (Entry $entry) => $this->processEntry($entry))
            ->filter();

        if ($skipped->isNotEmpty()) {
            $this->console()->warn('Skipped entries (resolve by hand):');
            $skipped->each(fn (string $line) => $this->console()->line("  - {$line}"));
        }

        $this->console()->info('Migrated event location fields for 7.0.');
    }

    private function filledString(array $data, string $key): bool
    {
        return is_string($value = Arr::get($data, $key)) && filled($value);
    }

    private function migrateEntry(Entry $entry): void
    {
        $data = $entry->data()->all();
        $location = Arr::get($data, 'location');

        // location is already a group from another package — leave it alone.
        // Only move a leftover Events link: link: https://… → online_url: https://…
        if (is_array($location)) {
            if (! $this->filledString($data, 'link') || $this->filledString($data, 'online_url')) {
                return;
            }

            $entry->set('online_url', $data['link'])->remove('link')->save();

            return;
        }

        // Events legacy → nested group, e.g.
        //   address: '123 Main St' + coordinates: { lat, lng }
        //     → location: { name: '123 Main St', coordinates: { lat, lng } }
        //   location: 'City Hall'  →  location: { name: 'City Hall' }
        //   location: 'https://zoom…' alone is not a name — stripped here, becomes online_url below
        $name = $this->resolveName($data);
        $coordinates = $this->resolveCoordinates($data) ?? (is_null($name) ? null : $this->originCoordinates($entry));
        $changed = false;

        if (! is_null($name) || ! is_null($coordinates)) {
            $group = array_filter(compact('name', 'coordinates'), fn ($value) => ! is_null($value));
            $entry->set('location', $group);
            $changed = true;
        } elseif (is_string($location)) {
            $entry->remove('location');
            $changed = true;
        }

        // link / URL-valued location / existing online_url → online_url
        if (! is_null($onlineUrl = $this->resolveOnlineUrl($data)) && Arr::get($data, 'online_url') !== $onlineUrl) {
            $entry->set('online_url', $onlineUrl);
            $changed = true;
        }

        // Drop legacy top-level handles now that values live under location / online_url
        foreach (['address', 'link', 'coordinates'] as $handle) {
            if (array_key_exists($handle, $data)) {
                $entry->remove($handle);
                $changed = true;
            }
        }

        if ($changed) {
            $entry->save();
        }
    }

    private function originCoordinates(Entry $entry): ?array
    {
        if (is_null($origin = $entry->origin())) {
            return null;
        }

        $data = $origin->data()->all();
        $coordinates = Arr::get($data, 'coordinates') ?? Arr::get($data, 'location.coordinates');

        return is_array($coordinates) ? $coordinates : null;
    }

    private function processEntry(Entry $entry): ?string
    {
        if ($reason = $this->skipReason($entry->data()->all())) {
            return "{$entry->id()} ({$reason})";
        }

        $this->migrateEntry($entry);

        return null;
    }

    private function resolveCoordinates(array $data): ?array
    {
        return is_array($value = Arr::get($data, 'coordinates')) ? $value : null;
    }

    private function resolveName(array $data): ?string
    {
        if ($this->filledString($data, 'address')) {
            return $data['address'];
        }

        if ($this->filledString($data, 'location') && ! Str::isUrl($data['location'])) {
            return $data['location'];
        }

        return null;
    }

    private function resolveOnlineUrl(array $data): ?string
    {
        if ($this->filledString($data, 'online_url')) {
            return $data['online_url'];
        }

        if ($this->filledString($data, 'link')) {
            return $data['link'];
        }

        if ($this->filledString($data, 'location') && Str::isUrl($data['location'])) {
            return $data['location'];
        }

        return null;
    }

    private function skipReason(array $data): ?string
    {
        $hasAddress = $this->filledString($data, 'address');
        $hasLink = $this->filledString($data, 'link');
        $hasOnlineUrl = $this->filledString($data, 'online_url');
        $isStringLocation = $this->filledString($data, 'location');
        $isUrlLocation = $isStringLocation && Str::isUrl($data['location']);
        $isNonUrlStringLocation = $isStringLocation && ! Str::isUrl($data['location']);

        if (is_array(Arr::get($data, 'location')) && ($hasAddress || is_array(Arr::get($data, 'coordinates')))) {
            return 'location is already a group; address or coordinates left in place';
        }

        if ($hasAddress && $isNonUrlStringLocation) {
            return 'address and non-URL location both set';
        }

        if ($hasLink && $isUrlLocation) {
            return 'link and URL-valued location both set';
        }

        $linkConflicts = $hasLink && $data['link'] !== Arr::get($data, 'online_url');
        $locationConflicts = $isUrlLocation && $data['location'] !== Arr::get($data, 'online_url');

        if ($hasOnlineUrl && ($linkConflicts || $locationConflicts)) {
            return 'online_url conflicts with link or URL-valued location';
        }

        return null;
    }
}
