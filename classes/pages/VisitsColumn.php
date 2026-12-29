<?php namespace Renick\Matomo\Classes\Pages;

use Event;
use Renick\Matomo\Classes\Compat\Format;
use Renick\Matomo\Classes\Visits;
use WeakMap;

/**
 * List column with the page views of each record. All numbers of a list come with one query.
 */
final class VisitsColumn
{
    public const TYPE = 'matomovisits';

    /** @var WeakMap|null record => numbers by the address of the column */
    private static ?WeakMap $loaded = null;

    public static function subscribe(): void
    {
        Event::listen('backend.list.extendColumns', static function ($list) {
            foreach ($list->getColumns() as $name => $column) {
                if ($column->type !== self::TYPE) {
                    continue;
                }
                if (!Visits::areAllowed()) {
                    $list->removeColumn($name);
                    continue;
                }
                // There is no such column in the database, and the address of a record is only known in PHP
                $column->sortable(false)->searchable(false);
            }
        });

        Event::listen('backend.list.extendRecords', static function ($list, $records) {
            foreach ($list->getVisibleColumns() as $column) {
                if ($column->type === self::TYPE) {
                    self::load($records, (string) $column->address);
                }
            }
        });

        Event::listen('backend.list.overrideHeaderValue', static function ($list, $column, &$value) {
            if ($column->type === self::TYPE) {
                $value .= ' <small>' . self::period() . '</small>';
            }
        });
    }

    /** HTML of one cell. */
    public static function cell($value, $column, $record): string
    {
        if (!Visits::areAllowed()) {
            return '';
        }

        $address = (string) $column->address;
        if (!isset(self::map()[$record][$address])) {
            self::load([$record], $address);
        }

        $visits = self::map()[$record][$address];
        if ($visits->views() !== null) {
            return e(Format::number($visits->views()));
        }

        // "No data" only if Matomo was asked about this page. What concerns all of them stands in the head
        $texts = [PageVisits::NO_DATA => 'none', PageVisits::KNOWN => 'none', PageVisits::NO_ADDRESS => 'no_address_short'];
        $text = $texts[$visits->state()] ?? null;

        return $text === null ? '' : e(trans('renick.matomo::lang.visits.' . $text));
    }

    /** What the numbers below are about, as HTML for the head of the column. Two lines, because a head never wraps by itself. */
    private static function period(): string
    {
        $text = static fn (string $key, array $replace = []) => e(trans('renick.matomo::lang.visits.' . $key, $replace));
        $visits = (new PageNumbers())->find([[]])[0];
        $fetch = $visits->fetch();

        if ($visits->state() === PageVisits::NOT_SET_UP) {
            return $text('last30') . '<br>' . $text('not_set_up_short');
        }
        if ($fetch === null) {
            return $text('last30') . '<br>' . $text('not_fetched_short');
        }

        return $text('last30') . '<br>'
            . $text($visits->isStale() ? 'stale_since' : 'fetched_on', ['time' => Format::time($fetch->fetched_at, 'L LT')]);
    }

    private static function load(iterable $records, string $address): void
    {
        $keys = $addresses = [];
        foreach ($records as $record) {
            $keys[] = $record;
            $addresses[] = RecordAddress::of($record, $address);
        }

        foreach ((new PageNumbers())->find($addresses) as $index => $visits) {
            $known = self::map()[$keys[$index]] ?? [];
            self::map()[$keys[$index]] = [$address => $visits] + $known;
        }
    }

    private static function map(): WeakMap
    {
        return self::$loaded = self::$loaded ?? new WeakMap();
    }
}
