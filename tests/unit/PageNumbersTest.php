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

    /** @param array $answers one for each period */
    private function refresh(array ...$answers): array
    {
        $sequence = Http::sequence();
        foreach ($answers as $answer) {
            $sequence->push($answer);
        }
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => $sequence]);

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
        ], $ranges);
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

    public function testOneRequestForEachPeriod(): void
    {
        $page = [self::page('https://site.example.invalid/a', 5, 4)];
        $this->assertSame(['last30' => 1, 'before30' => 1, 'last12m' => 1], $this->refresh($page, $page, $page));

        Http::assertSentCount(3);
        Http::assertSent(static function (Request $request) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);

            return $query['method'] === 'Actions.getPageUrls' && $query['period'] === 'range' && $query['date'] === '2026-03-01,2026-03-30'
                && $query['flat'] === '1' && $query['filter_limit'] === '-1' && $query['idSite'] === '7';
        });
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

    /** A database may take both names for the same text. Visitors decide what stands there. */
    public function testHostNamesThatOnlyDifferInAnAccent(): void
    {
        $pages = [
            self::page('https://site.example.invalid/a', 5, 4), self::page('https://síte.example.invalid/a', 1, 1),
            self::page("https://site.example.invalid\u{200B}/a", 1, 1), self::page('https://site.example.invalid /a', 1, 1),
        ];

        $this->assertSame(['last30' => 4, 'before30' => 4, 'last12m' => 4], $this->refresh($pages, $pages, $pages));
        $this->assertSame(12, PageNumber::count());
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
        \Db::statement("CREATE TRIGGER refuse BEFORE INSERT ON renick_matomo_page_numbers WHEN NEW.path = '/new/140' BEGIN SELECT RAISE(ABORT, 'full'); END");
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
        $this->refresh([self::page('https://www.live.example.invalid/News/A?x=1', 5, 4)], [], []);
        $link = Visits::forAddress('/News/A')->reportLink();
        $this->login(['renick.matomo.permissions.page_numbers']);

        $this->assertStringStartsWith('https://matomo.example.invalid/index.php?', $link);
        $this->assertStringContainsString('date=2026-03-01,2026-03-30', $link);
        $this->assertStringEndsWith('&popover=RowAction$3ATransitions$3Aurl$3Ahttps$3A$2F$2Flive.example.invalid$2FNews$2FA', $link);
        $this->assertStringNotContainsString('dummy-token', $link);
        $this->assertStringContainsString('Report on this page in Matomo', Visits::render(Visits::forAddress('/News/A')));

        $unlisted = Visits::forAddress('/b');
        $this->assertFalse($unlisted->hasOwnReport());
        $this->assertStringNotContainsString('popover', $unlisted->reportLink());
        $this->assertStringContainsString('All pages in Matomo', Visits::render($unlisted));
    }

    public function testVanishedPagesAreRemoved(): void
    {
        $a = [self::page('https://site.example.invalid/a', 5, 4)];
        $this->refresh($a, $a, $a);
        $this->refresh([self::page('https://site.example.invalid/b', 1, 1)], $a, $a);

        $this->assertSame(['/b'], PageNumber::where('period', 'last30')->pluck('path')->all());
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
        Http::fake(['*' => Http::sequence()->push($a)->push([])->push($a)]);
        $this->assertSame(0, \Artisan::call('renick:matomo:fetch-pages'), 'no earlier pages is no failure');
        $this->assertStringContainsString('1 pages stored', \Artisan::output());

        SettingsHelper::persist(['remote_url' => '', 'matomo_site_id' => '', 'auth_token' => '']);
        $this->assertSame(1, \Artisan::call('renick:matomo:fetch-pages'));
    }
}
