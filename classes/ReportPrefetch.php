<?php namespace Renick\Matomo\Classes;

use Throwable;

/**
 * October 3 creates all widgets of a dashboard before it renders the first one, each of which would then wait for Matomo on its
 * own. So the widgets announce their report, and the first one to render asks for all of them at once.
 */
final class ReportPrefetch
{
    private const KEY = 'renick.matomo.reports_on_page';

    public static function expect(string $report): void
    {
        app()->instance(self::KEY, array_merge(self::expected(), [$report]));
    }

    public static function run(MatomoReports $reports): void
    {
        $expected = array_values(array_unique(self::expected()));
        app()->instance(self::KEY, []);

        try {
            $reports->prefetch($expected);
        } catch (Throwable $e) {
            // every widget still asks for itself and shows its own failure
        }
    }

    private static function expected(): array
    {
        return app()->bound(self::KEY) ? app(self::KEY) : [];
    }
}
