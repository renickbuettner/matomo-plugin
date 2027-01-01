<?php namespace Renick\Matomo\Classes\Pages;

use Carbon\Carbon;
use Renick\Matomo\Classes\Compat\Format;

/**
 * The bars of the graph with the views of each month: what the view needs to draw them.
 */
final class MonthBars
{
    /** A month with that many views fills the height at least. Otherwise a single view would look like a success. */
    private const FULL = 10;

    /**
     * @return array<int, array{name: string, month: string, short: string, letter: string, year: string, views: int|null, height: float,
     *     isRunning: bool, hasLabel: bool, isLifted: bool}> empty if there is nothing to draw
     */
    public static function of(PageVisits $visits): array
    {
        $months = $visits->months();
        $known = array_filter($months, 'is_int');
        if (!$known) {
            return [];
        }

        $names = array_keys($months);
        $last = count($names) - 1;
        $highest = array_search(array_search(max($known), $known, true), $names, true);
        $lastDay = Carbon::parse($visits->fetch(PageNumbers::MONTHS)->date_to);

        $bars = [];
        foreach ($names as $index => $month) {
            $views = $months[$month];
            // With the day, because "2026-11" alone gets the day of today, and there is no November 31
            $date = Carbon::parse($month . '-01')->locale(app()->getLocale());
            $short = rtrim($date->isoFormat('MMM'), '.');
            $isRunning = $index === $last && !$lastDay->isLastOfMonth();
            $isJanuary = $date->month === 1;

            $bars[] = [
                'name' => $date->isoFormat('MMMM YYYY'),
                'month' => $date->isoFormat('MMMM'),
                'short' => $short,
                'letter' => mb_substr($short, 0, 1),
                // At the first bar too, unless the next one says it
                'year' => $isJanuary || ($index === 0 && $date->month !== 12) ? (string) $date->year : '',
                'views' => $views,
                'height' => round((int) $views / max(self::FULL, ...array_values($known)) * 100, 1),
                'isRunning' => $isRunning,
                'hasLabel' => $views !== null && ($index === $highest || $isRunning),
                'isLifted' => false,
            ];
        }

        $bars[$last]['isLifted'] = $highest !== $last && $bars[$last]['hasLabel'] && self::collide($bars[$highest], $bars[$last], $last - $highest);

        return $bars;
    }

    /** Would the numbers above two bars overlap? On a narrow screen a bar has room for about three characters. */
    private static function collide(array $highest, array $running, int $distance): bool
    {
        return $highest['height'] - $running['height'] < 15
            && $distance * 3 <= (strlen(Format::number($highest['views'])) + strlen(Format::number($running['views']))) / 2;
    }
}
