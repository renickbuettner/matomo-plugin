<?php namespace Renick\Matomo\Classes\Pages;

use Cache;
use Carbon\Carbon;
use Db;
use Illuminate\Database\QueryException;
use Log;
use Renick\Matomo\Classes\MatomoClient;
use Renick\Matomo\Classes\MatomoException;
use Renick\Matomo\Models\PageFetch;
use Renick\Matomo\Models\PageNumber;

/**
 * Views and visits of every page. One run a night asks Matomo, forms and lists only read what is stored.
 */
final class PageNumbers
{
    public const LAST_30 = 'last30';
    public const BEFORE_30 = 'before30';
    public const LAST_YEAR = 'last12m';

    /** Views of each calendar month, twelve of them. The rows have the month as their period, such as "2026-11". */
    public const MONTHS = 'months';

    private const MONTH_PATTERN = '____-__';

    private const PATH_LENGTH = 2000;
    private const LOCK = 'renick_matomo_fetching_pages';
    private const LOCK_SECONDS = 900;

    /**
     * First and last day of each period, whole days only. All of them start from the same yesterday, so none overlaps the other.
     * The months end with the one yesterday belongs to.
     *
     * @return array<string, array{Carbon, Carbon}>
     */
    public static function ranges(): array
    {
        $yesterday = Carbon::now(config('backend.timezone') ?: config('app.timezone'))->subDay()->startOfDay();

        return [
            self::LAST_30 => [$yesterday->copy()->subDays(29), $yesterday],
            self::BEFORE_30 => [$yesterday->copy()->subDays(59), $yesterday->copy()->subDays(30)],
            self::LAST_YEAR => [$yesterday->copy()->subYearsNoOverflow(1)->addDay(), $yesterday],
            self::MONTHS => [$yesterday->copy()->startOfMonth()->subMonthsNoOverflow(11), $yesterday],
        ];
    }

    /** @return string[] calendar months between two days, as Y-m */
    public static function monthsBetween(string $from, string $to): array
    {
        $months = [];
        for ($month = Carbon::parse($from)->startOfMonth(); $month->toDateString() <= $to; $month->addMonthsNoOverflow(1)) {
            $months[] = $month->format('Y-m');
        }

        return $months;
    }

    /**
     * Replaces the numbers. Those of a period stay as they are if Matomo fails or has no page for it.
     *
     * @param int $seconds patience for each period
     * @return array<string, int|MatomoException> number of pages or the failure, for each period that was asked for
     * @throws MatomoException if nothing was asked at all
     */
    public function refresh(MatomoClient $client, int $seconds): array
    {
        if (!$client->isComplete()) {
            throw MatomoException::because('not_set_up');
        }
        if (!Cache::add(self::LOCK, 1, self::LOCK_SECONDS)) {
            throw MatomoException::because('busy');
        }

        $report = [];
        try {
            foreach (self::ranges() as $period => $range) {
                $report[$period] = $this->refreshPeriod($client, $period, $range, $seconds);

                if ($report[$period] instanceof MatomoException && $report[$period]->reason() === 'no_answer') {
                    break;
                }
            }
        } finally {
            Cache::forget(self::LOCK);
        }

        return $report;
    }

    /**
     * What is wrong in the result of refresh(). A young website has no earlier pages, that is no failure.
     *
     * @param array<string, int|MatomoException> $report
     * @return array<string, MatomoException>
     */
    public static function failures(array $report): array
    {
        return array_filter($report, static fn ($result, string $period) => $result instanceof MatomoException
            && ($period === self::LAST_30 || $result->reason() !== 'no_pages'), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * @param array<int|string, PageAddress[]> $pages one or several addresses of each page, none if it has no address
     * @param bool $withMonths twelve more rows for each page, so a list leaves them out
     * @return array<int|string, PageVisits> with the same keys
     */
    public function find(array $pages, bool $withMonths = false): array
    {
        $client = MatomoClient::fromSettings();
        $fetches = $client->isComplete() ? $this->fetches($client) : null;
        if (!$withMonths) {
            unset($fetches[self::MONTHS]);
        }
        $rows = [];

        $hashes = array_map(static fn (PageAddress $address) => $address->pathHash(), array_merge([], ...array_values($pages)));
        if ($fetches && $hashes) {
            $rows = PageNumber::whereIn('path_hash', array_values(array_unique($hashes)))
                ->when(!$withMonths, static fn ($query) => $query->where('period', 'not like', self::MONTH_PATTERN))
                ->get()->groupBy('path_hash')->all();
        }

        $own = OwnHosts::all();

        return array_map(static function (array $addresses) use ($client, $fetches, $rows, $own) {
            $found = [];
            $links = [];
            foreach ($addresses as $address) {
                foreach ($rows[$address->pathHash()] ?? [] as $row) {
                    if (isset($fetches[self::fetchOf($row->period)]) && self::isSamePage($address, (string) $row->host, $own)) {
                        // By id, because two of the addresses may be the same
                        $found[$row->period][$row->id] = $row;
                        // Under the host Matomo knows. The report is about one address, so it is the one of the page itself if possible
                        $links[$row->period] = $links[$row->period] ?? 'https://' . $row->host . $address->original;
                    }
                }
            }

            $numbers = array_map(static fn (array $rows) => [
                'views' => array_sum(array_column($rows, 'views')), 'visits' => array_sum(array_column($rows, 'visits')),
            ], $found);

            return new PageVisits($client, $addresses !== [], $fetches, $numbers, $links[self::LAST_30] ?? null);
        }, $pages);
    }

    /**
     * Matomo may know the pages under another name, for example of the live website or behind a proxy. That says nothing
     * if this installation has several hosts, because the same path can be another page on each.
     *
     * @param array<string, true> $own
     */
    private static function isSamePage(PageAddress $address, string $host, array $own): bool
    {
        return $host === $address->host || (count($own) === 1 && ($address->host === '' || isset($own[$address->host])));
    }

    /** All months belong to one fetch. */
    private static function fetchOf(string $period): string
    {
        return preg_match('/^\d{4}-\d{2}$/', $period) ? self::MONTHS : $period;
    }

    /** @return array<string, PageFetch> by period, without those of another Matomo or website */
    private function fetches(MatomoClient $client): array
    {
        return PageFetch::where('source', $client->source())->whereNotNull('fetched_at')->get()->keyBy('period')->all();
    }

    /**
     * @param array{Carbon, Carbon} $range
     * @return int|MatomoException
     */
    private function refreshPeriod(MatomoClient $client, string $period, array $range, int $seconds)
    {
        [$from, $to] = [$range[0]->toDateString(), $range[1]->toDateString()];
        $now = Carbon::now();

        try {
            // No filter for the own addresses: older versions of Matomo apply it before they unfold the folders, and lose most pages
            $answer = $client->post($client->address('Actions.getPageUrls', [
                'period' => $period === self::MONTHS ? 'month' : 'range',
                'date' => "$from,$to",
                'flat' => 1,
                'filter_limit' => -1,
                'showColumns' => 'nb_hits,nb_visits',
            ]), $seconds);
            $numbers = $period === self::MONTHS ? $this->sumsOfMonths($answer, self::monthsBetween($from, $to)) : [$period => $this->sums($answer)];

            // Pages, not rows: most of them are listed in several months
            $pages = count(array_merge([], ...array_values($numbers)));
            if (!$pages) {
                throw MatomoException::because('no_pages');
            }
            $this->store($period, $numbers, [
                'source' => $client->source(), 'date_from' => $from, 'date_to' => $to,
                'pages' => $pages, 'fetched_at' => $now, 'tried_at' => $now, 'error' => null,
            ]);
        } catch (MatomoException $exception) {
            $fetch = PageFetch::firstOrNew(['period' => $period]);
            $fetch->tried_at = $now;
            $fetch->error = implode(':', [$exception->reason()] + $exception->replace());
            $fetch->save();

            return $exception;
        }

        return $pages;
    }

    /**
     * All or nothing.
     *
     * @param array<string, array> $numbers pages of each period, for the months one entry for each
     * @throws MatomoException
     */
    private function store(string $period, array $numbers, array $state): void
    {
        try {
            Db::transaction(static function () use ($period, $numbers, $state) {
                PageFetch::updateOrCreate(['period' => $period], $state);
                // Of the months all, so those that are too old go too
                PageNumber::where('period', 'like', $period === self::MONTHS ? self::MONTH_PATTERN : $period)->delete();
                foreach ($numbers as $key => $pages) {
                    // SQLite takes 999 values at once, a page has six
                    foreach (array_chunk($pages, 150) as $chunk) {
                        PageNumber::insert(array_map(static fn (array $page) => ['period' => $key] + $page, $chunk));
                    }
                }
            });
        } catch (QueryException $exception) {
            // Not its text: that contains the addresses of the pages
            Log::error('[Renick.Matomo] The numbers of ' . $period . ' could not be stored, SQL state ' . $exception->getCode());

            throw MatomoException::because('not_stored');
        }
    }

    /**
     * @param array $answer rows by month. A month without visits is empty
     * @param string[] $months
     * @return array<string, array>
     * @throws MatomoException
     */
    private function sumsOfMonths(array $answer, array $months): array
    {
        $answers = array_intersect_key($answer, array_flip($months));
        foreach ($answers as $rows) {
            // One broken month would look like a month without visitors
            if (!is_array($rows) || array_filter($rows, 'is_array') !== $rows) {
                throw MatomoException::because('unreadable');
            }
        }
        if ($answer && !$answers) {
            throw MatomoException::because('unreadable');
        }

        return array_map(fn (array $rows) => $this->sums($rows), $answers);
    }

    /**
     * Adds up the addresses that are the same page.
     *
     * @return array<string, array<string, string|int>>
     */
    private function sums(array $rows): array
    {
        $pages = [];

        foreach ($rows as $row) {
            // The row for all rare pages together has no address
            $address = is_array($row) && is_string($row['url'] ?? null) ? PageAddress::parse($row['url']) : null;
            if ($address === null || $address->host === '') {
                continue;
            }

            $key = $address->host . $address->path;
            $pages[$key] = $pages[$key] ?? [
                'host' => $address->host, 'path_hash' => $address->pathHash(), 'path' => mb_substr($address->path, 0, self::PATH_LENGTH),
                'views' => 0, 'visits' => 0,
            ];
            $pages[$key]['views'] += max(0, (int) ($row['nb_hits'] ?? 0));
            $pages[$key]['visits'] += max(0, (int) ($row['nb_visits'] ?? 0));
        }

        return $pages;
    }
}
