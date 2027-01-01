<?php namespace Renick\Matomo\Classes\Compat;

use Backend\Models\Preference;
use Carbon\Carbon;
use Throwable;

/**
 * Numbers and dates as the person in the backend reads them.
 */
class Format
{
    public static function number(int $number): string
    {
        return number_format($number, 0, '', (string) trans('renick.matomo::lang.thousands_separator'));
    }

    /** @param Carbon|string $day a day without a time, so no timezone is applied */
    public static function day($day): string
    {
        return Carbon::parse($day)->locale(app()->getLocale())->isoFormat('LL');
    }

    /** @param string $month as Y-m */
    public static function month(string $month): string
    {
        return Carbon::parse("$month-01")->locale(app()->getLocale())->isoFormat('MMMM YYYY');
    }

    /** @param Carbon|string $time as stored in the database */
    public static function time($time, string $format = 'LLL'): string
    {
        return Carbon::parse($time, config('app.timezone'))->setTimezone(self::timezone())->locale(app()->getLocale())->isoFormat($format);
    }

    private static function timezone(): string
    {
        try {
            $timezone = Preference::get('timezone');
        } catch (Throwable $e) {
            $timezone = null;
        }

        return $timezone ?: config('backend.timezone') ?: config('app.timezone');
    }
}
