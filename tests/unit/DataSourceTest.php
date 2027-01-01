<?php namespace Renick\Matomo\Tests\Unit;

use Cache;
use Carbon\Carbon;
use Dashboard\Classes\ReportDataOrderRule;
use Dashboard\Classes\ReportDataPaginationParams;
use Dashboard\Classes\ReportDataSourceBase;
use Dashboard\Classes\ReportDimensionFilter;
use Dashboard\Classes\ReportFetchData;
use Dashboard\Classes\ReportFetchDataResult;
use Http;
use Illuminate\Http\Client\Request;
use Renick\Matomo\Classes\Dashboard\MatomoDataSource;

/** Needs the dashboard of October 4.4. */
class DataSourceTest extends MatomoTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        if (!class_exists(ReportFetchData::class)) {
            $this->markTestSkipped('October without the new dashboard');
        }
        Cache::flush();
        SettingsHelper::persist(['remote_url' => 'https://matomo.example.invalid/', 'matomo_site_id' => 7, 'auth_token' => 'dummy-token']);
    }

    private function fetch(string $dimension, array $metrics, array $more = []): ReportFetchDataResult
    {
        $data = new ReportFetchData();
        $values = $more + [
            'dimensionCode' => $dimension, 'metricCodes' => $metrics, 'metricsConfiguration' => [],
            'dateStart' => Carbon::parse('2026-03-01'), 'dateEnd' => Carbon::parse('2026-03-03'), 'startTimestamp' => null,
            'dimensionFilters' => [], 'groupInterval' => ReportDataSourceBase::GROUP_INTERVAL_DAY,
            'orderRule' => new ReportDataOrderRule(ReportDataOrderRule::ATTR_TYPE_METRIC, $metrics[0], false),
        ];
        foreach ($values as $name => $value) {
            $data->{$name} = $value;
        }

        return (new MatomoDataSource())->getData($data);
    }

    public function testCreatingItAsksNobody(): void
    {
        Http::fake();
        $codes = array_map(static fn ($dimension) => $dimension->getCode(), (new MatomoDataSource())->getAvailableDimensions());

        foreach (['date', 'page', 'referrer_type', 'campaign', 'device', 'browser', 'country'] as $code) {
            $this->assertContains($code, $codes);
        }
        Http::assertNothingSent();
    }

    public function testDays(): void
    {
        Http::fake(['*' => Http::response(['2026-03-01' => ['nb_visits' => 3, 'nb_actions' => 5], '2026-03-02' => [], '2026-03-03' => ['nb_visits' => 4, 'nb_actions' => 6]])]);
        $result = $this->fetch('date', ['visits', 'actions'], ['orderRule' => new ReportDataOrderRule(ReportDataOrderRule::ATTR_TYPE_DIMENSION)]);

        $this->assertSame(7, (int) array_sum(array_map(static fn ($row) => ((object) $row)->oc_metric_visits, $result->getRows())));
        Http::assertSent(static fn (Request $request) => str_contains($request->url(), 'period=day&date=2026-03-01%2C2026-03-03'));
        Http::assertSentCount(1);
    }

    public function testPagesAreSortedAddedUpAndLimited(): void
    {
        Http::fake(['*' => Http::response([
            ['label' => '/a?x=1', 'nb_hits' => 4, 'nb_visits' => 3, 'url' => 'https://site.example.invalid/a?x=1'],
            ['label' => '/b', 'nb_hits' => 5, 'nb_visits' => 5, 'url' => 'javascript:alert(1)'],
            ['label' => '/a', 'nb_hits' => 4, 'nb_visits' => 3, 'url' => 'https://site.example.invalid/a'],
            ['label' => '/c', 'nb_hits' => 1, 'nb_visits' => 1],
        ])]);
        $result = $this->fetch('page', ['pageviews'], ['limit' => 2]);
        $rows = array_map(static fn ($row) => (array) $row, $result->getRows());

        $this->assertSame([['site.example.invalid/a', 8], ['/b', 5]], array_map(static fn ($row) => [$row['oc_dimension'], (int) $row['oc_metric_pageviews']], $rows));
        $this->assertSame('https://site.example.invalid/a', $rows[0]['oc_record_url']);
        $this->assertEmpty($rows[1]['oc_record_url'] ?? null, 'only web addresses become links');
        $this->assertSame(14, $result->getMetricTotals()['pageviews'] ?? null, 'the sum is about all pages');
    }

    public function testTheSamePathOnTwoHostsIsTwoPages(): void
    {
        Http::fake(['*' => Http::response([
            ['label' => '/news', 'nb_hits' => 4, 'url' => 'https://one.example.invalid/news'],
            ['label' => '/news', 'nb_hits' => 3, 'url' => 'https://Two.example.invalid/news?x=1'],
            ['label' => '/news', 'nb_hits' => 2, 'url' => 'http://two.example.invalid/news'],
        ])]);
        $rows = array_map(static fn ($row) => (array) $row, $this->fetch('page', ['pageviews'])->getRows());

        $this->assertSame(
            [['two.example.invalid/news', 5], ['one.example.invalid/news', 4]],
            array_map(static fn ($row) => [$row['oc_dimension'], (int) $row['oc_metric_pageviews']], $rows)
        );
    }

    public function testUniqueViewsAreNotAddedUp(): void
    {
        $page = \Dashboard\Classes\ReportDimension::findDimensionByCode((new MatomoDataSource())->getAvailableDimensions(), 'page');

        $this->assertSame(['pageviews'], array_values(array_map(static fn ($metric) => $metric->getCode(), $page->getAvailableMetrics())));
    }

    public function testWithoutAnOrderTheRowsStayAsTheyCome(): void
    {
        Http::fake(['*' => Http::response([['label' => 'b', 'nb_visits' => 1], ['label' => 'a', 'nb_visits' => 2]])]);
        $rows = $this->fetch('device', ['visits'], ['orderRule' => null])->getRows();

        $this->assertSame(['b', 'a'], array_map(static fn ($row) => ((object) $row)->oc_dimension, array_values($rows)));
    }

    public function testAMissingMatomoIsAnErrorOfTheWidgetOnly(): void
    {
        Http::fake(['*' => Http::response(['result' => 'error', 'message' => 'secret detail'])]);

        $this->expectException(\ApplicationException::class);
        $this->expectExceptionMessage('Matomo refused the request');
        $this->fetch('device', ['visits']);
    }

    public function testNoDataIsNotZero(): void
    {
        Http::fake(['*' => Http::response([])]);
        $result = $this->fetch('campaign', ['visits']);

        $this->assertSame([], $result->getRows());
        $this->assertNull($result->getMetricTotals()['visits'] ?? null);
    }

    /** October asks for both periods in one request, and an exception would throw away the first answer. */
    public function testAFailedComparisonDoesNotHideTheNumbers(): void
    {
        Http::fake(static fn (Request $request) => str_contains($request->url(), '2026-02-26')
            ? Http::response('', 503)
            : Http::response([['label' => 'Desktop', 'nb_visits' => 4]]));
        $before = Carbon::parse('2026-02-26');
        $compare = ['compareDateStart' => $before, 'compareDateEnd' => Carbon::parse('2026-02-28')];

        $this->assertSame(4, $this->fetch('device', ['visits'], $compare)->getMetricTotals()['visits']);
        foreach (['device', 'date'] as $dimension) {
            $result = $this->fetch($dimension, ['visits'], ['dateStart' => $before, 'dateEnd' => $compare['compareDateEnd']] + $compare
                + ['orderRule' => new ReportDataOrderRule(ReportDataOrderRule::ATTR_TYPE_DIMENSION)]);
            $this->assertNull($result->getMetricTotals()['visits'], $dimension . ': unknown, not zero');
        }

        // The same days chosen by hand are no comparison
        $this->expectException(\ApplicationException::class);
        $this->fetch('device', ['visits'], ['dateStart' => $before, 'dateEnd' => $compare['compareDateEnd']]);
    }

    public function testKindsNobodyUsedAreLeftOut(): void
    {
        Http::fake(['*' => Http::response([['label' => 'Desktop', 'nb_visits' => 4], ['label' => 'Television', 'nb_visits' => 0]])]);
        $result = $this->fetch('device', ['visits']);
        $this->assertSame(['Desktop'], array_column($result->getRows(), 'oc_dimension'));
        $this->assertSame(1, $result->getTotalRecords());

        Cache::flush();
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => Http::response([['label' => 'Television', 'nb_visits' => 0]])]);
        $this->assertSame(0, $this->fetch('device', ['visits'])->getMetricTotals()['visits'], 'Matomo says nobody');
    }

    public function testDaysWithoutAnAnswerAreNoRows(): void
    {
        $data = new ReportFetchData();
        $data->dateStart = Carbon::parse('2026-03-01');
        $data->dateEnd = Carbon::parse('2026-03-02');
        $data->metrics = [];
        Http::fake(['*' => Http::response(['2026-03-01' => ['nb_visits' => 3], '2026-03-02' => []])]);
        $days = new \ReflectionMethod(MatomoDataSource::class, 'days');
        $days->setAccessible(true);

        $this->assertSame(['2026-03-01'], array_column($days->invoke(new MatomoDataSource(), $data), 'oc_dimension'));
    }

    public function testFiltersAndPagesOfATable(): void
    {
        Http::fake(['*' => Http::response(array_map(
            static fn (int $i) => ['label' => ($i % 2 ? '/news/' : '/shop/') . $i, 'nb_hits' => 100 - $i], range(1, 9)
        ))]);
        $labels = fn (array $more) => array_column($this->fetch('page', ['pageviews'], $more)->getRows(), 'oc_dimension');
        $filter = static fn (string $operation, $value) => ['dimensionFilters' => [
            new ReportDimensionFilter(ReportDimensionFilter::ATTR_TYPE_DIMENSION, null, $operation, $value),
        ]];

        $this->assertSame(['/shop/2', '/shop/4', '/shop/6', '/shop/8'], $labels($filter(ReportDimensionFilter::OPERATION_STARTS_WITH, '/SHOP')));
        $this->assertSame(['/news/3'], $labels($filter(ReportDimensionFilter::OPERATION_ONE_OF, ['/news/3', '/x'])));
        $this->assertSame(['/news/5', '/shop/6'], $labels(['paginationParams' => new ReportDataPaginationParams(2, 2)]));
        $this->assertSame(9, $this->fetch('page', ['pageviews'], ['paginationParams' => new ReportDataPaginationParams(2, 2)])->getTotalRecords());
        Http::assertSentCount(1);
    }

    public function testRefreshAsksAgain(): void
    {
        Http::fake(['*' => Http::response([['label' => 'Desktop', 'nb_visits' => 4]])]);
        $this->fetch('device', ['visits']);
        $this->fetch('device', ['visits']);
        Http::assertSentCount(1);
        $this->fetch('device', ['visits'], ['resetCache' => true]);
        Http::assertSentCount(2);
    }

    public function testOnlyWithPermission(): void
    {
        $manager = \Dashboard\Classes\DashManager::instance();
        $this->login(['renick.matomo.permissions.page_numbers']);
        $this->assertNull($manager->getDataSource(MatomoDataSource::class));

        $this->login(['renick.matomo.permissions.report_widgets']);
        $this->assertInstanceOf(MatomoDataSource::class, $manager->getDataSource(MatomoDataSource::class));
    }

    public function testReadyMadeDashboardUsesKnownReports(): void
    {
        $definition = \Symfony\Component\Yaml\Yaml::parseFile(__DIR__ . '/../../dashboards/matomo.yaml');
        $source = new MatomoDataSource();
        $dimensions = [];
        foreach ($source->getAvailableDimensions() as $dimension) {
            $dimensions[$dimension->getCode()] = array_map(static fn ($metric) => $metric->getCode(), $dimension->getAvailableMetrics());
        }

        foreach ($definition['reports'] as $name => $report) {
            if ($report['type'] === 'notice') {
                continue;
            }
            $this->assertSame(MatomoDataSource::class, $report['dataSource'], $name);
            foreach (isset($report['metric']) ? [$report['metric']] : array_keys($report['metrics']) as $metric) {
                $this->assertContains($metric, $dimensions[$report['dimension']], $name);
            }
        }
        $this->assertSame(['renick.matomo.permissions.report_widgets'], $definition['permissions']);
    }
}
