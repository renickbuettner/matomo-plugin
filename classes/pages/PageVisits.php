<?php namespace Renick\Matomo\Classes\Pages;

use Carbon\Carbon;
use Renick\Matomo\Classes\MatomoClient;
use Renick\Matomo\Models\PageFetch;

/**
 * What is known about one page. A page Matomo does not list has no number instead of a zero: rare pages are put together there,
 * so nobody knows.
 */
final class PageVisits
{
    public const NOT_SET_UP = 'not_set_up';
    public const NO_ADDRESS = 'no_address';
    public const NOT_FETCHED = 'not_fetched';
    public const NO_DATA = 'no_data';
    public const KNOWN = 'known';

    /** Older numbers say more about the connection than about the visitors. */
    private const STALE_DAYS = 3;

    private MatomoClient $client;
    private bool $hasAddress;

    /** @var array<string, PageFetch>|null null: Matomo is not set up */
    private ?array $fetches;

    /** @var array<string, array{views: int, visits: int}> */
    private array $numbers;

    /** Address of the page as Matomo knows it. Null if it does not list the page. */
    private ?string $listedAs;

    public function __construct(MatomoClient $client, bool $hasAddress, ?array $fetches, array $numbers, ?string $listedAs = null)
    {
        $this->client = $client;
        $this->hasAddress = $hasAddress;
        $this->fetches = $fetches;
        $this->numbers = $numbers;
        $this->listedAs = $listedAs;
    }

    /** One of the constants above, for the last 30 days. */
    public function state(): string
    {
        if ($this->fetches === null) {
            return self::NOT_SET_UP;
        }
        if (!$this->hasAddress) {
            return self::NO_ADDRESS;
        }
        if ($this->fetch() === null) {
            return self::NOT_FETCHED;
        }

        return $this->numbers ? self::KNOWN : self::NO_DATA;
    }

    /** Null: no data. Pages with several addresses are added up, so a visit may count twice. */
    public function visits(string $period = PageNumbers::LAST_30): ?int
    {
        return $this->numbers[$period]['visits'] ?? null;
    }

    public function views(string $period = PageNumbers::LAST_30): ?int
    {
        return $this->numbers[$period]['views'] ?? null;
    }

    /** Change of the views against the 30 days before, in percent. Null if one of both is unknown or from another run. */
    public function change(): ?int
    {
        [$now, $before] = [$this->views(), $this->views(PageNumbers::BEFORE_30)];
        if ($now === null || !$before) {
            return null;
        }

        // After a failure the older numbers stay, and then the days do not follow each other
        $end = Carbon::parse($this->fetch(PageNumbers::BEFORE_30)->date_to)->addDay()->toDateString();

        return $end === $this->fetch()->date_from ? (int) round(($now - $before) / $before * 100) : null;
    }

    /** When and for which days the numbers were fetched: date_from, date_to and fetched_at. */
    public function fetch(string $period = PageNumbers::LAST_30): ?PageFetch
    {
        return $this->fetches[$period] ?? null;
    }

    public function isStale(): bool
    {
        $fetch = $this->fetch();

        return $fetch !== null && $fetch->fetched_at->lt(Carbon::now()->subDays(self::STALE_DAYS));
    }

    /** Address of the report in Matomo, without the token. Everybody needs a login there. */
    public function reportLink(): string
    {
        $fetch = $this->fetch();

        return $fetch ? $this->client->pagesReportLink($fetch->date_from, $fetch->date_to, $this->listedAs) : '';
    }

    /** False: the report is the one about all pages. */
    public function hasOwnReport(): bool
    {
        return $this->listedAs !== null;
    }
}
