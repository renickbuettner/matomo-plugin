<?php namespace Renick\Matomo\Classes\Compat;

class Html
{
    /** Returns the url only for http(s) and paths, so Matomo data can't inject javascript: links. */
    public static function safeUrl($url): string
    {
        // Browsers ignore control characters, so "java<tab>script:" would be a script
        $url = preg_replace('/[\x00-\x20\x7F]+/', '', (string) $url);

        return preg_match('#^(https?:/)?/#i', $url) ? $url : '';
    }
}
