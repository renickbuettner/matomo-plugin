<?php namespace Renick\Matomo;

use App;
use Illuminate\Contracts\Http\Kernel;
use Renick\Matomo\Classes\Dashboard\MatomoDataSource;
use Renick\Matomo\Classes\MatomoClient;
use Renick\Matomo\Classes\MatomoMiddleware;
use Renick\Matomo\Classes\Pages\VisitsColumn;
use Renick\Matomo\Console\FetchPages;
use Renick\Matomo\ContentFields\RecordVisitsField;
use Renick\Matomo\FormWidgets\FetchStatus;
use Renick\Matomo\FormWidgets\RecordVisits;
use Renick\Matomo\FormWidgets\TokenInput;
use Renick\Matomo\Models\Settings;
use Renick\Matomo\ReportWidgets\BrowserOverview;
use Renick\Matomo\ReportWidgets\CampaignOverview;
use Renick\Matomo\ReportWidgets\MostVisitedPages;
use Renick\Matomo\ReportWidgets\TrafficOverview;
use System\Classes\PluginBase;
use System\Classes\SettingsManager;

class Plugin extends PluginBase
{
    public function register(): void
    {
        $this->registerConsoleCommand('renick.matomo.fetch_pages', FetchPages::class);
    }

    public function registerSchedule($schedule): void
    {
        $schedule->command('renick:matomo:fetch-pages')->dailyAt('04:50')
            ->when(static fn () => MatomoClient::fromSettings()->isComplete())
            // It can take minutes, and other tasks should not wait for it
            ->runInBackground();
    }

    public function boot(): void
    {
        // As the last ones, so they also see fields and columns that other plugins add
        $this->app->booted(static function () {
            RecordVisits::subscribe();
            VisitsColumn::subscribe();
        });

        // ToDo: cache the settings within memory (at least support for this ;-))
        $settings = Settings::instance();

        if (App::runningInConsole()
            || App::runningUnitTests()
            || App::runningInBackend()
            || !$settings->valid
            || !$settings->use_middleware) {
            return;
        }

        // web group has the session started, so logged-in admins can be skipped; global middleware runs before it
        $router = $this->app['router'];
        if (method_exists($router, 'pushMiddlewareToGroup') && isset($router->getMiddlewareGroups()['web'])) {
            $router->pushMiddlewareToGroup('web', MatomoMiddleware::class);
            return;
        }

        $this->app[Kernel::class]->pushMiddleware(MatomoMiddleware::class);
    }

    public function registerSettings(): array
    {
        return [
            'settings' => [
                'label' => 'renick.matomo::lang.backend.settings.label',
                'description' => 'renick.matomo::lang.backend.settings.description',
                'category' => SettingsManager::CATEGORY_CMS,
                'icon' => 'icon-area-chart',
                'order' => 500,
                'keywords' => 'matomo piwik analytics',
                'class' => Settings::class,
                'permissions' => ['renick.matomo.permissions.manage_settings'],
            ]
        ];
    }

    public function registerPermissions()
    {
        return [
            'renick.matomo.permissions.report_widgets' => [
                'tab'   => 'renick.matomo::lang.permissions.tab',
                'label' => 'renick.matomo::lang.permissions.report_widgets.label',
                'roles' => ['developer'],
            ],
            'renick.matomo.permissions.page_numbers' => [
                'tab'   => 'renick.matomo::lang.permissions.tab',
                'label' => 'renick.matomo::lang.permissions.page_numbers.label',
                'comment' => 'renick.matomo::lang.permissions.page_numbers.comment',
                'roles' => ['developer', 'publisher'],
            ],
            'renick.matomo.permissions.manage_settings' => [
                'tab'   => 'renick.matomo::lang.permissions.tab',
                'label' => 'renick.matomo::lang.permissions.manage_settings.label',
                'roles' => ['developer'],
            ],
        ];
    }

    public function registerComponents()
    {
        return [
            'Renick\Matomo\Components\MatomoJs' => 'matomojs',
            'Renick\Matomo\Components\MTagJs' => 'mtagjs',
        ];
    }

    public function registerFormWidgets()
    {
        return [
            RecordVisits::class => RecordVisits::TYPE,
            TokenInput::class => 'matomotoken',
            FetchStatus::class => 'matomofetch',
        ];
    }

    public function registerListColumnTypes()
    {
        return [
            VisitsColumn::TYPE => [VisitsColumn::class, 'cell'],
        ];
    }

    /** For Tailor, which never writes this field. */
    public function registerContentFields()
    {
        return [
            RecordVisitsField::class => RecordVisits::TYPE,
        ];
    }

    /** Asked for by the dashboard of October 4.4, older versions do not know it. */
    public function registerDashboards()
    {
        // Widgets somebody placed stay on their dashboard, so the source has to be known without a configuration too
        return [
            'dataSources' => [
                MatomoDataSource::class => [
                    'label' => 'renick.matomo::lang.dashboard.source',
                    'permissions' => ['renick.matomo.permissions.report_widgets'],
                ],
            ],
            // The ready-made dashboard would only show errors before that
            'dashboards' => Settings::instance()->report_widgets_enabled
                ? ['matomo' => '$/renick/matomo/dashboards/matomo.yaml']
                : [],
        ];
    }

    public function registerReportWidgets()
    {
        // Also without a configuration: October 4 logs an error for every placed widget that is not registered
        return [
            TrafficOverview::class => [
                'label'       => 'renick.matomo::lang.report_widgets.traffic.label',
                'context'     => 'dashboard',
                'permissions' => ['renick.matomo.permissions.report_widgets']
            ],
            BrowserOverview::class => [
                'label'       => 'renick.matomo::lang.report_widgets.browser.label',
                'context'     => 'dashboard',
                'permissions' => ['renick.matomo.permissions.report_widgets']
            ],
            CampaignOverview::class => [
                'label'       => 'renick.matomo::lang.report_widgets.campaign.label',
                'context'     => 'dashboard',
                'permissions' => ['renick.matomo.permissions.report_widgets']
            ],
            MostVisitedPages::class => [
                'label'       => 'renick.matomo::lang.report_widgets.pages.label',
                'context'     => 'dashboard',
                'permissions' => ['renick.matomo.permissions.report_widgets']
            ],
        ];
    }
}
