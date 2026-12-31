<?php namespace Renick\Matomo\Classes\Pages;

use Event;
use SystemException;
use System\Classes\SiteManager;

/**
 * Address of the public page of a record, from the "address" of a field or a column. It is one of these:
 *
 * - "Acme\Shop\Classes\Links::product": a static method that gets the record
 * - "publicUrl": a method of the model without parameters, or an attribute
 * - "news/{slug}": a pattern with attributes
 *
 * Without "address" the event renick.matomo.recordAddress is asked. The result is a full address, a path from the root of the
 * domain ("/de/news/a") or a path below the site of the record ("news/a"). Methods and the event may also return a list, for
 * example with former addresses. Empty means: the record has no page.
 */
final class RecordAddress
{
    public const EVENT = 'renick.matomo.recordAddress';

    /** @return PageAddress[] */
    public static function of($record, ?string $address): array
    {
        // A new record has no page yet, whatever its default values say
        if (!$record || !$record->exists) {
            return [];
        }

        $address = trim((string) $address);
        $values = $address === '' ? Event::dispatch(self::EVENT, [$record], true) : self::evaluate($record, $address);

        $addresses = [];
        foreach ((array) $values as $value) {
            $value = trim((string) $value);
            $addresses[] = $value === '' ? null : PageAddress::parse(self::complete($value, $record));
        }

        return array_values(array_filter($addresses));
    }

    /** @return mixed */
    private static function evaluate($record, string $address)
    {
        if (strpos($address, '::') !== false) {
            if (!is_callable($address)) {
                throw new SystemException("Renick.Matomo: the method $address does not exist");
            }

            return $address($record);
        }

        if (strpbrk($address, '/{') !== false) {
            return self::fill($record, $address);
        }

        return self::hasMethod($record, $address) ? $record->{$address}() : $record->{$address};
    }

    /** Models of October also have methods from behaviors and addDynamicMethod(). */
    private static function hasMethod($record, string $name): bool
    {
        return method_exists($record, 'methodExists') ? $record->methodExists($name) : method_exists($record, $name);
    }

    /** Empty as soon as one attribute is empty. */
    private static function fill($record, string $pattern): string
    {
        $isComplete = true;
        $result = preg_replace_callback('/\{([^{}]+)\}/', static function (array $match) use ($record, &$isComplete) {
            $value = trim((string) $record->{$match[1]});
            $isComplete = $isComplete && $value !== '';

            return $value;
        }, $pattern);

        return $isComplete ? $result : '';
    }

    /**
     * Full address of a page, see above.
     *
     * @param mixed $record null: the address belongs to the current site
     */
    public static function complete(string $value, $record = null): string
    {
        if (preg_match('#^([a-z][a-z0-9+.-]*:)?//#i', $value)) {
            return $value;
        }

        $base = self::siteAddress($record);
        if ($value[0] !== '/') {
            return rtrim($base, '/') . '/' . $value;
        }

        return preg_replace('#^([a-z][a-z0-9+.-]*://[^/]*).*$#i', '$1', $base) . $value;
    }

    /** The site of the record, if it has one, and not the one that is open in the backend. */
    private static function siteAddress($record): string
    {
        if (!class_exists(SiteManager::class)) {
            return (string) config('app.url');
        }

        $sites = SiteManager::instance();
        $site = $record && $record->site_id ? $sites->getSiteFromId($record->site_id) : null;
        // In the backend the site that is open there. Older versions only know that one
        $site = $site ?: (method_exists($sites, 'getSiteFromContext') ? $sites->getSiteFromContext() : $sites->getEditSite());
        $site = $site ?: $sites->getPrimarySite();

        return (string) ($site->base_url ?? config('app.url'));
    }
}
