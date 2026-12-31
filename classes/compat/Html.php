<?php namespace Renick\Matomo\Classes\Compat;

class Html
{
    /** Returns the url only for http(s) and paths, so Matomo data can't inject javascript: links. */
    public static function safeUrl($url): string
    {
        // Browsers ignore control characters, so "java<tab>script:" would be a script
        $url = trim(preg_replace('/[\x00-\x1F\x7F]+/', '', (string) $url));
        // A space inside belongs to the address: "/a b" is another page than "/ab"
        $url = str_replace(' ', '%20', $url);

        return preg_match('#^(https?:/)?/#i', $url) ? $url : '';
    }
}
