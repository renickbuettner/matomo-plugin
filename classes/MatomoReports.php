<?php namespace Renick\Matomo\Classes;

class MatomoReports
{
    protected string $remote_url;
    protected string $auth_token;
    protected int $site_id;
    protected int $limit;
    protected string $period;
    protected int $cache_seconds = 60;
    protected MatomoClient $client;

    public function __construct(string $url, #[\SensitiveParameter] string $token, int $siteId)
    {
        $this->auth_token = $token;
        $this->site_id = $siteId;
        $this->remote_url = rtrim($url, '/') . '/';
        $this->limit = intval(env('MATOMO_REPORTS_LIMIT', 5));
        $this->period = env('MATOMO_REPORTS_PERIOD', 'month');
        $this->cache_seconds = intval(env('MATOMO_REPORTS_CACHE', 60));
        $this->client = new MatomoClient($url, $token, $siteId);
    }

    public function getPeriod(bool $translate = false): string
    {
        if ($translate) {
            return trans("renick.matomo::lang.periods.{$this->period}") ?? $this->period;
        }

        return $this->period;
    }

    protected function getRemoteURL(string $method, ?string $period = null, string $date = 'today', string $custom = ''): string
    {
        $period = $period ?? $this->period;
        $url = "{$this->remote_url}";
        $url .= "?module=API&method={$method}";
        $url .= "&idSite={$this->site_id}&period={$period}&date={$date}";
        $url .= "&format=JSON&filter_limit=$this->limit";
        $url .= $custom;
        return $url;
    }

    /** @throws MatomoException */
    protected function getRemoteData(string $url): array
    {
        return $this->client->remember($url, $this->cache_seconds);
    }

    /**
     * Asks for several reports at once and keeps the answers for the methods below.
     *
     * @param string[] $reports visits, browsers, campaigns, pages
     */
    public function prefetch(array $reports): void
    {
        $this->client->rememberTogether(array_map(fn (string $report) => $this->reportURL($report), $reports), $this->cache_seconds);
    }

    private function reportURL(string $report): string
    {
        $date = match ($this->period) {
            'week' => 'last7',
            'month' => 'last30',
            'year' => 'last365',
            default => 'today',
        };

        return match ($report) {
            'visits' => $this->getRemoteURL('VisitsSummary.getVisits', 'day', $date),
            'browsers' => $this->getRemoteURL('DevicesDetection.getBrowsers'),
            'campaigns' => $this->getRemoteURL('Referrers.getCampaigns'),
            'pages' => $this->getRemoteURL('Actions.getPageUrls', null, 'today', '&flat=1'),
        };
    }

    public function getVisitsSummary(): array
    {
        return $this->getRemoteData($this->reportURL('visits'));
    }

    public function getBrowsersSummary(): array
    {
        return $this->getRemoteData($this->reportURL('browsers'));
    }

    public function getCampaignSummary(): array
    {
        return $this->getRemoteData($this->reportURL('campaigns'));
    }

    public function getMostVisistedPages(): array
    {
        return $this->getRemoteData($this->reportURL('pages'));
    }

    public function getCountriesSummary(): array
    {
        return $this->getRemoteData($this->getRemoteURL('UserCountry.getCountry'));
    }
}
