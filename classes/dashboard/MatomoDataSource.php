<?php namespace Renick\Matomo\Classes\Dashboard;

use ApplicationException;
use Dashboard\Classes\ReportDataOrderRule;
use Dashboard\Classes\ReportDataSourceBase;
use Dashboard\Classes\ReportDimension;
use Dashboard\Classes\ReportDimensionFilter;
use Dashboard\Classes\ReportFetchData;
use Dashboard\Classes\ReportFetchDataResult;
use Dashboard\Classes\ReportMetric;
use Renick\Matomo\Classes\Compat\Html;
use Renick\Matomo\Classes\MatomoClient;
use Renick\Matomo\Classes\MatomoException;

/**
 * Reports of Matomo for the charts, tables and indicators of October's own dashboard, with its range of dates.
 *
 * Needs the dashboard of October 4.4. Older versions never load this class. Each widget asks here after the page is there, so a
 * slow Matomo only delays its own widgets.
 */
class MatomoDataSource extends ReportDataSourceBase
{
    /** Reports are kept that long. */
    private const LIFETIME = 600;

    private const REPORTS = [
        'page' => 'Actions.getPageUrls',
        'referrer_type' => 'Referrers.getReferrerType',
        'campaign' => 'Referrers.getCampaigns',
        'device' => 'DevicesDetection.getType',
        'browser' => 'DevicesDetection.getBrowsers',
        'country' => 'UserCountry.getCountry',
    ];

    /**
     * Metric => column of Matomo. Only what can be added up, so no unique visitors and no rates. For pages not the unique views
     * either: a visit that saw a page with two parameters would count twice.
     */
    private const VISIT_METRICS = ['visits' => 'nb_visits', 'actions' => 'nb_actions'];
    private const PAGE_METRICS = ['pageviews' => 'nb_hits'];

    public function __construct()
    {
        $this->addReport(ReportDimension::CODE_DATE, self::VISIT_METRICS);
        foreach (array_keys(self::REPORTS) as $code) {
            $this->addReport($code, $code === 'page' ? self::PAGE_METRICS : self::VISIT_METRICS);
        }
    }

    private function addReport(string $code, array $metrics): void
    {
        $dimension = $this->registerDimension(new ReportDimension($code, $code, "renick.matomo::lang.dashboard.dimension.$code"));

        foreach ($metrics as $metric => $column) {
            $dimension->addDimensionMetric(
                new ReportMetric($metric, $column, "renick.matomo::lang.dashboard.metric.$metric", ReportMetric::AGGREGATE_SUM)
            );
        }
    }

    protected function fetchData(ReportFetchData $data): ReportFetchDataResult
    {
        if ($data->dateStart === null) {
            throw new ApplicationException(trans('renick.matomo::lang.dashboard.no_hours'));
        }

        try {
            $rows = $data->dimension->isDate() ? $this->days($data) : $this->rows($data);
        } catch (MatomoException $exception) {
            // October asks for the period before in the same request, and an error there would hide the numbers it already has
            if (!self::isComparison($data)) {
                throw new ApplicationException($exception->getMessage());
            }
            $rows = [];
        }

        if ($data->hideEmptyDimensionValues) {
            $rows = array_filter($rows, static fn ($row) => $row->oc_dimension !== '');
        }

        $rows = array_filter($rows, fn ($row) => $this->isWanted($row->oc_dimension, $data->dimensionFilters ?? []));

        $result = new ReportFetchDataResult();
        $result->setMetricTotals($this->totals($rows, $data->metrics));

        // October puts days into order itself, and needs all of them for weeks and months
        if (!$data->dimension->isDate()) {
            // Matomo lists every kind of device, also those nobody used
            $rows = array_filter($rows, fn ($row) => array_filter($this->totals([$row], $data->metrics)) !== []);
            $result->setTotalRecords(count($rows));
            $rows = $this->sorted($rows, $data->orderRule);
            $page = $data->paginationParams;
            $rows = array_slice($rows, $page ? $page->getOffset() : 0, $page ? $page->getRecordsPerPage() : ($data->limit ?: null));
        }

        return $result->setRows(array_values($rows));
    }

    /** The only sign of it: October puts the same date into both places. */
    private static function isComparison(ReportFetchData $data): bool
    {
        return $data->compareDateStart !== null && $data->dateStart === $data->compareDateStart;
    }

    /** @return object[] */
    private function days(ReportFetchData $data): array
    {
        $rows = [];
        foreach ($this->report('VisitsSummary.get', 'day', $data) as $day => $values) {
            // An empty list: nobody came, or Matomo did not count yet
            if (is_array($values) && $values) {
                $rows[] = $this->row((string) $day, $values, $data->metrics);
            }
        }

        return $rows;
    }

    /** @return object[] */
    private function rows(ReportFetchData $data): array
    {
        $isPages = $data->dimension->getCode() === 'page';
        $rows = [];

        foreach ($this->report(self::REPORTS[$data->dimension->getCode()], 'range', $data, $isPages ? ['flat' => 1] : []) as $values) {
            if (!is_array($values)) {
                continue;
            }

            $label = trim((string) ($values['label'] ?? ''));
            if (!$isPages) {
                $rows[] = $this->row($label, $values, $data->metrics);
                continue;
            }

            // The same page with other parameters behind the question mark is one page. The same path on another host is not
            $address = self::withoutQuery((string) ($values['url'] ?? ''));
            $label = preg_match('#^[a-z]+://([^/]+)(.*)$#is', $address, $parts)
                ? mb_strtolower($parts[1]) . $parts[2]
                : self::withoutQuery($label);
            $row = $this->row($label, $values, $data->metrics);
            if (isset($rows[$label])) {
                foreach ($data->metrics as $metric) {
                    $rows[$label]->{$metric->getDataSetColumnName()} += $row->{$metric->getDataSetColumnName()};
                }
                continue;
            }

            $url = Html::safeUrl($address);
            if ($url !== '') {
                $row->oc_record_url = $url;
            }
            $rows[$label] = $row;
        }

        return array_values($rows);
    }

    /** @throws MatomoException */
    private function report(string $method, string $period, ReportFetchData $data, array $parameters = []): array
    {
        $client = MatomoClient::fromSettings();

        return $client->remember($client->address($method, [
            'period' => $period,
            // Always two days: for a single one Matomo answers without the date
            'date' => $data->dateStart->toDateString() . ',' . $data->dateEnd->toDateString(),
            'filter_limit' => -1,
            'showColumns' => 'nb_visits,nb_actions,nb_hits',
            'language' => app()->getLocale(),
        ] + $parameters), self::LIFETIME, (bool) $data->resetCache);
    }

    private static function withoutQuery(string $address): string
    {
        return preg_replace('/[?#].*$/s', '', $address);
    }

    private function row(string $label, array $values, array $metrics): object
    {
        $row = ['oc_dimension' => $label];
        foreach ($metrics as $metric) {
            $row[$metric->getDataSetColumnName()] = (int) ($values[$metric->getDatabaseColumnName()] ?? 0);
        }

        return (object) $row;
    }

    /** Null without any row: Matomo has no data, which is not the same as nobody. */
    private function totals(array $rows, array $metrics): array
    {
        $totals = [];
        foreach ($metrics as $metric) {
            $totals[$metric->getCode()] = $rows ? array_sum(array_column($rows, $metric->getDataSetColumnName())) : null;
        }

        return $totals;
    }

    /** @param ReportDimensionFilter[] $filters */
    private function isWanted(string $label, array $filters): bool
    {
        $label = mb_strtolower($label);
        $lower = static fn ($value) => is_array($value) ? array_map('mb_strtolower', $value) : mb_strtolower((string) $value);

        foreach ($filters as $filter) {
            $value = $lower($filter->getValue());
            $isMatch = match ($filter->getOperation()) {
                ReportDimensionFilter::OPERATION_EQUALS => $label === $value,
                ReportDimensionFilter::OPERATION_MORE_OR_EQUALS => strcmp($label, $value) >= 0,
                ReportDimensionFilter::OPERATION_LESS_OR_EQUALS => strcmp($label, $value) <= 0,
                ReportDimensionFilter::OPERATION_MORE => strcmp($label, $value) > 0,
                ReportDimensionFilter::OPERATION_LESS => strcmp($label, $value) < 0,
                ReportDimensionFilter::OPERATION_STARTS_WITH => str_starts_with($label, $value),
                ReportDimensionFilter::OPERATION_STRING_INCLUDES => str_contains($label, $value),
                ReportDimensionFilter::OPERATION_ONE_OF => in_array($label, $value, true),
            };

            if (!$isMatch) {
                return false;
            }
        }

        return true;
    }

    private function sorted(array $rows, ?ReportDataOrderRule $rule): array
    {
        if ($rule === null) {
            return $rows;
        }

        $isMetric = $rule->getDataAttributeType() === ReportDataOrderRule::ATTR_TYPE_METRIC;
        $column = $isMetric ? 'oc_metric_' . $rule->getAttributeName() : 'oc_dimension';
        $direction = $rule->isAscending() ? 1 : -1;

        usort($rows, static function ($a, $b) use ($isMetric, $column, $direction) {
            $byLabel = strnatcasecmp($a->oc_dimension, $b->oc_dimension);

            return $isMetric ? ($direction * (($a->{$column} ?? 0) <=> ($b->{$column} ?? 0)) ?: $byLabel) : $direction * $byLabel;
        });

        return $rows;
    }
}
