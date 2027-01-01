<?php namespace Renick\Matomo\Tests\Unit;

use Backend\Classes\Controller;
use Backend\Widgets\Form;
use Backend\Widgets\Lists;
use Cache;
use Carbon\Carbon;
use Event;
use Http;
use Renick\Matomo\Classes\MatomoClient;
use Renick\Matomo\Classes\Pages\PageNumbers;
use Renick\Matomo\Classes\Pages\RecordAddress;
use Renick\Matomo\Classes\Pages\VisitsColumn;
use Renick\Matomo\Classes\Visits;

class RecordVisitsTest extends MatomoTestCase
{
    private const PAGE_NUMBERS = 'renick.matomo.permissions.page_numbers';

    public function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        \Url::forceRootUrl('https://site.example.invalid');
        SettingsHelper::persist(['remote_url' => 'https://matomo.example.invalid/', 'matomo_site_id' => 7, 'auth_token' => 'dummy-token']);
        Http::fake(['*' => self::matomo([
            [['label' => 'a', 'nb_hits' => 1234, 'nb_visits' => 900, 'url' => 'https://site.example.invalid/news/first']],
            [['label' => 'a', 'nb_hits' => 617, 'nb_visits' => 500, 'url' => 'https://site.example.invalid/news/first']],
            [['label' => 'a', 'nb_hits' => 7000, 'nb_visits' => 6000, 'url' => 'https://site.example.invalid/news/first']],
            [Carbon::now()->subDay()->format('Y-m') => [['label' => 'a', 'nb_hits' => 1300, 'nb_visits' => 950, 'url' => 'https://site.example.invalid/news/first']]],
        ])]);
        (new PageNumbers())->refresh(MatomoClient::fromSettings(), 5);
        // From here on nothing may ask Matomo
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(fn () => $this->fail('a form or list asked Matomo'));
    }

    private function form($model, array $field = []): Form
    {
        $form = new Form(new Controller(), (object) [
            'model' => $model, 'arrayName' => 'Article',
            'fields' => ['slug' => ['type' => 'text'], 'visits' => $field + ['label' => 'Visits', 'type' => 'matomovisits', 'address' => 'publicPath']],
        ]);
        $form->bindToController();

        return $form;
    }

    private function listWidget(): Lists
    {
        return new Lists(new Controller(), (object) [
            'model' => new ArticleModel(),
            'columns' => ['slug' => ['label' => 'Slug'], 'visits' => ['label' => 'Visits', 'type' => 'matomovisits', 'address' => 'news/{slug}']],
        ]);
    }

    public function testAddressContract(): void
    {
        $article = ArticleModel::stored(['title' => '']);
        $paths = static fn (?string $address) => array_map(static fn ($page) => $page->host . $page->path, RecordAddress::of($article, $address));

        $this->assertSame(['site.example.invalid/news/first'], $paths('publicPath'));
        $this->assertSame(['site.example.invalid/first'], $paths('slug'));
        $this->assertSame(['site.example.invalid/news/first'], $paths('news/{slug}'));
        $this->assertSame(['site.example.invalid/news/first', 'site.example.invalid/old/first'], $paths(ArticleModel::class . '::allPaths'));
        $this->assertSame([], $paths('news/{title}'), 'a missing part means there is no page');
        $this->assertSame([], $paths('title'));
        $this->assertSame([], $paths(null), 'nobody answers the event');
        $this->assertSame([], RecordAddress::of(new ArticleModel(['slug' => 'new']), 'slug'), 'not saved yet');
        $this->assertSame([], RecordAddress::of(null, 'slug'));
    }

    /** The backend may show another site than the one of the record. */
    public function testAShortAddressBelongsToTheSiteOfTheRecord(): void
    {
        if (!class_exists(\System\Models\SiteDefinition::class)) {
            $this->markTestSkipped('October without several sites');
        }
        $site = new \System\Models\SiteDefinition();
        $site->forceFill([
            'name' => 'Second', 'code' => 'second', 'is_enabled' => true, 'locale' => 'de',
            'is_custom_url' => true, 'app_url' => 'https://second.example.invalid', 'is_prefixed' => true, 'route_prefix' => '/de',
        ]);
        $site->forceSave();
        \System\Classes\SiteManager::instance()->resetCache();

        $page = static fn (string $address) => RecordAddress::of(ArticleModel::stored(['site_id' => $site->id]), $address)[0];
        $this->assertSame(['second.example.invalid', '/de/news/first'], [$page('news/{slug}')->host, $page('news/{slug}')->path]);
        $this->assertSame(['second.example.invalid', '/news/first'], [$page('publicPath')->host, $page('publicPath')->path], 'from the root of its domain');
    }

    public function testAddressFromTheEvent(): void
    {
        Event::listen(RecordAddress::EVENT, static fn ($record) => $record instanceof ArticleModel ? 'https://other.example.invalid/x' : null);

        $this->assertSame('other.example.invalid', RecordAddress::of(ArticleModel::stored(), '')[0]->host);
    }

    /** Other plugins extend models that way. */
    public function testMethodsFromOutsideTheClass(): void
    {
        $article = ArticleModel::stored();
        $article->addDynamicMethod('dynamicPath', static fn () => '/dynamic/' . $article->slug);
        $article->extendClassWith(PathBehavior::class);

        $this->assertSame('/dynamic/first', RecordAddress::of($article, 'dynamicPath')[0]->path);
        $this->assertSame('/behavior', RecordAddress::of($article, 'behaviorPath')[0]->path);

        $plain = new class {
            public $exists = true;
            public $site_id = null;

            public function path(): string
            {
                return '/plain';
            }
        };
        $this->assertSame('/plain', RecordAddress::of($plain, 'path')[0]->path, 'not every record is a model of October');
    }

    public function testAWrongMethodIsNamed(): void
    {
        $this->expectExceptionMessage('ArticleModel::missing');
        RecordAddress::of(ArticleModel::stored(), ArticleModel::class . '::missing');
    }

    public function testFieldShowsTheNumbers(): void
    {
        $this->login([self::PAGE_NUMBERS]);
        $html = $this->form(ArticleModel::stored())->renderField('visits');

        foreach (['1,234', '900', '7,000', '100% more', '617', 'Last 30 days: ', 'fetched on', 'rel="noopener noreferrer"', 'Views per month', '<strong>1,300</strong>'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringNotContainsString('dummy-token', $html);
        $this->assertStringContainsString('no public page yet', $this->form(new ArticleModel())->renderField('visits'));
        $this->assertStringContainsString('does not list this page', $this->form(ArticleModel::stored(['slug' => 'rare']))->renderField('visits'));
    }

    public function testEitherPermissionIsEnough(): void
    {
        foreach (Visits::PERMISSIONS as $permission) {
            $this->login([$permission]);
            $this->assertTrue(Visits::areAllowed(), $permission);
        }
        $this->login(['renick.matomo.permissions.manage_settings']);
        $this->assertFalse(Visits::areAllowed());
        $this->forgetAuthenticatedUser();
        $this->assertFalse(Visits::areAllowed());
    }

    public function testWithoutPermissionThereIsNoFieldAndNoHelper(): void
    {
        $this->login([]);

        $this->assertNull($this->form(ArticleModel::stored())->getField('visits'));
        $this->assertSame('', Visits::render(Visits::forRecord(ArticleModel::stored(), 'publicPath')));
    }

    public function testFieldNeverReachesTheModel(): void
    {
        $this->login([self::PAGE_NUMBERS]);
        $this->postData(['Article' => ['slug' => 'changed', 'visits' => 'forged']]);

        $this->assertSame(['slug' => 'changed'], $this->form(ArticleModel::stored())->getSaveData());
    }

    public function testColumn(): void
    {
        $this->login([self::PAGE_NUMBERS]);
        $list = $this->listWidget();
        $column = $list->getColumns()['visits'];
        [$known, $rare] = [ArticleModel::stored(), ArticleModel::stored(['slug' => 'rare'])];

        \Db::enableQueryLog();
        Event::dispatch('backend.list.extendRecords', [$list, new \Illuminate\Support\Collection([$known, $rare])]);
        $before = count(\Db::getQueryLog());
        $this->assertSame('1,234', trim($list->getColumnValue($known, $column)));
        $this->assertSame("no\u{00A0}data", $list->getColumnValue($rare, $column), 'no markup, a list can be exported');
        $this->assertCount($before, \Db::getQueryLog(), 'cells do not ask the database');
        $this->assertLessThanOrEqual(3, $before);
        $this->assertStringContainsString('not like', implode(' ', array_column(\Db::getQueryLog(), 'query')), 'without the months');

        $this->assertFalse((bool) $column->sortable);
        $head = $list->getHeaderValue($column);
        $this->assertSame('Visits', strip_tags($head), 'the column stays narrow');
        $this->assertStringContainsString('title="last 30 days, as of ' . Carbon::now()->format('m/d/Y'), $head);
        $this->assertSame("no\u{00A0}page", VisitsColumn::cell(null, $column, new ArticleModel()));

        SettingsHelper::persist(['remote_url' => 'https://other.example.invalid/', 'matomo_site_id' => 7, 'auth_token' => 'dummy-token']);
        $this->assertSame('not fetched yet', VisitsColumn::cell(null, $column, ArticleModel::stored()));
        $this->assertSame('<span title="last 30 days">Visits</span>', $list->getHeaderValue($column));

        SettingsHelper::persist(['remote_url' => '', 'matomo_site_id' => '', 'auth_token' => '']);
        $this->assertSame('Matomo is not set up', VisitsColumn::cell(null, $column, ArticleModel::stored()));
    }

    /** A tree hands over its first level only, the open branches are shown all the same. */
    public function testATreeLoadsTheRecordsOfOpenBranchesToo(): void
    {
        $node = static fn (string $name, array $children = []) => new class ($name, $children) {
            public function __construct(public string $name, private array $children)
            {
            }

            public function getChildren(): array
            {
                return $this->children;
            }
        };
        $tree = new class () extends \Backend\Widgets\ListStructure {
            public function __construct()
            {
            }

            public function isTreeNodeExpanded($node)
            {
                return $node->name !== 'closed';
            }
        };
        $records = [$node('open', [$node('child', [$node('grandchild')])]), $node('closed', [$node('hidden')])];
        $rendered = new \ReflectionMethod(VisitsColumn::class, 'rendered');
        $rendered->setAccessible(true);
        $names = static fn () => array_column($rendered->invoke(null, $tree, $records), 'name');

        $this->assertSame(['open', 'child', 'grandchild', 'closed'], $names());
        $tree->showTree = false;
        $this->assertSame(['open', 'closed'], $names());
    }

    public function testWithoutPermissionThereIsNoColumn(): void
    {
        $this->login([]);
        $list = $this->listWidget();

        $this->assertArrayNotHasKey('visits', $list->getColumns());
        $this->assertSame('', VisitsColumn::cell(null, new \Backend\Classes\ListColumn('visits', 'Visits'), ArticleModel::stored()));
    }

    public function testOldNumbersSaySo(): void
    {
        $this->login([self::PAGE_NUMBERS]);
        Carbon::setTestNow(Carbon::now()->addDays(4));
        $html = $this->form(ArticleModel::stored())->renderField('visits');
        $list = $this->listWidget();
        $head = $list->getHeaderValue($list->getColumns()['visits']);
        Carbon::setTestNow();

        $this->assertStringContainsString('out of date', $html);
        $this->assertStringContainsString('out of date, as of', $head);
    }

    public function testOnlyWhoMayChangeTheSettingsGetsALinkToThem(): void
    {
        SettingsHelper::persist(['remote_url' => '', 'matomo_site_id' => '', 'auth_token' => '']);
        $html = fn () => $this->form(ArticleModel::stored())->renderField('visits');

        $this->login([self::PAGE_NUMBERS]);
        $this->assertStringContainsString('Matomo is not set up', $html());
        $this->assertStringNotContainsString('<a ', $html());
        $this->login([self::PAGE_NUMBERS, 'renick.matomo.permissions.manage_settings']);
        $this->assertStringContainsString('system/settings/update/renick/matomo/settings', $html());
    }

    public function testTailorFieldNeedsNoColumnInTheDatabase(): void
    {
        if (!class_exists(\Tailor\Classes\FieldManager::class)) {
            $this->markTestSkipped('October without Tailor');
        }

        $field = (new \Tailor\Classes\FieldManager())->makeField('visits', ['type' => 'matomovisits', 'address' => 'slug']);
        $this->assertInstanceOf(\Renick\Matomo\ContentFields\RecordVisitsField::class, $field);

        $table = new \October\Rain\Database\Schema\Blueprint(...(new \ReflectionMethod(\Illuminate\Database\Schema\Blueprint::class, '__construct'))->getParameters()[0]->getName() === 'connection' ? [\Db::connection(), 'x'] : ['x']);
        $field->extendDatabaseTable($table);
        $this->assertSame([], $table->getColumns());
    }
}
