<?php namespace Renick\Matomo\Classes\Pages;

use Backend\Widgets\ListStructure;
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
                    self::load(self::rendered($list, $records), (string) $column->address);
                }
            }
        });

        Event::listen('backend.list.overrideHeaderValue', static function ($list, $column, &$value) {
            if ($column->type === self::TYPE) {
                $value = '<span title="' . e(self::period()) . '">' . $value . '</span>';
            }
        });
    }

    /** Text of one cell, escaped. */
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

        $texts = [
            PageVisits::NO_DATA => 'none',
            PageVisits::NO_ADDRESS => 'no_address_short',
            PageVisits::NOT_FETCHED => 'not_fetched_short',
            PageVisits::NOT_SET_UP => 'not_set_up_short',
        ];

        $text = e(trans('renick.matomo::lang.visits.' . $texts[$visits->state()]));

        // Two words that stand in many rows stay in one line, the other texts are longer and may wrap. No markup: lists can be exported
        return $visits->fetch() === null ? $text : str_replace(' ', "\u{00A0}", $text);
    }

    /** What the numbers below are about. It is the title of the head, so that the column stays narrow. */
    private static function period(): string
    {
        $visits = (new PageNumbers())->find([[]])[0];
        $fetch = $visits->fetch();
        $text = trans('renick.matomo::lang.visits.last30');

        return $fetch === null ? $text : $text . ', ' . trans('renick.matomo::lang.visits.' . ($visits->isStale() ? 'stale_since' : 'fetched_on'), [
            'time' => Format::time($fetch->fetched_at, 'L LT'),
        ]);
    }

    /** A tree hands over its first level, the open branches below are shown too. */
    private static function rendered($list, iterable $records): array
    {
        $isTree = $list instanceof ListStructure && $list->useStructure && $list->showTree;
        $all = [];
        foreach ($records as $record) {
            $all[] = $record;
            if ($isTree && $list->isTreeNodeExpanded($record)) {
                $all = array_merge($all, self::rendered($list, $record->getChildren()));
            }
        }

        return $all;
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
