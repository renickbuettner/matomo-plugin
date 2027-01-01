<?php namespace Renick\Matomo\Tests\Unit;

use Carbon\Carbon;
use Renick\Matomo\Classes\MatomoClient;
use Renick\Matomo\Classes\Pages\MonthBars;
use Renick\Matomo\Classes\Pages\PageNumbers;
use Renick\Matomo\Classes\Pages\PageVisits;
use Renick\Matomo\Classes\Visits;
use Renick\Matomo\Models\PageFetch;

class MonthBarsTest extends MatomoTestCase
{
    /** @param array<string, int> $months views by month */
    private function visits(array $months, string $from = '2025-04-01', string $to = '2026-03-30'): PageVisits
    {
        $fetch = static fn (string $first) => (new PageFetch())->forceFill(['date_from' => $first, 'date_to' => $to, 'fetched_at' => Carbon::parse($to)->addDay()]);

        return new PageVisits(
            new MatomoClient('https://matomo.example.invalid', 'dummy-token', 7),
            true,
            [PageNumbers::LAST_30 => $fetch('2026-03-01'), PageNumbers::MONTHS => $fetch($from)],
            array_map(static fn (int $views) => ['views' => $views, 'visits' => 1], $months + [PageNumbers::LAST_30 => 5])
        );
    }

    public function testBars(): void
    {
        $bars = MonthBars::of($this->visits(['2025-05' => 200, '2025-12' => 0, '2026-02' => 1, '2026-03' => 50]));

        $this->assertCount(12, $bars);
        $this->assertSame([null, 200, 0, 50], [$bars[0]['views'], $bars[1]['views'], $bars[8]['views'], $bars[11]['views']]);
        $this->assertSame([0.0, 100.0, 25.0], [$bars[0]['height'], $bars[1]['height'], $bars[11]['height']]);
        $this->assertSame([1, 11], array_keys(array_filter(array_column($bars, 'hasLabel'))), 'the highest and the running month');
        $this->assertSame([11], array_keys(array_filter(array_column($bars, 'isRunning'))));
        $this->assertSame([0 => '2025', 9 => '2026'], array_filter(array_column($bars, 'year')));
        $this->assertSame(['April 2025', 'Apr', 'A'], [$bars[0]['name'], $bars[0]['short'], $bars[0]['letter']]);
    }

    /** On the first of a month the month before is complete. */
    public function testACompleteMonthIsNotRunning(): void
    {
        $bars = MonthBars::of($this->visits(['2025-05' => 9, '2026-03' => 5], '2025-04-01', '2026-03-31'));

        $this->assertSame([], array_filter(array_column($bars, 'isRunning')));
        $this->assertFalse($bars[11]['hasLabel']);
    }

    public function testFewViewsDoNotFillTheHeight(): void
    {
        $this->assertSame(10.0, MonthBars::of($this->visits(['2026-03' => 1]))[11]['height']);
        $this->assertSame(0.0, MonthBars::of($this->visits(['2026-03' => 0]))[11]['height']);
    }

    public function testNothingToDraw(): void
    {
        $this->assertSame([], MonthBars::of($this->visits([])), 'no month is known');
    }

    public function testLongNumbersSideBySide(): void
    {
        $isLifted = fn (array $months) => MonthBars::of($this->visits($months))[11]['isLifted'];

        $this->assertTrue($isLifted(['2026-02' => 1000000, '2026-03' => 950000]));
        $this->assertTrue($isLifted(['2026-02' => 999, '2026-03' => 998]), 'as wide as the bars of a phone');
        $this->assertFalse($isLifted(['2026-02' => 1000000, '2026-03' => 100000]), 'far below');
        $this->assertFalse($isLifted(['2025-06' => 1000000, '2026-03' => 950000]), 'far away');
        $this->assertFalse($isLifted(['2026-02' => 100, '2026-03' => 95]), 'short enough');
        $this->assertFalse($isLifted(['2026-03' => 1000000]), 'the running month is the highest');
    }

    public function testTheBoxOnThePage(): void
    {
        $this->login(['renick.matomo.permissions.page_numbers']);
        $visits = $this->visits(['2025-05' => 200, '2025-12' => 0, '2026-03' => 50]);
        $html = Visits::render($visits);

        $this->assertSame(12, substr_count($html, '<li tabindex="0"'));
        foreach (['May 2025: <strong>200</strong>', 'June 2025: <strong>no data</strong>', 'December 2025: <strong>0</strong>', 'March not complete yet, as of Mar 31'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringContainsString('aria-label="June 2025: no data"', $html);
        $this->assertStringContainsString('aria-label="March 2026: 50. March not complete yet, as of Mar 31"', $html);
        $this->assertStringContainsString('<style>', $html);
        $this->assertStringNotContainsString('<style>', Visits::render($visits), 'once for a page');
        $this->assertStringNotContainsString('<figure', Visits::render($this->visits([])));
    }
}
