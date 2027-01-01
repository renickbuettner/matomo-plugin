<?php namespace Renick\Matomo\Tests\Unit;

use Cache;
use Carbon\Carbon;
use Http;
use Illuminate\Http\Client\Request;
use Renick\Matomo\Classes\MatomoClient;
use Renick\Matomo\Classes\MatomoException;
use Renick\Matomo\Classes\Pages\PageAddress;
use Renick\Matomo\Classes\Pages\PageNumbers;
use Renick\Matomo\Classes\Pages\PageVisits;
use Renick\Matomo\Classes\Visits;
use Renick\Matomo\Models\PageFetch;
use Renick\Matomo\Models\PageNumber;

class PageNumbersTest extends MatomoTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['app.url' => 'https://site.example.invalid', 'backend.timezone' => 'UTC']);
        Carbon::setTestNow('2026-03-31 08:00:00');
        SettingsHelper::persist(['remote_url' => 'https://matomo.example.invalid/', 'matomo_site_id' => 7, 'auth_token' => 'dummy-token']);
    }

    public function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private static function page(string $url, int $views, int $visits): array
    {
        return ['label' => $url, 'nb_hits' => $views, 'nb_visits' => $visits, 'url' => $url];
    }

    /** @param array $answers one for each range, and as fourth what Matomo has for the months */
    private function refresh(array ...$answers): array
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => self::matomo($answers)]);

        return (new PageNumbers())->refresh(MatomoClient::fromSettings(), 5);
    }

    public function testAddressesAreCompared(): void
    {
        $same = PageAddress::parse('https://WWW.Site.example.invalid:443/News/%C3%84pfel/?a=1#top');
        $this->assertSame(['site.example.invalid', '/news/äpfel'], [$same->host, $same->path]);
        $this->assertSame(['', '/news'], [PageAddress::parse('/news/')->host, PageAddress::parse('/news/')->path]);
        $this->assertSame('/', PageAddress::parse('https://site.example.invalid')->path);
        $this->assertNull(PageAddress::parse(' '));
        $this->assertNull(PageAddress::parse('http://'));
        $this->assertTrue(mb_check_encoding(PageAddress::parse("https://a.example.invalid/x%FF%00y")->path, 'UTF-8'));
        $this->assertStringNotContainsString("\0", PageAddress::parse('/x%00y')->path);
    }

    public function testRangesAreWholeDaysWithoutOverlap(): void
    {
        $ranges = array_map(static fn ($range) => [$range[0]->toDateString(), $range[1]->toDateString()], PageNumbers::ranges());

        $this->assertSame([
            'last30' => ['2026-03-01', '2026-03-30'], 'before30' => ['2026-01-30', '2026-02-28'], 'last12m' => ['2025-03-31', '2026-03-30'],
            'months' => ['2025-04-01', '2026-03-30'],
        ], $ranges);
    }

    /** The day after the 31st, a leap day and New Year must not skip a month. */
    public function testThereAreAlwaysTwelveMonths(): void
    {
        foreach (['2026-12-31' => ['2026-01', '2026-12'], '2027-01-01' => ['2026-01', '2026-12'], '2027-01-02' => ['2026-02', '2027-01'], '2028-03-01' => ['2027-03', '2028-02']] as $today => $ends) {
            Carbon::setTestNow($today . ' 08:00:00');
            [$from, $to] = PageNumbers::ranges()[PageNumbers::MONTHS];
            $months = PageNumbers::monthsBetween($from->toDateString(), $to->toDateString());

            $this->assertCount(12, array_unique($months), $today);
            $this->assertSame($ends, [$months[0], $months[11]], $today);
        }
    }

    /** "Yesterday" is the one of the people in the backend, also shortly after midnight. */
    public function testRangesFollowTheTimezoneOfTheBackend(): void
    {
        Carbon::setTestNow('2026-07-10 22:30:00');
        $lastDay = static fn () => PageNumbers::ranges()['last30'][1]->toDateString();
        $this->assertSame('2026-07-09', $lastDay());

        config(['backend.timezone' => 'Europe/Berlin']);
        $this->assertSame('2026-07-10', $lastDay());
        Carbon::setTestNow('2026-07-10 21:30:00');
        $this->assertSame('2026-07-09', $lastDay());
    }

    public function testOneRequestForEachRangeAndMonth(): void
    {
        $page = [self::page('https://site.example.invalid/a', 5, 4)];
        $this->assertSame(['last30' => 1, 'before30' => 1, 'last12m' => 1, 'months' => 1], $this->refresh($page, $page, $page, ['2026-02' => $page, '2026-03' => $page]));

        Http::assertSentCount(15);
        $months = Http::recorded()->map(static function (array $pair) {
            parse_str(parse_url($pair[0]->url(), PHP_URL_QUERY), $query);

            return $query['period'] === 'month' && $query['flat'] === '1' && $query['filter_limit'] === '-1' ? $query['date'] : null;
        })->filter()->values();
        $this->assertSame(['2025-04-01,2025-04-30', '2026-02-01,2026-02-28', '2026-03-01,2026-03-30', 12], [$months[0], $months[10], $months[11], $months->count()]);
        Http::assertSent(static function (Request $request) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);

            return $query['method'] === 'Actions.getPageUrls' && $query['period'] === 'range' && $query['date'] === '2026-03-01,2026-03-30'
                && $query['flat'] === '1' && $query['filter_limit'] === '-1' && $query['idSite'] === '7';
        });
    }

    public function testTheMonthsStopWhenTheTimeIsUp(): void
    {
        $page = [self::page('https://site.example.invalid/a', 5, 4)];
        Http::fake(['*' => self::matomo([$page, $page, $page, ['2026-03' => $page]])]);

        // No patience at all: the ranges are fakes and answer anyway, for the months nothing is left
        $report = (new PageNumbers())->refresh(MatomoClient::fromSettings(), 0);

        $this->assertSame(1, $report['last30']);
        $this->assertSame('no_answer', $report['months']->reason());
        Http::assertSentCount(3);
    }

    public function testSpellingsOfAPageAreAddedUp(): void
    {
        $this->refresh([
            self::page('https://site.example.invalid/News/', 5, 4), self::page('http://www.site.example.invalid/news?utm=1', 3, 2),
            ['label' => 'Others', 'nb_hits' => 90, 'nb_visits' => 80],
        ], [self::page('https://site.example.invalid/news', 4, 4)], [self::page('https://site.example.invalid/news', 100, 80)]);

        $visits = Visits::forAddress('https://site.example.invalid/news');
        $this->assertSame(PageVisits::KNOWN, $visits->state());
        $this->assertSame([8, 6, 100], [$visits->views(), $visits->visits(), $visits->visits(PageNumbers::LAST_YEAR) + 20]);
        $this->assertSame(100, $visits->change());
        $this->assertSame('2026-03-01', $visits->fetch()->date_from);
        $this->assertFalse($visits->isStale());
    }

    public function testAnUnlistedPageHasNoNumberInsteadOfZero(): void
    {
        $this->refresh([self::page('https://site.example.invalid/a', 5, 4)], [], []);
        $visits = Visits::forAddress('https://site.example.invalid/b');

        $this->assertSame(PageVisits::NO_DATA, $visits->state());
        $this->assertNull($visits->views());
        $this->assertNull($visits->change());
        $this->assertNull(Visits::forAddress('https://site.example.invalid/a')->change(), 'nothing to compare with');
    }

    public function testFailuresAndEmptyAnswersKeepTheOldNumbers(): void
    {
        $page = [self::page('https://site.example.invalid/a', 5, 4)];
        $this->refresh($page, $page, $page);
        Carbon::setTestNow('2026-04-05 08:00:00');

        $report = $this->refresh(['result' => 'error', 'message' => 'x'], [], [self::page('https://site.example.invalid/a', 50, 40)]);

        $this->assertInstanceOf(MatomoException::class, $report['last30']);
        $this->assertSame(['last30'], array_keys(PageNumbers::failures($report)), 'no earlier pages is no failure');
        $visits = Visits::forAddress('/a');
        $this->assertSame([5, 5, 50], [$visits->views(), $visits->views(PageNumbers::BEFORE_30), $visits->views(PageNumbers::LAST_YEAR)]);
        $this->assertSame('2026-03-30', $visits->fetch()->date_to, 'the days still belong to the numbers');
        $this->assertTrue($visits->isStale());
        $this->assertSame(['refused', 'no_pages', null], [
            PageFetch::where('period', 'last30')->value('error'), PageFetch::where('period', 'before30')->value('error'), PageFetch::where('period', 'last12m')->value('error'),
        ]);
    }

    /** Colour is for changes that mean something. */
    public function testTheBadgeStaysCalmWithFewViews(): void
    {
        $this->login(['renick.matomo.permissions.page_numbers']);
        $badges = [];
        foreach ([[60, 50], [30, 50], [50, 51], [9, 3], [0, 5], [1000000, 1], [550, 50], [7, 7]] as [$now, $before]) {
            $this->refresh([self::page('https://site.example.invalid/a', $now, 1)], [self::page('https://site.example.invalid/a', $before, 1)], []);
            preg_match('~<span class="(matomo-visits-change[^"]*)">(.*?)</span>~s', Visits::render(Visits::forAddress('/a')), $match);
            $badges["$before > $now"] = [trim(str_replace('matomo-visits-change', '', $match[1])), trim(strip_tags($match[2]))];
        }

        $this->assertSame([
            '50 > 60' => ['is-more', '20% more'], '50 > 30' => ['is-less', '40% fewer'], '51 > 50' => ['', '2% fewer'], '3 > 9' => ['', '200% more'],
            '5 > 0' => ['', '100% fewer'], '1 > 1000000' => ['is-more', 'over 1,000% more'], '50 > 550' => ['is-more', '1,000% more'], '7 > 7' => ['', 'about as many'],
        ], $badges);
    }

    public function testNumbersOfDifferentRunsAreNotCompared(): void
    {
        $a = [self::page('https://site.example.invalid/a', 5, 4)];
        $this->refresh($a, $a, $a);
        $this->assertSame(0, Visits::forAddress('/a')->change());

        Carbon::setTestNow('2026-04-05 08:00:00');
        $this->login(['renick.matomo.permissions.page_numbers']);
        $this->refresh([self::page('https://site.example.invalid/a', 50, 40)], [], ['result' => 'error']);
        $visits = Visits::forAddress('/a');

        $this->assertSame([50, 5], [$visits->views(), $visits->views(PageNumbers::BEFORE_30)]);
        $this->assertNull($visits->change());
        $html = Visits::render($visits);
        $this->assertStringContainsString('April 4, 2026', $html);
        $this->assertStringContainsString('March 30, 2026', $html, 'the older 12 months say so');
    }

    /** Many pages only had visitors months ago. */
    public function testAPageOfEarlierMonthsHasNoDataNow(): void
    {
        $other = [self::page('https://site.example.invalid/b', 1, 1)];
        $old = [self::page('https://site.example.invalid/a', 9, 8)];
        $this->login(['renick.matomo.permissions.page_numbers']);
        $this->refresh($other, $old, $old, ['2026-01' => $old, '2026-03' => $other]);
        $visits = Visits::forAddress('/a');

        $this->assertSame(PageVisits::NO_DATA, $visits->state());
        $this->assertTrue($visits->hasOlderNumbers());
        $this->assertSame([null, 9, null], [$visits->views(), $visits->views(PageNumbers::LAST_YEAR), $visits->change()]);
        $html = Visits::render($visits);
        $this->assertStringContainsString('does not list this page in the last 30 days', $html);
        $this->assertStringContainsString('January 2026: <strong>9</strong>', $html);

        $this->assertFalse(Visits::forAddress('/c')->hasOlderNumbers());
        $this->assertStringNotContainsString('<figure', Visits::render(Visits::forAddress('/c')));
    }

    public function testMonthsOfAPage(): void
    {
        $page = static fn (int $views) => [self::page('https://site.example.invalid/a', $views, 1)];
        $this->assertSame([], Visits::forAddress('/a')->months(), 'never fetched');
        $this->refresh($page(5), [], $page(30), [
            '2025-04' => $page(7), '2025-05' => [], '2025-12' => [self::page('https://site.example.invalid/A/', 2, 1), self::page('https://www.site.example.invalid/a?x=1', 3, 1)],
            '2026-02' => $page(0), '2026-03' => $page(6),
        ]);

        $this->assertSame([
            '2025-04' => 7, '2025-05' => null, '2025-06' => null, '2025-07' => null, '2025-08' => null, '2025-09' => null,
            '2025-10' => null, '2025-11' => null, '2025-12' => 5, '2026-01' => null, '2026-02' => 0, '2026-03' => 6,
        ], Visits::forAddress('/a')->months());
        $this->assertSame(array_fill(0, 12, null), array_values(Visits::forAddress('/b')->months()));
        $this->assertSame([], (new PageNumbers())->find([[PageAddress::parse('https://site.example.invalid/a')]])[0]->months(), 'a list leaves them out');
        $this->assertSame(1, (int) PageFetch::where('period', 'months')->value('pages'), 'one page in several months');
    }

    public function testOldMonthsGoAndAFailureKeepsThem(): void
    {
        $page = static fn (int $views) => [self::page('https://site.example.invalid/a', $views, 1)];
        $this->refresh($page(5), $page(5), $page(30), ['2025-04' => $page(7), '2026-03' => $page(6)]);
        Carbon::setTestNow('2026-05-05 08:00:00');

        foreach ([['result' => 'error', 'message' => 'x'], $page(1), ['2020-01' => $page(1)]] as $answer) {
            $report = $this->refresh($page(5), $page(5), $page(30), $answer);
            $this->assertSame(['months'], array_keys(PageNumbers::failures($report)));
            $months = Visits::forAddress('/a')->months();
            $this->assertSame(['2025-04', 7, 6], [array_key_first($months), $months['2025-04'], $months['2026-03']], 'they still belong to the days of their run');
        }

        foreach ([['result' => 'error', 'message' => 'x'], false, ['foo', 'bar']] as $broken) {
            $report = $this->refresh($page(5), $page(5), $page(30), ['2025-06' => $page(1), '2026-04' => $broken, '2026-05' => $page(1)]);
            $this->assertSame('unreadable', PageNumbers::failures($report)['months']->reason(), 'one broken month');
            $this->assertSame(7, Visits::forAddress('/a')->months()['2025-04']);
        }

        $this->assertSame([], PageNumbers::failures($this->refresh($page(5), $page(5), $page(30), ['2026-04' => [], '2026-05' => []])), 'a young website');
        $this->refresh($page(5), $page(5), $page(30), ['2026-04' => $page(4), '2026-05' => $page(1)]);
        $this->assertSame(['2026-04', '2026-05'], PageNumber::where('period', 'like', '20%')->orderBy('period')->pluck('period')->all());
        $this->assertSame([5, 5, 30], [Visits::forAddress('/a')->views(), Visits::forAddress('/a')->views(PageNumbers::BEFORE_30), Visits::forAddress('/a')->views(PageNumbers::LAST_YEAR)]);
    }

    /** As one of several months fails, none is replaced. More rows than fit into one statement. */
    public function testMonthsAreStoredAllOrNothing(): void
    {
        $rows = static fn (int $views) => array_map(static fn (int $i) => self::page("https://site.example.invalid/$i", $views, 1), range(1, 400));
        \Db::enableQueryLog();
        $this->assertSame(400, $this->refresh($rows(1), [], [], ['2026-01' => $rows(1), '2026-02' => $rows(2)])['months']);
        $inserts = array_filter(\Db::getQueryLog(), static fn (array $query) => preg_match('/^insert into .renick_matomo_page_numbers/i', $query['query']));
        \Db::disableQueryLog();
        $this->assertNotEmpty($inserts);
        $this->assertLessThanOrEqual(999, max(array_map(static fn (array $query) => count($query['bindings']), $inserts)), 'the limit of older SQLite');
        $this->assertSame(800, PageNumber::where('period', 'like', '2026-%')->count());

        \Db::statement("CREATE TRIGGER refuse BEFORE INSERT ON renick_matomo_page_numbers WHEN NEW.period = '2026-03' AND NEW.path = '/390' BEGIN SELECT RAISE(ABORT, 'full'); END");
        $report = $this->refresh($rows(1), [], [], ['2026-01' => $rows(8), '2026-03' => $rows(9)]);
        \Db::statement('DROP TRIGGER refuse');

        $this->assertSame('not_stored', $report['months']->reason());
        $months = Visits::forAddress('/5')->months();
        $this->assertSame([1, 2, null], [$months['2026-01'], $months['2026-02'], $months['2026-03']]);
    }

    /** With several hosts a path alone belongs to the current site, and never gets the numbers of another one. */
    public function testAPathAloneWithSeveralHosts(): void
    {
        if (!class_exists(\System\Models\SiteDefinition::class)) {
            $this->markTestSkipped('October without several sites');
        }
        $sites = [];
        foreach (['one', 'two'] as $name) {
            $sites[$name] = new \System\Models\SiteDefinition();
            $sites[$name]->forceFill([
                'name' => $name, 'code' => $name, 'is_enabled' => true, 'locale' => 'en', 'is_custom_url' => true,
                'app_url' => "https://$name.example.invalid", 'is_prefixed' => $name === 'two', 'route_prefix' => $name === 'two' ? '/de' : '',
            ]);
            $sites[$name]->forceSave();
        }
        $manager = \System\Classes\SiteManager::instance();
        $manager->resetCache();
        $this->refresh([self::page('https://one.example.invalid/a', 1, 1), self::page('https://two.example.invalid/a', 2, 1), self::page('https://three.example.invalid/b', 3, 1)], [], []);

        $views = [];
        foreach ($sites as $name => $site) {
            $manager->setActiveSiteId($site->id);
            $views[$name] = [Visits::forAddress('/a')->views(), Visits::forAddress('a')->views(), Visits::forAddress('/b')->views()];
        }
        $manager->setActiveSiteId(null);
        array_map(static fn ($site) => $site->delete(), $sites);
        $manager->resetCache();

        $this->assertSame(['one' => [1, 1, null], 'two' => [2, 2, null]], $views);
        $this->assertSame(PageVisits::NO_ADDRESS, Visits::forAddress(' ')->state());
    }

    /** A database may take both names for the same text. Visitors decide what stands there. */
    public function testHostNamesThatOnlyDifferInAnAccent(): void
    {
        $pages = [
            self::page('https://site.example.invalid/a', 5, 4), self::page('https://síte.example.invalid/a', 1, 1),
            self::page("https://site.example.invalid\u{200B}/a", 1, 1), self::page('https://site.example.invalid /a', 1, 1),
        ];

        $this->assertSame(['last30' => 4, 'before30' => 4, 'last12m' => 4, 'months' => 4], $this->refresh($pages, $pages, $pages, ['2026-03' => $pages]));
        $this->assertSame(16, PageNumber::count());
        $this->assertNull(PageFetch::where('period', 'last30')->value('error'));
    }

    public function testNumbersThatCannotBeStoredKeepTheOldOnes(): void
    {
        $this->refresh([self::page('https://site.example.invalid/a', 5, 4)], [], [self::page('https://site.example.invalid/a', 9, 9)]);
        $fetchedAt = PageFetch::where('period', 'last30')->value('fetched_at');
        Carbon::setTestNow('2026-04-05 08:00:00');
        $logged = [];
        \Event::listen(\Illuminate\Log\Events\MessageLogged::class, static function ($event) use (&$logged) {
            $logged[] = $event->message;
        });

        // The second block of rows fails, after the old ones are deleted
        $rows = array_map(static fn (int $i) => self::page("https://site.example.invalid/new/$i", 1, 1), range(1, 150));
        \Db::statement("CREATE TRIGGER refuse BEFORE INSERT ON renick_matomo_page_numbers WHEN NEW.path = 'https://site.example.invalid/new/140' BEGIN SELECT RAISE(ABORT, 'full'); END");
        $report = $this->refresh($rows, [], [self::page('https://site.example.invalid/a', 10, 10)]);
        \Db::statement('DROP TRIGGER refuse');

        $this->assertSame('not_stored', $report['last30']->reason());
        $this->assertSame(1, $report['last12m'], 'the other periods are asked all the same');
        $this->assertSame([5, 10], [Visits::forAddress('/a')->views(), Visits::forAddress('/a')->views(PageNumbers::LAST_YEAR)]);
        $fetch = PageFetch::where('period', 'last30')->first();
        $this->assertSame(['not_stored', 1, '2026-03-30'], [$fetch->error, (int) $fetch->pages, $fetch->date_to]);
        $this->assertEquals($fetchedAt, $fetch->fetched_at);
        $this->assertStringNotContainsString('/new/', implode(' ', $logged), 'no addresses of visitors in the log');
    }

    public function testTheSameAddressTwiceCountsOnce(): void
    {
        $page = [self::page('https://site.example.invalid/a', 5, 4)];
        $this->refresh($page, $page, $page);
        $address = PageAddress::parse('/a');

        $this->assertSame(5, (new PageNumbers())->find([[$address, $address]])[0]->views());
    }

    public function testTheReportIsAboutThePageUnderTheNameMatomoKnows(): void
    {
        $this->refresh([
            self::page('https://www.live.example.invalid/news/a', 2, 2),
            self::page('https://www.live.example.invalid/News/A/?x=1', 5, 4),
        ], [], []);
        $link = Visits::forAddress('/News/A')->reportLink();
        $this->login(['renick.matomo.permissions.page_numbers']);

        $this->assertStringStartsWith('https://matomo.example.invalid/index.php?', $link);
        $this->assertStringContainsString('date=2026-03-01,2026-03-30', $link);
        $this->assertStringEndsWith('&popover=RowAction$3ATransitions$3Aurl$3Ahttps$3A$2F$2Fwww.live.example.invalid$2FNews$2FA$2F$3Fx$3D1', $link);
        $this->assertStringNotContainsString('dummy-token', $link);
        $this->assertStringContainsString('Report on this page in Matomo', Visits::render(Visits::forAddress('/News/A')));

        $unlisted = Visits::forAddress('/b');
        $this->assertFalse($unlisted->hasOwnReport());
        $this->assertStringNotContainsString('popover', $unlisted->reportLink());
        $this->assertStringContainsString('All pages in Matomo', Visits::render($unlisted));
    }

    public function testAFetchThatFinishesWhileReadingIsReadAgain(): void
    {
        $this->refresh([self::page('https://site.example.invalid/a', 5, 4)], [], []);
        $done = false;
        \Db::listen(static function ($query) use (&$done) {
            if ($done || !str_starts_with($query->sql, 'select') || !str_contains($query->sql, 'page_numbers')) {
                return;
            }
            $done = true;
            PageNumber::where('period', 'last30')->update(['views' => 9]);
            \Db::table('renick_matomo_page_fetches')->where('period', 'last30')->update(['date_to' => '2026-04-01', 'fetched_at' => '2026-04-01 03:00:00']);
        });

        $page = Visits::forAddress('/a');

        $this->assertSame([9, '2026-04-01'], [$page->views(), $page->fetch()->date_to]);
    }

    public function testAFailureThatCannotBeNotedIsStillReported(): void
    {
        Http::fake(['*' => Http::response(['result' => 'error', 'message' => 'no'])]);
        \Schema::drop('renick_matomo_page_fetches');

        $report = (new PageNumbers())->refresh(\Renick\Matomo\Classes\MatomoClient::fromSettings(), 5);

        $this->assertSame('refused', $report[PageNumbers::LAST_30]->reason());
    }

    public function testARunThatLostItsLockStopsAndLeavesTheOtherOne(): void
    {
        $answer = [self::page('https://site.example.invalid/a', 5, 4)];
        $count = 0;
        Http::fake(static function () use (&$count, $answer) {
            $count++;
            // The lease ran out and another run took over
            \Cache::put('renick_matomo_fetching_pages', 'another', 60);

            return Http::response($answer);
        });

        $report = (new PageNumbers())->refresh(\Renick\Matomo\Classes\MatomoClient::fromSettings(), 5);

        $this->assertSame(1, $count);
        $this->assertSame('another', \Cache::get('renick_matomo_fetching_pages'));
        $this->assertSame(['busy'], array_map(static fn ($result) => $result->reason(), array_values(PageNumbers::failures($report))));
        $this->assertSame(0, PageNumber::count(), 'the other run has newer numbers');
        $this->assertSame(0, PageFetch::count(), 'nothing to note either');
    }

    /** Another run may have taken the lock and released it again, its numbers are newer. */
    public function testAnExpiredLockIsNotTakenAgain(): void
    {
        Http::fake(['*' => Http::response([self::page('https://site.example.invalid/a', 5, 4)])]);
        // Gone right after the first period is stored
        \Event::listen(\Illuminate\Database\Events\TransactionCommitted::class, static fn () => \Db::transactionLevel() || \Cache::forget('renick_matomo_fetching_pages'));

        $report = (new PageNumbers())->refresh(MatomoClient::fromSettings(), 5);

        Http::assertSentCount(1);
        $this->assertSame('busy', $report['before30']->reason());
        $this->assertFalse(\Cache::has('renick_matomo_fetching_pages'));
    }

    public function testTheLockLostBetweenTwoPeriodsIsReported(): void
    {
        $answer = [self::page('https://site.example.invalid/a', 5, 4)];
        Http::fake(['*' => Http::response($answer)]);
        // Right after the first period is stored
        \Event::listen(\Illuminate\Database\Events\TransactionCommitted::class, static fn () => \Db::transactionLevel() || \Cache::put('renick_matomo_fetching_pages', 'another', 60));

        $report = (new PageNumbers())->refresh(MatomoClient::fromSettings(), 5);

        $this->assertSame(1, $report['last30']);
        $this->assertSame('busy', PageNumbers::failures($report)['before30']->reason());
    }

    /** Takes a few seconds, because only the time tells a slow answer from nobody there. */
    public function testASlowAnswerOnlyFailsItsPeriod(): void
    {
        $count = 0;
        Http::fake(static function () use (&$count) {
            if (++$count === 1) {
                sleep(MatomoClient::CONNECT_SECONDS + 1);
                throw new \Illuminate\Http\Client\ConnectionException('timed out');
            }

            return Http::response([self::page('https://site.example.invalid/a', 5, 4)]);
        });

        $report = (new PageNumbers())->refresh(MatomoClient::fromSettings(), 10);

        $this->assertSame('no_answer', $report['last30']->reason());
        $this->assertSame([1, 1], [$report['before30'], $report['last12m']]);
    }

    /** Older SQLite takes 999 values at once, and a list does not have to be paginated. */
    public function testMorePagesThanFitIntoOneQuery(): void
    {
        $this->refresh([self::page('https://site.example.invalid/1', 5, 4), self::page('https://site.example.invalid/1500', 7, 4)], [], []);
        $addresses = array_map(static fn (int $i) => [PageAddress::parse("/$i")], range(1, 1500));
        \Db::enableQueryLog();

        $found = (new PageNumbers())->find($addresses);

        $this->assertLessThanOrEqual(999, max(array_map(static fn (array $query) => count($query['bindings']), \Db::getQueryLog())));
        \Db::disableQueryLog();
        $this->assertSame([5, 7], [$found[0]->views(), $found[1499]->views()]);
    }

    public function testAnAddressWithANulIsNotKeptAsItIs(): void
    {
        $this->refresh([self::page("https://site.example.invalid/a\0b", 5, 4)], [], []);

        $this->assertSame(['/ab'], PageNumber::where('period', 'last30')->pluck('path')->all());
    }

    /** A first run finds no page in the last 30 days, but older ones. */
    public function testOlderNumbersAreShownWithoutTheLast30Days(): void
    {
        $a = [self::page('https://site.example.invalid/a', 5, 4)];
        $this->refresh([], [], $a, ['2026-01' => $a]);
        $this->login(['renick.matomo.permissions.page_numbers']);

        $html = Visits::render(Visits::forAddress('/a'));

        foreach (['not fetched yet', 'Views per month', 'Last 12 months: ', 'Views per month: '] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringNotContainsString('No numbers were fetched', $html);
        $this->assertStringNotContainsString('in Matomo</a>', $html);
    }

    public function testVanishedPagesAreRemoved(): void
    {
        $a = [self::page('https://site.example.invalid/a', 5, 4)];
        $this->refresh($a, $a, $a);
        $this->refresh([self::page('https://site.example.invalid/b', 1, 1)], $a, $a);

        $this->assertSame(['https://site.example.invalid/b'], PageNumber::where('period', 'last30')->pluck('path')->all());
    }

    public function testAMissingMatomoIsAskedOnce(): void
    {
        $count = 0;
        Http::fake(static function () use (&$count) {
            $count++;
            throw new \Illuminate\Http\Client\ConnectionException('gone');
        });
        $report = (new PageNumbers())->refresh(MatomoClient::fromSettings(), 5);

        $this->assertSame(1, $count);
        $this->assertSame('no_answer', $report['last30']->reason());
        $this->assertSame(PageVisits::NOT_FETCHED, Visits::forAddress('/a')->state());
    }

    public function testTheStatusOfAFailureIsKept(): void
    {
        Http::fake(['*' => Http::response('', 503)]);
        (new PageNumbers())->refresh(MatomoClient::fromSettings(), 5);

        $this->assertStringContainsString('503', PageFetch::where('period', 'last30')->first()->errorText());
    }

    public function testOnlyOneRunAtATime(): void
    {
        Http::fake();
        Cache::add('renick_matomo_fetching_pages', 1, 60);

        $this->expectException(MatomoException::class);
        try {
            (new PageNumbers())->refresh(MatomoClient::fromSettings(), 5);
        } finally {
            Http::assertNothingSent();
        }
    }

    public function testNumbersOfAnotherMatomoAreNotShown(): void
    {
        $a = [self::page('https://site.example.invalid/a', 5, 4)];
        $this->refresh($a, $a, $a);
        SettingsHelper::persist(['remote_url' => 'https://matomo.example.invalid/', 'matomo_site_id' => 8, 'auth_token' => 'dummy-token']);
        $this->assertSame(PageVisits::NOT_FETCHED, Visits::forAddress('/a')->state());

        SettingsHelper::persist(['remote_url' => '', 'matomo_site_id' => '', 'auth_token' => '']);
        $this->assertSame(PageVisits::NOT_SET_UP, Visits::forAddress('/a')->state());
    }

    public function testBrokenAddressesDoNotSpoilTheRun(): void
    {
        $report = $this->refresh([
            self::page('https://site.example.invalid/a%FF%00', 1, 1), self::page('https://site.example.invalid/' . str_repeat('x', 5000), 1, 1),
            ['label' => 'x', 'url' => ['no', 'text']], self::page('https://site.example.invalid/ok', -3, 2),
        ], [], []);

        $this->assertSame(3, $report['last30']);
        $this->assertSame(0, Visits::forAddress('/ok')->views());
    }

    public function testOtherHostNamesOnlyCountIfThereIsOneOwnHost(): void
    {
        $addresses = [PageAddress::parse('https://site.example.invalid/a')];
        $isSamePage = new \ReflectionMethod(PageNumbers::class, 'isSamePage');
        $isSamePage->setAccessible(true);

        $this->assertTrue($isSamePage->invoke(null, $addresses[0], 'live.example.invalid', ['site.example.invalid' => true]));
        $this->assertFalse($isSamePage->invoke(null, $addresses[0], 'live.example.invalid', ['site.example.invalid' => true, 'b.example.invalid' => true]));
        $this->assertFalse($isSamePage->invoke(null, PageAddress::parse('https://foreign.example.invalid/a'), 'live.example.invalid', ['site.example.invalid' => true]));
        $this->assertTrue($isSamePage->invoke(null, PageAddress::parse('https://foreign.example.invalid/a'), 'foreign.example.invalid', []));
    }

    public function testCommandReportsEachPeriod(): void
    {
        $a = [self::page('https://site.example.invalid/a', 5, 4)];
        Http::fake(['*' => self::matomo([$a, [], $a, ['2026-03' => $a]])]);
        $this->assertSame(0, \Artisan::call('renick:matomo:fetch-pages'), 'no earlier pages is no failure');
        $this->assertStringContainsString('1 pages stored', \Artisan::output());

        SettingsHelper::persist(['remote_url' => '', 'matomo_site_id' => '', 'auth_token' => '']);
        $this->assertSame(1, \Artisan::call('renick:matomo:fetch-pages'));
    }
}
