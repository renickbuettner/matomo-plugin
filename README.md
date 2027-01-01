# Renick.Matomo

Just a simple OctoberCMS plugin for embedding matomo analytics. These features are provided by the initial release of
this plugin:

- [x] store matomo api key as well as page id
- [x] middleware for matomo server-side tracking
- [x] component for matomo javascript integration
- [x] component for matomo tag manager javascript integration
- [x] components hide the matomo script when an admin user is logged in
- [x] integration of analytic reports within the OctoberCMS backend
- [x] visits of a single page right at its record: form field, list column and helper for models and Tailor blueprints
- [x] data source and a ready-made dashboard for OctoberCMS 4.4

## Compatibility

Requires PHP 8.0+ (the code uses `match`, `str_contains` and `str_ends_with`). The backend reports use the Laravel HTTP
client (`Http::asForm()`, `Http::fake()` in tests), which exists since Laravel 7, so reports need OctoberCMS 3.x or 4.x. On
OctoberCMS 1.x/2.x (Laravel 5.5/6) the `Http` alias points to October's own, differently shaped HTTP class and the reports do not work.

| OctoberCMS | Laravel | PHP (core) |
|------------|---------|------------|
| 1.0        | 5.5     | 7.0+       |
| 1.1 / 2.x  | 6       | 7.2+       |
| 3.0 - 3.7  | 9 / 10  | 8.0.2+     |
| 4.x        | 12      | 8.1+       |

Sources: `composer.json` of `octobercms/library` and the OctoberCMS documentation.

To install this plugin, you can just run the following command:
```bash
php artisan plugin:install Renick.Matomo --from=git@github.com:renickbuettner/matomo-plugin.git
```

## Visits at a record

Shows how often the public page of a record was visited: views and visits of the last 30 days, the change against the 30
days before, the views of the last 12 months, a graph with the views of each month, when the numbers were fetched, and a link to
the report on this page in Matomo.
The field needs no column in the database and never writes to the model.

```yaml
# fields.yaml
visits:
    label: Visits
    type: matomovisits
    address: publicUrl

# columns.yaml, shows the views of the last 30 days
visits:
    label: Views
    type: matomovisits
    address: publicUrl
    sortable: false
```

`address` tells which page belongs to the record:

| `address` | Meaning |
|-----------|---------|
| `publicUrl` | a method of the model without parameters, or an attribute |
| `news/{slug}` | a pattern with attributes of the model |
| `Acme\Shop\Classes\Links::product` | a static method that gets the record |
| missing | the event `renick.matomo.recordAddress` is asked |

The result is a full address, a path from the root of the domain (`/de/news/a`), or a path below the site of the record
(`news/a`). A method or the event may also return a list, for example with former addresses; their numbers are added up.
An empty result means that the record has no page. A single `/` is the root of the domain, so the start page of a site below
`/de` has to return its full address:

```php
public static function page($record)
{
    // The structure calls the start page "home"
    return $record->fullslug === 'home'
        ? \System\Classes\SiteManager::instance()->getSiteFromId($record->site_id)->base_url
        : $record->fullslug;
}
```

The part behind `?`, upper case, a slash at the end and `www.` make no difference.

```php
// For all records of a kind, without "address" in each field
Event::listen('renick.matomo.recordAddress', function ($record) {
    if ($record instanceof \Acme\Shop\Models\Product) {
        return 'products/' . $record->slug;
    }
});
```

The list column cannot be sorted: the address of a record is only known in PHP, not in the database. Its head shows nothing but the
label. The title of the head (point at it) names the period, says when the numbers were fetched, and that they are out of date
(after three days). If Matomo is not set up or nothing was fetched yet, the cells say so.

### Tailor

The same type works in a blueprint. The column only appears if the blueprint asks for it.

```yaml
fields:
    visits:
        label: Visits
        type: matomovisits
        address: 'blog/{slug}'
        column:
            label: Views
```

### Own screens

```php
use Renick\Matomo\Classes\Visits;

$visits = Visits::forRecord($product, 'publicUrl');           // or Visits::forAddress('https://example.com/a')
$visits->state();     // of the last 30 days: known, no_data, no_address, not_fetched or not_set_up
$visits->views();     // null: no data
$visits->visits(\Renick\Matomo\Classes\Pages\PageNumbers::LAST_YEAR);
$visits->change();    // percent, null if unknown
$visits->months();    // views by month: ['2025-04' => 120, '2025-05' => null, ...]

echo Visits::render($visits);                                // the same box as the form field, in a partial of the backend
```

- `forAddress()` also takes a path from the root of the domain (`/de/news/a`). It belongs to the current site, in the backend to the one
  that is open there.
- With `no_data` older numbers may be known all the same: ask `views()` with another period, `months()` or `hasOlderNumbers()`.
- `months()` has twelve calendar months, the oldest first. `null` means that Matomo does not list the page in this month, which is
  not zero. The array is empty if the months were never fetched.
- `render()` brings its own styles, once for each page.

`Visits::render()` returns nothing for users without permission. Code that uses the numbers itself asks `Visits::areAllowed()`.

### Where the numbers come from

One run a night (04:50, with the scheduler of OctoberCMS) asks Matomo for all pages, with one request for each period and one for each of the twelve
months, and stores the sums in the database. The months are asked one after the other and wait in temporary files, so even a
large website needs little memory (in our test with short addresses 50,000 pages fitted into 128 MB). Forms and lists only read there, so Matomo is never asked while a page is built. The
settings page of the plugin shows the state and has a button to fetch at once. It asks step by step and shows the progress
in a dialog, where it can be cancelled: periods fetched so far stay, the months only change if all of them came. So does the
console, in one go:

```bash
php artisan renick:matomo:fetch-pages
```

- If Matomo does not answer or has no pages for a period, the old numbers of that period stay. The box tells the days and the
  time of each run, and does not compare periods of different runs.
- If the numbers cannot be stored, the old ones stay too, and the log has the SQL state.
- "No data" is not zero: Matomo puts rare pages together in one row, so their number is unknown. The graph shows a dash for such a month.
- The last month of the graph is the one yesterday belongs to, usually not over yet. Matomo counts it up to the time of the run and
  not up to yesterday, so it can be a little higher than the numbers of whole days beside it.
- Periods are whole days up to yesterday, in the timezone of the backend (`backend.timezone`). It should be the timezone
  of the website in Matomo.
- A path from another host counts if this installation has only one host, for example on a test server or behind a proxy.
  With several hosts the host has to match too.
- Visits of pages with several addresses are added up, so one visitor may count twice.

## Dashboard

The four report widgets work on every supported version. Without a complete configuration they say that Matomo is not set up. On October 3 the widgets
of a dashboard ask Matomo together, not one after the other. OctoberCMS 4.4 also gets:

- the data source *Matomo* (`Renick\Matomo\Classes\Dashboard\MatomoDataSource`) for charts, tables and indicators, with
  the range of dates of the dashboard. Dimensions: `date`, `page`, `referrer_type`, `campaign`, `device`, `browser`,
  `country`. Metrics: `visits` and `actions`, for pages `pageviews` and `unique_pageviews`.
- a ready-made dashboard *Matomo*, as soon as address, token and site id are set.

Widgets load after the page. Reports are kept for ten minutes, failures for one minute. If only the comparison with the period before
fails, the widget shows its numbers without a comparison. The range of the dashboard includes today, which is not over yet; the numbers at a
record end yesterday. Rows with nothing but zeros are left out.

## Permissions

| Permission | Allows | Roles by default |
|------------|--------|------------------|
| `renick.matomo.permissions.page_numbers` | the visits at a record | developer, publisher |
| `renick.matomo.permissions.report_widgets` | the dashboard, and the visits at a record | developer |
| `renick.matomo.permissions.manage_settings` | the settings and fetching at once | developer |

Fields and columns are left out for everybody else. This only concerns the field, the column and the widgets of this plugin: another plugin that
reads its settings and fetches numbers of its own, such as Renick.Blog, decides itself who sees them.

## Server-side tracking

The middleware builds the request while the page is built, so the visitor cookies are set, and sends it through
`matomo-php-tracker` once the response is gone. With PHP-FPM the visitor does not wait for Matomo; with other setups the
connection may stay open until it has answered. It waits 1 second for a connection and 2 for an answer.

## Token

The settings page never shows the stored token. An empty field keeps it, the checkbox below deletes it. If the address changes to another
server, the token has to be entered again: otherwise whoever may change the settings could have it sent to a server of his own. Requests
for reports send the token in the body only, follow no redirects and have timeouts. Their log entries name the report and the kind of
failure, never the token or the answer. A token of a user who
may only view the website is enough for reports; server-side tracking needs one with write access.

Feel free to ask, raise ideas, mind bugs or contribute on the Github repository. Please create a new issue or pull
request.

---

Future ideas:

- [ ] measure impact of accessing plugins config from database on site performance - may add support for in-memory cache?
- [ ] add more report widgets (api is prepared...)
- [ ] what use-cases do we may need?

## Tests

Unit tests (PHPUnit, October `PluginTestCase`, in-memory SQLite) live in `tests/`. Run them from the OctoberCMS root:

```bash
php artisan plugin:test Renick.Matomo
```
