<?php namespace Renick\Matomo\Classes;

use Cache;
use Http;
use Log;
use Renick\Matomo\Models\Settings;
use Throwable;

/**
 * Asks the reporting API of Matomo. The only place that sends the token.
 */
class MatomoClient
{
    public const CONNECT_SECONDS = 3;

    /** For requests somebody is waiting for. */
    public const SECONDS = 10;

    /** After a failure nobody waits for the same thing again for that long. */
    private const FAILED_SECONDS = 60;

    private string $url;
    private string $token;
    private int $siteId;

    public function __construct(string $url, #[\SensitiveParameter] string $token, int $siteId)
    {
        $this->url = rtrim(trim($url), '/') . '/';
        $this->token = trim($token);
        $this->siteId = $siteId;
    }

    public static function fromSettings(): self
    {
        $settings = Settings::instance();

        return new self((string) $settings->remote_url, (string) $settings->auth_token, (int) $settings->matomo_site_id);
    }

    public function isComplete(): bool
    {
        return preg_match('#^https?://[^/]#i', $this->url) === 1 && $this->token !== '' && $this->siteId > 0;
    }

    /** Same value as long as the numbers come from the same website in the same Matomo. */
    public function source(): string
    {
        return sha1($this->url . '|' . $this->siteId);
    }

    /** @param array<string, string|int> $parameters */
    public function address(string $method, array $parameters): string
    {
        return $this->url . '?' . http_build_query(
            ['module' => 'API', 'method' => $method, 'idSite' => $this->siteId] + $parameters + ['format' => 'JSON']
        );
    }

    /**
     * Page of the Matomo backend with the report about all pages, and over it the one about a single page: where its visitors came
     * from and where they went.
     */
    public function pagesReportLink(string $from, string $to, ?string $page = null): string
    {
        $query = "idSite={$this->siteId}&period=range&date=$from,$to";
        $link = $this->url . 'index.php?module=CoreHome&action=index&' . $query
            . '#?' . $query . '&category=General_Actions&subcategory=General_Pages';

        // Matomo encodes this value twice and writes "$" for the second "%"
        return $page === null ? $link : $link . '&popover=' . str_replace('%', '$', rawurlencode('RowAction:Transitions:url:' . $page));
    }

    /**
     * Answer from the cache, or a new one. Failures are remembered too, so a page full of widgets does not wait once for each of them.
     *
     * @throws MatomoException
     */
    public function remember(string $address, int $lifetime, bool $refresh = false): array
    {
        $key = $this->cacheKey($address);
        $answer = $refresh ? null : Cache::get($key);
        if (is_array($answer)) {
            return $answer;
        }

        $failure = Cache::get($this->cacheKey('unreachable')) ?? Cache::get($key . '_failed');
        if (is_array($failure)) {
            throw MatomoException::because(...$failure);
        }

        $started = microtime(true);
        try {
            $answer = $this->post($address);
        } catch (MatomoException $exception) {
            // Nobody there concerns every report, a slow answer only this one
            $isUnreachable = $exception->reason() === 'no_answer' && microtime(true) - $started < self::CONNECT_SECONDS + 1;
            Cache::put(
                $isUnreachable ? $this->cacheKey('unreachable') : $key . '_failed',
                [$exception->reason(), $exception->replace()],
                self::FAILED_SECONDS
            );
            throw $exception;
        }

        Cache::put($key, $answer, $lifetime);

        return $answer;
    }

    /** @throws MatomoException */
    public function post(string $address, int $seconds = self::SECONDS): array
    {
        if (!$this->isComplete()) {
            throw MatomoException::because('not_set_up');
        }

        try {
            return $this->send($address, $seconds);
        } catch (MatomoException $exception) {
            parse_str((string) parse_url($address, PHP_URL_QUERY), $query);
            Log::warning('[Renick.Matomo] ' . ($query['method'] ?? '') . ': ' . $exception->getMessage());
            throw $exception;
        }
    }

    private function send(string $address, int $seconds): array
    {
        try {
            $response = Http::asForm()
                ->connectTimeout(self::CONNECT_SECONDS)
                ->timeout($seconds)
                // Otherwise the token could follow to another server
                ->withoutRedirecting()
                // In the body, because addresses end up in the logs of the server
                ->post($address, ['token_auth' => $this->token]);
        } catch (Throwable $exception) {
            throw MatomoException::because('no_answer');
        }

        $answer = $response->json();

        // An error usually has the status 200 too: {"result": "error", "message": "..."}
        if (is_array($answer) && ($answer['result'] ?? null) === 'error') {
            throw MatomoException::because('refused');
        }
        if ($response->status() !== 200) {
            throw MatomoException::because('status', ['status' => $response->status()]);
        }
        if (!is_array($answer)) {
            throw MatomoException::because('unreadable');
        }

        return $answer;
    }

    /** The token is part of it, so a corrected one works at once. */
    private function cacheKey(string $name): string
    {
        return 'renick_matomo_' . hash('sha256', $this->url . '|' . $this->siteId . '|' . $this->token . '|' . $name);
    }
}
