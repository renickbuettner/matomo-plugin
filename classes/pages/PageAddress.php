<?php namespace Renick\Matomo\Classes\Pages;

/**
 * Host and path of a page as they are compared: without "www.", upper case, percent encoding and what stands behind the question mark.
 */
final class PageAddress
{
    /** Length of the column in the database. */
    private const HOST_LENGTH = 190;

    public string $host;
    public string $path;

    /** Path as it was written, for links. */
    public string $original;

    private function __construct(string $host, string $path, string $original)
    {
        $this->host = $host;
        $this->path = $path;
        $this->original = $original;
    }

    /** @param string $url full address or path. Null if there is no page behind it */
    public static function parse(string $url): ?self
    {
        $url = preg_replace('/[?#].*$/s', '', trim($url));
        if ($url === '') {
            return null;
        }

        $host = '';
        $path = $url;
        if (preg_match('#^(?:[a-z][a-z0-9+.-]*:)?//([^/]*)(.*)$#is', $url, $parts)) {
            [, $host, $path] = $parts;
            if ($host === '') {
                return null;
            }
        }

        $host = preg_replace('/^www\.|:(80|443)$/', '', mb_strtolower(self::clean($host)));

        return new self(
            mb_substr($host, 0, self::HOST_LENGTH),
            '/' . trim(mb_strtolower(self::clean(rawurldecode($path))), '/'),
            '/' . ltrim(self::clean($path), '/')
        );
    }

    /** Of fixed length, because paths may be too long for an index. */
    public function pathHash(): string
    {
        return sha1($this->path);
    }

    /** Visitors decide what stands in an address. A database refuses broken characters and with them all other numbers. */
    private static function clean(string $text): string
    {
        return preg_replace('/[\x00-\x1F\x7F]/', '', mb_scrub($text, 'UTF-8'));
    }
}
