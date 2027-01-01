<?php namespace Renick\Matomo\Classes;

use MatomoTracker;

/**
 * Same request as doTrackPageView(), in two steps. Building the address sets the visitor cookies, which only works before the
 * response is sent. Sending it can wait until the visitor has the page.
 */
class PageViewTracker extends MatomoTracker
{
    public function prepare(string $pageTitle): string
    {
        // what doTrackPageView() does itself, with a method that is private there
        $this->setPageviewId(substr(md5(uniqid((string) mt_rand(), true)), 0, 6));

        return $this->getUrlTrackPageView($pageTitle);
    }

    public function deliver(string $address): void
    {
        $this->sendRequest($address);
    }

    // The library follows redirects, and the token would go wherever one leads

    protected function prepareCurlOptions(string $url, string $method, $data, bool $forcePostUrlEncoded): array
    {
        return [CURLOPT_FOLLOWLOCATION => false] + parent::prepareCurlOptions($url, $method, $data, $forcePostUrlEncoded);
    }

    protected function prepareStreamOptions(string $method, $data, bool $forcePostUrlEncoded): array
    {
        $options = parent::prepareStreamOptions($method, $data, $forcePostUrlEncoded);
        $options['http']['follow_location'] = 0;

        return $options;
    }
}
