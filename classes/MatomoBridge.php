<?php namespace Renick\Matomo\Classes;

use Renick\Matomo\Classes\Compat\UserResolver;
use Throwable;

class MatomoBridge
{
    /** Tracker 3.x would wait 300 seconds for a connection and 600 for an answer. */
    private const CONNECT_SECONDS = 1;
    private const SECONDS = 2;

    private $tracker;
    private bool $hasToken;
    private bool $afterResponse = false;

    public function __construct(string $url, ?string $token, int $siteId)
    {
        $this->tracker = new PageViewTracker($siteId, $url);
        $this->hasToken = (string) $token !== '';
        $this->hasToken && $this->tracker->setTokenAuth($token);

        $this->tracker->setRequestConnectTimeout(self::CONNECT_SECONDS);
        $this->tracker->setRequestTimeout(self::SECONDS);

        // less payload, less time consumed
        $this->tracker->disableSendImageResponse();

        // tracker 4.x throws on failed requests by default; 3.x returns false (and has no such switch)
        method_exists($this->tracker, 'setExceptionsEnabled') && $this->tracker->setExceptionsEnabled(false);
    }

    /** From now on Matomo is only asked once the visitor has the response. */
    public function sendAfterResponse(): void
    {
        $this->afterResponse = true;
    }

    /**
     * Call Matomo tracking event
     * @param string $pageTitle (optional) page title if existing
     * @return void
     */
    public function useTracking(string $pageTitle = ''): void
    {
        // do we have an authenticated user?
        if ($user = UserResolver::frontendUser()) {
            $userId = $user->email ?? $user->id ?? null;
            $userId && $this->tracker->setUserId($userId);
        }

        // overriding the ip needs a token; x_forwarded_for can be set freely by the client
        // see https://stackoverflow.com/a/3003233
        if ($this->hasToken && ($ip = $this->clientIp())) {
            $this->tracker->setIp($ip);
        }

        if (!$this->afterResponse) {
            $this->tracker->doTrackPageView($pageTitle);

            return;
        }

        $tracker = $this->tracker;
        $address = $tracker->prepare($pageTitle);
        app()->terminating(static function () use ($tracker, $address) {
            try {
                $tracker->deliver($address);
            } catch (Throwable $e) {
                // tracking must never break the request
            }
        });
    }

    protected function clientIp(): string
    {
        $chain = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
        $chain[] = $_SERVER['REMOTE_ADDR'] ?? '';

        foreach ($chain as $ip) {
            $ip = trim($ip);
            if (filter_var($ip, FILTER_VALIDATE_IP)) {
                return $ip;
            }
        }

        return '';
    }
}
