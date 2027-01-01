<?php namespace Renick\Matomo\Tests\Unit;

use Cache;
use Http;
use Illuminate\Http\Client\Request;
use Log;
use Renick\Matomo\Classes\MatomoClient;
use Renick\Matomo\Classes\MatomoException;

class ClientTest extends MatomoTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function client(string $url = 'https://matomo.example.invalid', string $token = 'dummy-token', int $site = 7): MatomoClient
    {
        return new MatomoClient($url, $token, $site);
    }

    private function reasonOf(callable $call): string
    {
        try {
            $call();
        } catch (MatomoException $exception) {
            $this->assertStringNotContainsString('dummy-token', $exception->getMessage());
            $this->assertStringNotContainsString('secret detail', $exception->getMessage());

            return $exception->reason();
        }

        return 'none';
    }

    public function testTokenIsOnlySentInTheBody(): void
    {
        Http::fake(['*' => Http::response([])]);
        $client = $this->client();
        $client->post($client->address('Actions.getPageUrls', ['period' => 'day']));

        Http::assertSent(static fn (Request $request) => $request->method() === 'POST'
            && !str_contains($request->url(), 'dummy-token') && $request->body() === 'token_auth=dummy-token');
        $this->assertStringNotContainsString('dummy-token', $client->pagesReportLink('2026-01-01', '2026-01-30'));
    }

    public function testRequestsHaveTimeoutsAndFollowNoRedirect(): void
    {
        $options = [];
        Http::fake(static function (Request $request, array $given) use (&$options) {
            $options = $given;

            return Http::response([]);
        });
        $client = $this->client();
        $client->post($client->address('A.b', []), 25);

        $this->assertSame(MatomoClient::CONNECT_SECONDS, $options['connect_timeout']);
        $this->assertSame(25, $options['timeout']);
        $this->assertFalse($options['allow_redirects']);
    }

    /** @dataProvider provideFailures */
    #[\PHPUnit\Framework\Attributes\DataProvider('provideFailures')]
    public function testFailuresNeverRepeatTheAnswer($body, int $status, string $reason): void
    {
        Http::fake(['*' => Http::response($body, $status)]);
        $client = $this->client();

        $this->assertSame($reason, $this->reasonOf(static fn () => $client->post($client->address('A.b', []))));
    }

    public static function provideFailures(): array
    {
        return [
            'error with status 200' => [['result' => 'error', 'message' => 'secret detail'], 200, 'refused'],
            'server error' => ['secret detail', 500, 'status'],
            'redirect' => ['', 302, 'status'],
            'login page' => ['<html>secret detail</html>', 200, 'unreadable'],
        ];
    }

    public function testIncompleteSettingsSendNothing(): void
    {
        Http::fake();
        foreach ([$this->client(''), $this->client('https://matomo.example.invalid', ' '), $this->client('https://matomo.example.invalid', 'x', 0)] as $client) {
            $this->assertFalse($client->isComplete());
            $this->assertSame('not_set_up', $this->reasonOf(static fn () => $client->post($client->address('A.b', []))));
        }
        Http::assertNothingSent();
    }

    public function testAnswersAreKeptForEachAddressSiteAndToken(): void
    {
        Http::fake(['*' => Http::response([])]);
        foreach ([$this->client(), $this->client('https://other.example.invalid'), $this->client('https://matomo.example.invalid', 'other'), $this->client('https://matomo.example.invalid', 'dummy-token', 8)] as $client) {
            $client->remember($client->address('A.b', ['period' => 'day']), 60);
            $client->remember($client->address('A.b', ['period' => 'day']), 60);
        }
        Http::assertSentCount(4);

        $client = $this->client();
        $client->remember($client->address('A.b', ['period' => 'week']), 60);
        $client->remember($client->address('A.b', ['period' => 'day']), 60, true);
        Http::assertSentCount(6);
    }

    public function testNobodyWaitsTwiceForAMissingMatomo(): void
    {
        $count = 0;
        Http::fake(static function () use (&$count) {
            $count++;
            throw new \Illuminate\Http\Client\ConnectionException('secret detail');
        });
        $client = $this->client();

        foreach (['A.b', 'A.b', 'C.d'] as $method) {
            $this->assertSame('no_answer', $this->reasonOf(static fn () => $client->remember($client->address($method, []), 60)));
        }
        $this->assertSame(1, $count);
    }

    public function testARefusedReportDoesNotBlockTheOthers(): void
    {
        Http::fake(['*method=A.b*' => Http::response(['result' => 'error']), '*' => Http::response([['label' => 'x']])]);
        $client = $this->client();

        $this->assertSame('refused', $this->reasonOf(static fn () => $client->remember($client->address('A.b', []), 60)));
        $this->assertSame('refused', $this->reasonOf(static fn () => $client->remember($client->address('A.b', []), 60)));
        $this->assertSame([['label' => 'x']], $client->remember($client->address('C.d', []), 60));
        Http::assertSentCount(2);
    }

    public function testTheLogNamesTheReportButNoSecret(): void
    {
        $lines = [];
        Log::listen(static function ($event) use (&$lines) {
            $lines[] = $event->message . json_encode($event->context);
        });
        Http::fake(['*' => Http::response(['result' => 'error', 'message' => 'secret detail dummy-token'])]);
        $client = $this->client();
        $this->reasonOf(static fn () => $client->post($client->address('A.b', [])));

        $this->assertCount(1, $lines);
        $this->assertStringContainsString('A.b', $lines[0]);
        $this->assertStringNotContainsString('dummy-token', $lines[0]);
        $this->assertStringNotContainsString('secret detail', $lines[0]);
        $this->assertStringNotContainsString('example.invalid', $lines[0]);
    }
}
