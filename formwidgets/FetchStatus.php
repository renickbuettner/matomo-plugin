<?php namespace Renick\Matomo\FormWidgets;

use Backend\Classes\FormWidgetBase;
use Cache;
use Flash;
use ForbiddenException;
use Renick\Matomo\Classes\Compat\Format;
use Renick\Matomo\Classes\Compat\UserResolver;
use Renick\Matomo\Classes\MatomoClient;
use Renick\Matomo\Classes\MatomoException;
use Renick\Matomo\Classes\Pages\PageNumbers;
use Renick\Matomo\Models\PageFetch;

/**
 * Tells how old the page numbers are and fetches them on demand.
 */
class FetchStatus extends FormWidgetBase
{
    public const PERMISSION = 'renick.matomo.permissions.manage_settings';

    /** Between two clicks, whoever clicks. */
    private const PAUSE_SECONDS = 60;

    /** For each request, because somebody waits. The nightly run is more patient. */
    private const SECONDS = 12;

    private const PAUSE = 'renick_matomo_fetch_pause';

    protected $defaultAlias = 'matomofetch';

    public function render()
    {
        // The button and the dialog are no part of what gets replaced, so the button keeps the focus
        return '<div id="' . e($this->getId('status')) . '">' . $this->makePartial('status', $this->status()) . '</div>'
            . $this->makePartial('button', ['isComplete' => MatomoClient::fromSettings()->isComplete()]);
    }

    public function onStartFetch()
    {
        $this->checkPermission();

        try {
            if (!Cache::add(self::PAUSE, 1, self::PAUSE_SECONDS)) {
                throw MatomoException::because('pause');
            }
            $run = (new PageNumbers())->start(MatomoClient::fromSettings());
        } catch (MatomoException $exception) {
            Flash::error($exception->getMessage());

            return ['matomoFetch' => ['next' => null]];
        }

        return ['matomoFetch' => $run + ['done' => 0, 'label' => $this->stepLabel($run['next'])]];
    }

    public function onFetchStep()
    {
        $this->checkPermission();

        try {
            $result = (new PageNumbers())->step(MatomoClient::fromSettings(), (string) post('run'), self::SECONDS);
        } catch (MatomoException $exception) {
            Flash::error($exception->getMessage());

            return ['matomoFetch' => ['next' => null]] + $this->refreshedStatus();
        }

        $answer = ['matomoFetch' => [
            'done' => $result['done'], 'total' => $result['total'], 'next' => $result['next'],
            'label' => $result['next'] === null ? null : $this->stepLabel($result['next']),
        ]];
        if ($result['next'] !== null) {
            return $answer;
        }

        PageNumbers::failures($result['report'])
            ? Flash::warning(trans('renick.matomo::lang.fetch.incomplete'))
            : Flash::success(trans('renick.matomo::lang.fetch.done'));

        return $answer + $this->refreshedStatus();
    }

    public function onCancelFetch()
    {
        $this->checkPermission();

        if ((new PageNumbers())->cancel((string) post('run'))) {
            // Who stopped may start again at once
            Cache::forget(self::PAUSE);
            Flash::info(trans('renick.matomo::lang.fetch.cancelled'));
        }

        return $this->refreshedStatus();
    }

    protected function loadAssets()
    {
        // From the root of the website: a relative path is guessed from where the class file lies, wrong for a linked plugin
        $this->addCss('/plugins/renick/matomo/formwidgets/fetchstatus/assets/css/fetch.css');
        $this->addJs('/plugins/renick/matomo/formwidgets/fetchstatus/assets/js/fetch.js');
    }

    private function checkPermission(): void
    {
        $user = UserResolver::backendUser();
        if (!$user || !$user->hasAccess(self::PERMISSION)) {
            throw new ForbiddenException();
        }
    }

    private function refreshedStatus(): array
    {
        return ['#' . $this->getId('status') => $this->makePartial('status', $this->status())];
    }

    private function stepLabel(string $step): string
    {
        if ($step === 'store') {
            return trans('renick.matomo::lang.fetch.saving');
        }
        if (preg_match('/^\d{4}-\d{2}$/', $step)) {
            return trans('renick.matomo::lang.fetch.month', ['month' => Format::month($step)]);
        }

        return trans('renick.matomo::lang.visits.' . $step);
    }

    private function status(): array
    {
        $client = MatomoClient::fromSettings();

        return [
            'source' => $client->source(),
            'periods' => array_keys(PageNumbers::ranges()),
            'fetches' => PageFetch::all()->keyBy('period'),
        ];
    }
}
