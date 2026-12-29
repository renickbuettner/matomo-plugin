<?php namespace Renick\Matomo\Classes\Pages;

use System\Classes\SiteManager;

/**
 * Hosts of this October installation, as PageAddress writes them.
 */
final class OwnHosts
{
    /** @return array<string, true> */
    public static function all(): array
    {
        $addresses = [(string) config('app.url')];
        // October 3.0 knows no sites
        if (class_exists(SiteManager::class)) {
            $addresses = [];
            foreach (SiteManager::instance()->listSites() as $site) {
                $addresses[] = (string) $site->base_url;
            }
        }

        $hosts = [];
        foreach ($addresses as $address) {
            $host = PageAddress::parse($address)->host ?? '';
            if ($host !== '') {
                $hosts[$host] = true;
            }
        }

        return $hosts;
    }
}
