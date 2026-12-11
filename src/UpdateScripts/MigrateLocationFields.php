<?php

namespace TransformStudios\Events\UpdateScripts;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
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

    private function linkLost(array $data, ?string $onlineUrl): bool
    {
        return $this->filledString($data, 'link') && $data['link'] !== $onlineUrl;
    }

    private function locationIsUrl(array $data): bool
    {
        return $this->filledString($data, 'location') && Str::isUrl($data['location']);
    }

    private function migrateEntry(Entry $entry): void
    {
        $data = $entry->data()->all();
        $location = Arr::get($data, 'location');

        // location is already a group from another package — leave it alone.
        if (is_array($location)) {
            if (! $this->filledString($data, 'link') || $this->filledString($data, 'online_url')) {
                return;
            }

            $entry->set('online_url', $data['link'])->remove('link')->save();

            return;
        }

        // A URL-valued location is not a name: it's removed here and becomes online_url below.
        $name = $this->resolveName($data);
        $coordinates = $this->resolveCoordinates($data) ?? (is_null($name) ? null : $this->originCoordinates($entry));
        $changed = false;

        if (! is_null($name) || ! is_null($coordinates)) {
            $entry->set('location', collect(compact('name', 'coordinates'))->whereNotNull()->all());
            $changed = true;
        } elseif (is_string($location)) {
            $entry->remove('location');
            $changed = true;
        }

        if (! is_null($onlineUrl = $this->resolveOnlineUrl($data)) && Arr::get($data, 'online_url') !== $onlineUrl) {
            $entry->set('online_url', $onlineUrl);
            $changed = true;
        }

        if ($this->locationIsUrl($data) && $data['location'] !== $onlineUrl) {
            Log::warning(
                'Events: dropped URL location during 7.0 migration',
                ['entry' => $entry->id(), 'location' => $data['location']],
            );
        }

        $legacy = collect(['address', 'link', 'coordinates'])
            ->filter(fn (string $handle) => array_key_exists($handle, $data))
            ->reject(fn (string $handle) => $handle === 'link' && $this->linkLost($data, $onlineUrl))
            ->each(fn (string $handle) => $entry->remove($handle));

        if ($changed || $legacy->isNotEmpty()) {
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
        $name = collect([
            $this->filledString($data, 'location') && ! $this->locationIsUrl($data) ? $data['location'] : null,
            $this->filledString($data, 'address') ? $data['address'] : null,
        ])->whereNotNull()->implode(', ');

        return $name === '' ? null : $name;
    }

    private function resolveOnlineUrl(array $data): ?string
    {
        if ($this->filledString($data, 'online_url')) {
            return $data['online_url'];
        }

        if ($this->filledString($data, 'link')) {
            return $data['link'];
        }

        if ($this->locationIsUrl($data)) {
            return $data['location'];
        }

        return null;
    }

    private function skipReason(array $data): ?string
    {
        if (is_array(Arr::get($data, 'location')) && ($this->filledString($data, 'address') || is_array(Arr::get($data, 'coordinates')))) {
            return 'location is already a group; address or coordinates left in place';
        }

        return null;
    }
}
