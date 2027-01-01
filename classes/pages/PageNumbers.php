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
    use FetchesInSteps;

    public const LAST_30 = 'last30';
    public const BEFORE_30 = 'before30';
    public const LAST_YEAR = 'last12m';

    /** Views of each calendar month, twelve of them. The rows have the month as their period, such as "2026-11". */
    public const MONTHS = 'months';

    private const MONTH_PATTERN = '____-__';

    private const PATH_LENGTH = 2000;
    /** A multiple of the rows of one insert. */
    private const BLOCK = 600;
    private const HASHES = 900;
    private const LOCK = 'renick_matomo_fetching_pages';
    private const LOCK_SECONDS = 900;
    /** A run in steps frees the lock sooner, because its browser may be gone. */
    private const STEP_LOCK_SECONDS = 120;
    private const STEP_STORE = 'store';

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
     * @param int $seconds patience for each request, and on average for each period: the months share what the others left
     * @return array<string, int|MatomoException> number of pages or the failure, for each period that was asked for
     * @throws MatomoException if nothing was asked at all
     */
    public function refresh(MatomoClient $client, int $seconds): array
    {
        if (!$client->isComplete()) {
            throw MatomoException::because('not_set_up');
        }
        $owner = bin2hex(random_bytes(16));
        if (!self::acquire($owner, self::LOCK_SECONDS)) {
            throw MatomoException::because('busy');
        }

        $report = [];
        try {
            $ranges = self::ranges();
            $deadline = microtime(true) + count($ranges) * $seconds;
            foreach ($ranges as $period => $range) {
                // A run may take longer than one lease. Somebody else's run means this one was too slow
                if (!self::renew($owner, self::LOCK_SECONDS)) {
                    $report[$period] = MatomoException::because('busy');
                    break;
                }
                $start = microtime(true);
                $report[$period] = $this->refreshPeriod($client, $period, $range, $seconds, $owner, $deadline);

                if (self::endsTheRun($report[$period], microtime(true) - $start)) {
                    break;
                }
            }
        } finally {
            self::release($owner);
        }

        return $report;
    }

    /**
     * Nobody there, or another run has the lock: the other periods would fare no better. A slow answer only concerns its period.
     *
     * @param int|MatomoException $result of a period
     */
    private static function endsTheRun($result, float $seconds): bool
    {
        return $result instanceof MatomoException
            && ($result->reason() === 'busy' || MatomoClient::isUnreachable($result, $seconds));
    }

    private static function acquire(string $owner, int $seconds): bool
    {
        return self::guarded(static fn () => Cache::add(self::LOCK, $owner, $seconds));
    }

    /** Extends the lock of this run. False: it ran out and another run has it now */
    private static function renew(string $owner, int $seconds): bool
    {
        return self::guarded(static function () use ($owner, $seconds) {
            if (Cache::add(self::LOCK, $owner, $seconds)) {
                return true;
            }

            return Cache::get(self::LOCK) === $owner && Cache::put(self::LOCK, $owner, $seconds);
        });
    }

    /** False: the lock is not the one of this run */
    private static function release(string $owner): bool
    {
        return self::guarded(static fn () => Cache::get(self::LOCK) === $owner && Cache::forget(self::LOCK));
    }

    /** One run after the other, so the lock cannot change hands between reading its owner and writing it. */
    private static function guarded(\Closure $action): bool
    {
        return Cache::lock(self::LOCK . '_guard', 10)->block(5, $action);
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
        $hashes = array_values(array_unique(array_map(
            static fn (PageAddress $address) => $address->pathHash(),
            array_merge([], ...array_values($pages))
        )));
        [$fetches, $rows] = $client->isComplete() ? $this->read($client, $hashes, $withMonths) : [null, []];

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
                        $links[$row->period] = $links[$row->period]
                            ?? (preg_match('#^https?://#i', $row->path) ? $row->path : 'https://' . $row->host . $address->original);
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
     * The numbers and the days they are for. A fetch may finish between the two queries, then both are read again.
     *
     * @param string[] $hashes
     * @return array{array<string, PageFetch>, array} fetches by period, rows by hash of the path
     */
    private function read(MatomoClient $client, array $hashes, bool $withMonths): array
    {
        $versions = static fn (array $fetches) => array_map(static fn (PageFetch $fetch) => (string) $fetch->fetched_at, $fetches);
        $fetches = $this->fetches($client);

        for ($try = 1; ; $try++) {
            $rows = [];
            // A list without pages may have more records than SQLite takes values
            foreach ($fetches ? array_chunk($hashes, self::HASHES) : [] as $chunk) {
                $rows += PageNumber::whereIn('path_hash', $chunk)
                    ->when(!$withMonths, static fn ($query) => $query->where('period', 'not like', self::MONTH_PATTERN))
                    // Plain rows: models take several times as long for a list with many records
                    ->toBase()->get(['id', 'period', 'host', 'path_hash', 'path', 'views', 'visits'])->groupBy('path_hash')->all();
            }

            $after = $this->fetches($client);
            if ($try === 3 || $versions($after) === $versions($fetches)) {
                break;
            }
            $fetches = $after;
        }
        if (!$withMonths) {
            unset($after[self::MONTHS]);
        }

        return [$after, $rows];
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
     * @param array{Carbon|string, Carbon|string} $range
     * @return int|MatomoException
     */
    private function refreshPeriod(MatomoClient $client, string $period, array $range, int $seconds, string $owner, float $deadline = 0)
    {
        [$from, $to] = array_map(static fn ($day) => is_string($day) ? $day : $day->toDateString(), $range);

        try {
            if ($period === self::MONTHS) {
                [$numbers, $pages] = $this->askMonths($client, $from, $to, $seconds, $deadline, $owner);
            } else {
                // Only the report link needs the address as Matomo has it, and it is about the last 30 days
                $numbers = [$period => $this->sums($this->ask($client, 'range', "$from,$to", $seconds), $period === self::LAST_30)];
                $pages = count($numbers[$period]);
            }

            return $this->storeIfAny($client, $period, $numbers, $pages, $from, $to, $owner);
        } catch (MatomoException $exception) {
            $this->noteFailure($period, $exception);

            return $exception;
        }
    }

    /**
     * @param iterable<string, array> $numbers as for store()
     * @throws MatomoException
     */
    private function storeIfAny(MatomoClient $client, string $period, iterable $numbers, int $pages, string $from, string $to, string $owner): int
    {
        if (!$pages) {
            throw MatomoException::because('no_pages');
        }
        $now = Carbon::now();
        $this->store($period, $numbers, [
            'source' => $client->source(), 'date_from' => $from, 'date_to' => $to,
            'pages' => $pages, 'fetched_at' => $now, 'tried_at' => $now, 'error' => null,
        ], $owner);

        return $pages;
    }

    private function noteFailure(string $period, MatomoException $exception): void
    {
        // Says nothing about the numbers: the other run notes its own failures
        if ($exception->reason() === 'busy') {
            return;
        }
        try {
            $fetch = PageFetch::firstOrNew(['period' => $period]);
            $fetch->tried_at = Carbon::now();
            $fetch->error = implode(':', [$exception->reason()] + $exception->replace());
            $fetch->save();
        } catch (QueryException $failure) {
            // The failure of the fetch is reported all the same
            Log::error('[Renick.Matomo] The failure of ' . $period . ' could not be stored, SQL state ' . $failure->getCode());
        }
    }

    /** @throws MatomoException */
    private function ask(MatomoClient $client, string $period, string $date, int $seconds): array
    {
        // No filter for the own addresses: older versions of Matomo apply it before they unfold the folders, and lose most pages
        return $client->post($client->address('Actions.getPageUrls', [
            'period' => $period,
            'date' => $date,
            'flat' => 1,
            'filter_limit' => -1,
            'showColumns' => 'nb_hits,nb_visits',
        ]), $seconds);
    }

    /**
     * One month after the other, because the answer for all of them at once does not fit into the memory of a large website.
     * What is summed up waits in a temporary file, so nothing changes if a later month fails.
     *
     * @param int $seconds patience for each month
     * @param float $deadline time by which all of them have to be there
     * @return array{iterable<string, array>, int} pages of each month, and how many different pages there are
     * @throws MatomoException
     */
    private function askMonths(MatomoClient $client, string $from, string $to, int $seconds, float $deadline, string $owner): array
    {
        $files = [];
        // Pages, not rows: most of them are listed in several months
        $seen = [];

        foreach (self::monthsBetween($from, $to) as $month) {
            if (!self::renew($owner, self::LOCK_SECONDS)) {
                throw MatomoException::because('busy');
            }
            $left = min($seconds, (int) ceil($deadline - microtime(true)));
            if ($left < 1) {
                throw MatomoException::because('no_answer');
            }
            foreach ($this->askMonth($client, $month, $to, $left) as $key => $sums) {
                $seen += array_fill_keys(array_keys($sums), true);
                $files[$key] = $this->keep($sums, tmpfile() ?: null);
            }
            // Before the next month is asked for, there is not room for both
            unset($sums);
        }

        return [self::kept($files), count($seen)];
    }

    /**
     * @return array<string, array> the pages of this month, nothing if Matomo has no entry for it
     * @throws MatomoException
     */
    private function askMonth(MatomoClient $client, string $month, string $to, int $seconds): array
    {
        $end = min(Carbon::parse("$month-01")->endOfMonth()->toDateString(), $to);

        return $this->sumsOfMonths($this->ask($client, 'month', "$month-01,$end", $seconds), [$month]);
    }

    /**
     * A file on disk, because "php://temp" holds up to 2 MB of each month in memory. It is gone once it is closed. One block of
     * pages per line, so neither writing nor reading takes a string as large as the whole month.
     *
     * @param resource|null $file
     * @return resource
     * @throws MatomoException
     */
    private function keep(array $pages, $file)
    {
        for ($start = 0; $file && $start < count($pages); $start += self::BLOCK) {
            // Without line breaks of its own, whatever an address contains
            $line = base64_encode(serialize(array_slice($pages, $start, self::BLOCK, true))) . "\n";
            if (fwrite($file, $line) !== strlen($line)) {
                $file = false;
            }
        }
        if (!$file) {
            Log::error('[Renick.Matomo] No temporary file for the numbers of the months');

            throw MatomoException::because('not_stored');
        }

        return $file;
    }

    /**
     * @param array<string, resource> $files of keep()
     * @return iterable<string, array> the blocks, each under its month
     */
    private static function kept(array $files): iterable
    {
        foreach ($files as $month => $file) {
            rewind($file);
            while (($line = fgets($file)) !== false) {
                yield $month => unserialize(base64_decode($line), ['allowed_classes' => false]);
            }
        }
    }

    /**
     * All or nothing, and nothing if the lock went to another run meanwhile: its numbers are newer.
     *
     * @param iterable<string, array> $numbers pages of each period, those of a month in several blocks
     * @throws MatomoException
     */
    private function store(string $period, iterable $numbers, array $state, string $owner): void
    {
        try {
            Db::transaction(static function () use ($period, $numbers, $state, $owner) {
                PageFetch::updateOrCreate(['period' => $period], $state);
                // Of the months all, so those that are too old go too
                PageNumber::where('period', 'like', $period === self::MONTHS ? self::MONTH_PATTERN : $period)->delete();
                foreach ($numbers as $key => $pages) {
                    // SQLite takes 999 values at once, a page has six
                    foreach (array_chunk($pages, 150) as $chunk) {
                        PageNumber::insert(array_map(static fn (array $page) => ['period' => $key] + $page, $chunk));
                    }
                }
                // At the end: the transaction takes back what was written
                if (Cache::get(self::LOCK) !== $owner) {
                    throw MatomoException::because('busy');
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
     * @param bool $asMatomoHasIt keep as path the whole address of the variant with the most views
     * @return array<string, array<string, string|int>>
     */
    private function sums(array $rows, bool $asMatomoHasIt = false): array
    {
        $pages = [];
        $most = [];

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
            $views = max(0, (int) ($row['nb_hits'] ?? 0));
            // Cut off it would be another address
            if ($asMatomoHasIt && $views > ($most[$key] ?? -1) && mb_strlen($row['url']) <= self::PATH_LENGTH
                // PostgreSQL refuses a NUL, and with it all other pages
                && preg_match('#^https?://[^\x00-\x1F\x7F]*$#i', $row['url'])) {
                $most[$key] = $views;
                $pages[$key]['path'] = $row['url'];
            }
            $pages[$key]['views'] += $views;
            $pages[$key]['visits'] += max(0, (int) ($row['nb_visits'] ?? 0));
        }

        return $pages;
    }
}
