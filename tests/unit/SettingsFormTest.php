<?php namespace Renick\Matomo\Tests\Unit;

use Backend\Classes\Controller;
use Backend\Widgets\Form;
use Cache;
use Http;
use Renick\Matomo\Classes\Pages\PageNumbers;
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
        $saved = function (string $address, array $post = []) {
            // The form writes what was posted into the model
            SettingsHelper::persist(['remote_url' => 'https://matomo.example.invalid/', 'matomo_site_id' => 7, 'auth_token' => 'dummy-token']);

            return $this->savedToken($post + ['auth_token' => '', 'remote_url' => $address]);
        };
        foreach (['https://matomo.example.invalid', 'https://MATOMO.example.invalid/stats/', ''] as $address) {
            $this->assertSame('dummy-token', $saved($address), $address);
        }
        foreach (['https://other.example.invalid/', 'http://matomo.example.invalid/', 'https://matomo.example.invalid:8443/', 'https://matomo.example.invalid@other.example.invalid/'] as $address) {
            try {
                $saved($address);
                $this->fail($address);
            } catch (\ValidationException $exception) {
                $this->assertStringContainsString('another server', $exception->getMessage());
            }
            $this->assertSame('typed-again', $saved($address, ['auth_token' => 'typed-again']));
            $this->assertSame('', $saved($address, ['auth_token_remove' => '1']));
        }

        // Nor in two steps
        SettingsHelper::persist(['remote_url' => '', 'matomo_site_id' => 7, 'auth_token' => 'dummy-token']);
        $this->expectException(\ValidationException::class);
        $this->savedToken(['auth_token' => '', 'remote_url' => 'https://other.example.invalid/']);
    }

    public function testFetchNowNeedsThePermission(): void
    {
        Http::fake();
        $this->login(['renick.matomo.permissions.report_widgets']);

        try {
            $this->form()->getFormWidget('_page_numbers')->onFetchPageNumbers();
            $this->fail('no exception');
        } catch (\Throwable $exception) {
            $this->assertStringContainsString('Forbidden', get_class($exception));
        }
        Http::assertNothingSent();
    }

    public function testFetchNowIsLimited(): void
    {
        $pages = [['label' => 'a', 'nb_hits' => 5, 'nb_visits' => 4, 'url' => 'https://site.example.invalid/a']];
        $month = array_key_last(array_flip(PageNumbers::monthsBetween(...array_map(static fn ($day) => $day->toDateString(), PageNumbers::ranges()['months']))));
        Http::fake(['*' => Http::sequence()->push($pages)->push($pages)->push($pages)->push([$month => $pages])]);
        $this->login(['renick.matomo.permissions.manage_settings']);
        $widget = $this->form()->getFormWidget('_page_numbers');

        $html = implode('', $widget->onFetchPageNumbers());
        $this->assertSame(4, PageNumber::count());
        $this->assertStringContainsString('last 12 months', $html);
        $this->assertStringContainsString('single months', $html);

        $widget->onFetchPageNumbers();
        Http::assertSentCount(4);
    }
}
