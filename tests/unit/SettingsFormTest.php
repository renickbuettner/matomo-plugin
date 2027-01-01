<?php namespace Renick\Matomo\Tests\Unit;

use Backend\Classes\Controller;
use Backend\Widgets\Form;
use Cache;
use Http;
use Renick\Matomo\Classes\Pages\PageNumbers;
use Renick\Matomo\Models\PageFetch;
use Renick\Matomo\Models\PageNumber;
use Renick\Matomo\Models\Settings;

class SettingsFormTest extends MatomoTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        SettingsHelper::persist(['remote_url' => 'https://matomo.example.invalid/', 'matomo_site_id' => 7, 'auth_token' => 'dummy-token']);
    }

    private function form(): Form
    {
        $config = \Symfony\Component\Yaml\Yaml::parseFile(__DIR__ . '/../../models/settings/fields.yaml');
        $form = new Form(new Controller(), (object) ($config + ['model' => Settings::instance(), 'arrayName' => 'Settings']));
        $form->bindToController();

        return $form;
    }

    private function savedToken(array $post)
    {
        $this->postData(['Settings' => $post]);

        return $this->form()->getSaveData()['auth_token'] ?? null;
    }

    public function testTheTokenNeverReachesTheBrowser(): void
    {
        $html = $this->form()->render();

        $this->assertStringNotContainsString('dummy-token', $html);
        $this->assertStringContainsString('name="Settings[auth_token]"', $html);
        $this->assertStringContainsString('name="Settings[auth_token_remove]"', $html);
        $this->assertStringContainsString('type="password"', $html);
        $this->assertStringContainsString('A token is stored', $html);
    }

    public function testAnEmptyInputKeepsTheToken(): void
    {
        $this->assertSame('dummy-token', $this->savedToken(['auth_token' => '']));
        $this->assertSame('dummy-token', $this->savedToken(['auth_token' => ['x']]));
        $this->assertSame('new-token', $this->savedToken(['auth_token' => ' new-token ']));
        $this->assertSame('', $this->savedToken(['auth_token' => '', 'auth_token_remove' => '1']));
    }

    /** Otherwise whoever may change the address could send the token to a server of his own. */
    public function testTheTokenStaysWithItsServer(): void
    {
        foreach (['https://matomo.example.invalid', 'https://MATOMO.example.invalid/stats/', ''] as $address) {
            [$error, , $token] = $this->save(['auth_token' => '', 'remote_url' => $address]);
            $this->assertSame([null, 'dummy-token'], [$error, $token], $address);
        }
        foreach (['https://other.example.invalid/', 'http://matomo.example.invalid/', 'https://matomo.example.invalid:8443/', 'https://matomo.example.invalid@other.example.invalid/'] as $address) {
            [$error, , $token] = $this->save(['auth_token' => '', 'remote_url' => $address]);
            $this->assertStringContainsString('another server', (string) $error, $address);
            $this->assertSame('dummy-token', $token);
        }
    }

    /** The save button of the settings page. October asks a widget for its value only if the request has the field. */
    private function save(array $post): array
    {
        SettingsHelper::persist(['remote_url' => 'https://matomo.example.invalid/', 'matomo_site_id' => 7, 'auth_token' => 'dummy-token']);
        $this->postData(['Settings' => $post]);
        $user = new \Backend\Models\User();
        $user->forceFill(['login' => 'tester', 'email' => 'tester@example.invalid', 'is_activated' => true, 'is_superuser' => true]);
        \BackendAuth::setUser($user);

        $error = null;
        try {
            (new \System\Controllers\Settings())->update_onSave('renick', 'matomo', 'settings');
        } catch (\ValidationException $exception) {
            $error = $exception->getMessage();
        }
        Settings::clearInternalCache();
        $stored = Settings::instance();

        return [$error, (string) $stored->remote_url, (string) $stored->auth_token];
    }

    public function testSavingWithoutTheTokenFieldDoesNotMoveTheToken(): void
    {
        $old = 'https://matomo.example.invalid/';
        $new = 'https://other.example.invalid/';

        foreach ([[], ['auth_token' => null], ['auth_token' => '']] as $token) {
            [$error, $address, $stored] = $this->save($token + ['remote_url' => $new, 'matomo_site_id' => 7]);
            $this->assertStringContainsString('another server', (string) $error, json_encode($token));
            $this->assertSame([$old, 'dummy-token'], [$address, $stored]);
        }

        $this->assertSame([null, $new, ''], $this->save(['remote_url' => $new, 'auth_token_remove' => '1']));
        $this->assertSame([null, $new, 'typed'], $this->save(['remote_url' => $new, 'auth_token' => 'typed']));
        $this->assertSame([null, $old, 'dummy-token'], $this->save(['remote_url' => $old, 'matomo_site_id' => 8]));
    }

    public function testFetchNowNeedsThePermission(): void
    {
        Http::fake();
        $this->login(['renick.matomo.permissions.report_widgets']);
        $widget = $this->form()->getFormWidget('_page_numbers');

        foreach (['onStartFetch', 'onFetchStep', 'onCancelFetch'] as $handler) {
            try {
                $widget->$handler();
                $this->fail("no exception: $handler");
            } catch (\Throwable $exception) {
                $this->assertStringContainsString('Forbidden', get_class($exception), $handler);
            }
        }
        Http::assertNothingSent();
    }

    public function testFetchNowRunsInSteps(): void
    {
        $widget = $this->startableWidget();

        $answer = $widget->onStartFetch()['matomoFetch'];
        $this->assertSame([16, 'last30', 'last 30 days'], [$answer['total'], $answer['next'], $answer['label']]);
        Http::assertNothingSent();

        $run = $answer['id'];
        for ($done = 1; $answer['next'] !== null; $done++) {
            $this->postData(['run' => $run]);
            $result = $widget->onFetchStep();
            $answer = $result['matomoFetch'];
            $this->assertSame($done, $answer['done']);
        }

        $this->assertSame(16, $done - 1);
        Http::assertSentCount(15);
        $this->assertSame(4, PageNumber::count());
        $this->assertStringContainsString('single months', implode('', array_filter($result, 'is_string')));
        $this->assertFalse(\Cache::has('renick_matomo_fetching_pages'), 'the next run may start');
        $this->assertDirectoryDoesNotExist(storage_path('temp/renick-matomo-fetch'));

        // Not again at once
        $this->assertSame(['next' => null], $widget->onStartFetch()['matomoFetch']);
    }

    public function testACancelledFetchKeepsTheRangesAndNoMonths(): void
    {
        $widget = $this->startableWidget();
        $run = $widget->onStartFetch()['matomoFetch']['id'];
        $this->postData(['run' => $run]);
        for ($step = 0; $step < 5; $step++) {
            $widget->onFetchStep();
        }

        $this->postData(['run' => 'another']);
        $widget->onCancelFetch();
        $this->assertTrue(\Cache::has('renick_matomo_fetching_pages'), 'only its own run');

        $this->postData(['run' => $run]);
        $widget->onCancelFetch();

        $this->assertSame(['before30', 'last12m', 'last30'], PageNumber::orderBy('period')->pluck('period')->all());
        $this->assertDirectoryDoesNotExist(storage_path('temp/renick-matomo-fetch'));
        Http::assertSentCount(5);
        // Who stopped may start again
        $this->assertNotNull($widget->onStartFetch()['matomoFetch']['next']);

        // A step of the old run does nothing
        $this->assertSame(['next' => null], $widget->onFetchStep()['matomoFetch']);
        Http::assertSentCount(5);
    }

    public function testFetchNowEndsIfMatomoDoesNotAnswer(): void
    {
        $widget = $this->startableWidget(static function () {
            throw new \Illuminate\Http\Client\ConnectionException('gone');
        });
        $this->postData(['run' => $widget->onStartFetch()['matomoFetch']['id']]);

        $this->assertNull($widget->onFetchStep()['matomoFetch']['next']);
        $this->assertFalse(\Cache::has('renick_matomo_fetching_pages'));
    }

    /** Several web servers share the cache but not always the disk. */
    public function testAMissingFileOfAMonthKeepsAllMonths(): void
    {
        $widget = $this->startableWidget();
        $this->postData(['run' => $widget->onStartFetch()['matomoFetch']['id']]);
        do {
            $answer = $widget->onFetchStep()['matomoFetch'];
        } while ($answer['next'] !== 'store');
        \File::deleteDirectory(storage_path('temp/renick-matomo-fetch'));

        $this->assertNull($widget->onFetchStep()['matomoFetch']['next']);
        $this->assertSame(0, PageNumber::where('period', 'like', '20%')->count());
        $this->assertSame('not_stored', PageFetch::where('period', 'months')->first()->error);
    }

    /**
     * During the first range, and during the last month.
     *
     * @testWith [1]
     *           [15]
     */
    public function testAStepThatLostItsLockStoresNothing(int $step): void
    {
        $count = 0;
        $pages = [['label' => 'a', 'nb_hits' => 5, 'nb_visits' => 4, 'url' => 'https://site.example.invalid/a']];
        $month = PageNumbers::ranges()['months'][1]->format('Y-m');
        $widget = $this->startableWidget(static function ($request) use (&$count, $step, $pages, $month) {
            if (++$count === $step) {
                \Cache::put('renick_matomo_fetching_pages', 'another', 60);
            }

            parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
            if ($query['period'] === 'range') {
                return Http::response($pages);
            }
            $asked = substr($query['date'], 0, 7);

            return Http::response([$asked => $asked === $month ? $pages : []]);
        });
        $this->postData(['run' => $widget->onStartFetch()['matomoFetch']['id']]);
        $steps = 0;
        do {
            $answer = $widget->onFetchStep()['matomoFetch'];
        } while ($answer['next'] !== null && ++$steps < 20);

        $this->assertSame($step, $count, 'nothing is asked afterwards');
        $this->assertSame($step === 1 ? 0 : 3, PageNumber::count());
        $this->assertSame('another', \Cache::get('renick_matomo_fetching_pages'));
    }

    private function startableWidget(?\Closure $matomo = null)
    {
        \Cache::flush();
        \File::deleteDirectory(storage_path('temp/renick-matomo-fetch'));
        $pages = [['label' => 'a', 'nb_hits' => 5, 'nb_visits' => 4, 'url' => 'https://site.example.invalid/a']];
        $month = array_key_last(array_flip(PageNumbers::monthsBetween(...array_map(static fn ($day) => $day->toDateString(), PageNumbers::ranges()['months']))));
        Http::fake(['*' => $matomo ?? self::matomo([$pages, $pages, $pages, [$month => $pages]])]);
        $this->login(['renick.matomo.permissions.manage_settings']);

        return $this->form()->getFormWidget('_page_numbers');
    }
}
