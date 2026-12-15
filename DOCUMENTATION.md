## Contents

- [Installation](#installation)
  - [Quick Start](#quick-start)
- [Configuration](#configuration)
  - [Default Timezone](#default-timezone)
  - [Collection](#collection)
  - [ICS Downloads](#ics-downloads)
- [Fieldsets](#fieldsets)
- [Fields](#fields)
  - [Location & Online URL](#location--online-url)
  - [Single-Day Events](#single-day-events)
  - [Recurring Events](#recurring-events)
  - [Multi-Day Events](#multi-day-events)
- [Usage](#usage)
  - [Available Tags](#available-tags)
  - [Common Parameters](#common-parameters)
  - [Returned Data](#returned-data)
  - [Pagination](#pagination)
  - [Filtering](#filtering)
  - [Sorting](#sorting)
- [Tag Reference](#tag-reference)
  - [events:between](#eventsbetween)
  - [events:calendar](#eventscalendar)
  - [events:in](#eventsin)
  - [events:today](#eventstoday)
  - [events:upcoming](#eventsupcoming)
  - [events:download_link](#eventsdownload_link)
- [Upgrading to 7.0](#upgrading-to-70)
  - [Content](#content)
  - [Blueprints](#blueprints)
  - [Templates](#templates)

## Installation

Install via Composer:

```bash
composer require transformstudios/events
```

### Quick Start

Get up and running in three steps:

1. Create or use a Statamic collection (default: `events`)
2. Import the provided fieldsets: `events::event` (schedule) and `events::location` (optional)
3. Add a template:

```antlers
{{ events:upcoming limit="5" }}
  {{ title }} – {{ start }}
{{ /events:upcoming }}
```

You now have a working event listing.

---

## Configuration

### Default Timezone

By default, events use your application timezone (typically UTC).

You can override this in the Control Panel. This value is used when an event does not have a timezone set.

### Collection

The default collection is `events`.

If you are using a different Statamic collection, update it in the addon settings.

### ICS Downloads

ICS downloads read the following entry fields when present:

| ICS property | Source |
|---|---|
| `LOCATION` | `location.name`, falling back to `online_url` when the name is empty |
| `URL` | `online_url` |
| `GEO` | `location.coordinates` (`latitude` / `longitude`) |
| `DESCRIPTION` | `description` |

`location` and `online_url` are independent and combinable (hybrid events).

| Event | `LOCATION:` | `URL:` | `GEO:` |
|---|---|---|---|
| Physical only | `location.name` | — | `location.coordinates` |
| Online only | `online_url` | `online_url` | — |
| Hybrid | `location.name` | `online_url` | `location.coordinates` |

`location` must be a group. A string or other non-group value is skipped (no `LOCATION:` from it). Nested coordinates:

```php
'location' => [
    'name' => '123 Main St',
    'coordinates' => [
        'latitude' => 40,
        'longitude' => 50,
    ],
],
```

Partial or non-numeric coordinates are skipped (no `GEO:`) rather than failing the download.

If your field names differ from the defaults above, use a [Computed Value](https://statamic.dev/content-modeling/computed-values#defining-computed-values) to map them.

---

## Fieldsets

Your collection blueprint must include the schedule fields for Events to work. Location fields are optional but required for ICS `LOCATION:` / `URL:` / `GEO:`.

| Fieldset | Contents |
|---|---|
| `events::event` | Recurrence, dates, times, multi-day days |
| `events::location` | `location` group (`name` + `coordinates`) and `online_url` |

Import both into one tab, or put them on separate tabs:

```yaml
tabs:
  schedule:
    display: Schedule
    sections:
      -
        fields:
          -
            import: events::event
  location:
    display: Location
    sections:
      -
        fields:
          -
            import: events::location
```

You can also define the fields manually instead of importing.

---

## Fields

### Location & Online URL

Provided by `events::location`:

| Field | Description |
|-------|-------------|
| `location` | Group: `name` (localizable text — venue, description, or address) and optional nested `coordinates` (`latitude` / `longitude`). |
| `online_url` | Join link for online or hybrid events (Zoom, livestream, etc.). Optional; independent of `location`. |

### Single-Day Events

| Field        | Required | Description |
|-------------|----------|-------------|
| `start_date` | Yes      | Start date of the event |
| `start_time` | No       | Start time (not required if `all_day` is true) |
| `end_time`   | No       | End time |
| `all_day`    | No       | If true, times are not required |

### Recurring Events

Extends single-day events with recurrence rules:

| Field            | Description |
|------------------|-------------|
| `recurrence`     | `daily`, `weekly`, `monthly`, `annually`, `every` |
| `specific_days`  | For rules like “3rd Tuesday” |
| `interval`       | Required when using `every` |
| `period`         | `days`, `weeks`, `months`, `years` |
| `end_date`       | Optional end to recurrence |
| `exclude_dates`  | Dates to exclude from occurrences |

If no `end_date` is set, the event continues indefinitely.

### Multi-Day Events

Use this when events span specific dates.

| Field       | Required | Description |
|------------|----------|-------------|
| `multi_day` | Yes      | Enables multi-day mode |
| `days`      | Yes      | Array of event days |

Example:

```yaml
multi_day: true
days:
  -
    date: '2019-11-23'
    start_time: '19:00'
    end_time: '21:00'
  -
    date: '2019-11-24'
    start_time: '11:00'
    end_time: '15:00'
```

When `multi_day` is enabled, standard single-day and recurrence fields are ignored.

---

## Usage

### Available Tags

- `events:between`
- `events:calendar`
- `events:in`
- `events:today`
- `events:upcoming`
- `events:download_link`

These tags return event occurrences (individual dates generated from your events).

### Common Parameters

| Parameter  | Description |
|------------|-------------|
| `site`     | Site handle (defaults to current site) |
| `timezone` | Adjusts all occurrences to this timezone |

### Returned Data

Each occurrence includes:

| Field           | Description |
|-----------------|-------------|
| `start`         | Start datetime |
| `end`           | End datetime |
| `has_end_time`  | Boolean |

Multi-day events also include a `days` array with per-day data.

### Pagination

Supported on:

- `between`
- `in`
- `today`

Example:

```antlers
paginate="10"
```

### Filtering

Supports both standard conditions and taxonomy filtering using standard Statamic syntax:

```antlers
taxonomy:categories:not="example" title:contains="awesome"
```

### Sorting

Default: ascending
To reverse:

```antlers
sort="desc"
```

---

## Tag Reference

> **Note:** `collection` and `event` are mutually exclusive. Pass `collection` to
> list occurrences from a whole collection, or `event` to get occurrences for a
> single entry — not both. Using them together throws an exception. (This does not
> apply to `events:download_link`, which accepts both.)

### events:between

Returns events within a date range.

**Parameters:**
- `collection` (optional, defaults to 'events'; cannot be combined with `event`)
- `event` (optional) Pass `id` of the event you want occurrences for; cannot be combined with `collection`
- `from` (optional, defaults to now)
- `to` (required)

### events:calendar

Returns a full calendar grid for a given month.

Each day contains either:
- `no_results`
- `occurrences`

Additional flags:
- `spanning`
- `spanning_start`
- `spanning_end`

### events:in

Returns events within a future time window.

**Parameters:**
- `collection` (optional, defaults to 'events'; cannot be combined with `event`)
- `event` (optional) Pass `id` of the event you want occurrences for; cannot be combined with `collection`

Example:

```antlers
next="90 days"
```

### events:today

Returns events occurring today.

**Parameters:**
- `collection` (optional, defaults to 'events'; cannot be combined with `event`)
- `event` (optional) Pass `id` of the event you want occurrences for; cannot be combined with `collection`
- `ignore_past` (optional, defaults to 'false')

### events:upcoming

Returns the next set of event occurrences.

**Parameters:**
- `limit` (required)
- `collection` (optional, defaults to 'events'; cannot be combined with `event`)
- `event` (optional) Pass `id` of the event you want occurrences for; cannot be combined with `collection`
- `collapse_multi_days` (optional)
- `offset` (optional)

### events:download_link

Generates an ICS download link.

**Parameters:**
- `date` date get occurrences to download

Includes the fields documented under [ICS Downloads](#ics-downloads).

## Upgrading to 7.0

Breaking changes:

- `location` is now a **group** (`name` + nested `coordinates`), not a string
- `address`, `link`, and top-level `coordinates` are no longer read
- URL sniffing on a string `location` is gone — use `online_url` for join links
- Protected `eventUrl()` / `icsAddress()` were replaced by `icsUrl()` / `icsLocation()`
- Location fields moved out of `events::event` into **`events::location`**. Import that fieldset (same tab or a Location tab) or add the fields yourself. `type: section` dividers were removed from `events::event`.

Upgrade in this order:

1. Back up content
2. `composer require transformstudios/events:^7`, the `MigrateLocationFields` update script runs automatically
3. Check the console summary and the Laravel log for skipped entries and dropped URLs
4. Update your blueprints
5. Update your templates & partials

### Content

The update script rewrites entries in the configured events collections (all sites):

| Old | New |
|---|---|
| `address` | `location.name` |
| non-URL string `location` | `location.name` |
| both of the above | `location.name` as `City Hall, 123 Main St` |
| URL string `location` | `online_url` |
| `link` | `online_url` |
| top-level `coordinates` | `location.coordinates` |

When several values compete for `online_url`, 6.x's order wins: `online_url`, then `link`, then a URL `location`. A losing `link` stays on the entry; a losing URL `location` is dropped and its value written to the log.

The console prints a one-line summary; entry IDs for skips and dropped values go to the Laravel log. Skipped (resolve by hand): `location` already a group alongside a legacy `address` or top-level `coordinates`.

Any other `location` that is already a group is left alone. A lone `link` on those entries may still move to `online_url`. A localization that gets its own `location.name` keeps the origin's coordinates.

Computed-value mappings are not migrated — update those by hand.

### Blueprints

Import `events::location` and remove any `address`, `link`, `coordinates` or text `location` fields you declared yourself. A blueprint field and an imported field with the same handle collapse into one (the last import wins), so a local `location` silently replaces the group. Another addon that declares its own `location` field (e.g. Prime/Simple) collides the same way — upgrade it to a release that renames its field first.

### Templates

| 6.x | 7.0 |
|---|---|
| `{{ location }}` | `{{ location:name }}` |
| `{{ address }}` | `{{ location:name }}` |
| `{{ link }}` | `{{ online_url }}` |
| `{{ coordinates:latitude }}` | `{{ location:coordinates:latitude }}` |

REST and GraphQL consumers now receive `location` as an object.
