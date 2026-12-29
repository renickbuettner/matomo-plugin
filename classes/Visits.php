<?php namespace Renick\Matomo\Classes;

use Backend;
use Renick\Matomo\Classes\Compat\UserResolver;
use Renick\Matomo\Classes\Pages\PageAddress;
use Renick\Matomo\Classes\Pages\PageNumbers;
use Renick\Matomo\Classes\Pages\PageVisits;
use Renick\Matomo\Classes\Pages\RecordAddress;
use Renick\Matomo\FormWidgets\FetchStatus;
use View;

/**
 * Visit numbers of a page, for other plugins and own backend screens. Reads the database only, never asks Matomo.
 */
final class Visits
{
    /** One of them is enough to see numbers. */
    public const PERMISSIONS = ['renick.matomo.permissions.page_numbers', 'renick.matomo.permissions.report_widgets'];

    public static function areAllowed(): bool
    {
        $user = UserResolver::backendUser();

        return $user !== null && $user->hasAccess(self::PERMISSIONS, false);
    }

    /** Empty for users who may not change them. */
    public static function settingsLink(): string
    {
        $user = UserResolver::backendUser();

        return $user !== null && $user->hasAccess(FetchStatus::PERMISSION)
            ? Backend::url('system/settings/update/renick/matomo/settings')
            : '';
    }

    /** @param string $url full address, or a path on the own domain */
    public static function forAddress(string $url): PageVisits
    {
        return (new PageNumbers())->find([array_filter([PageAddress::parse($url)])])[0];
    }

    /** @param string|null $address see RecordAddress */
    public static function forRecord($record, ?string $address = null): PageVisits
    {
        return (new PageNumbers())->find([RecordAddress::of($record, $address)])[0];
    }

    /** HTML for a backend screen. Empty for users without permission. */
    public static function render(PageVisits $visits): string
    {
        return self::areAllowed() ? View::make('renick.matomo::visits', ['visits' => $visits])->render() : '';
    }
}
