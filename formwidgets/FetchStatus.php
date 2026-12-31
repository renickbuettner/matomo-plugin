<?php namespace Renick\Matomo\FormWidgets;

use Backend\Classes\FormWidgetBase;
use Cache;
use Flash;
use ForbiddenException;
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

    /** For each of the four periods, because somebody waits: all of them stay below a minute. The nightly run is more patient. */
    private const SECONDS = 12;

    protected $defaultAlias = 'matomofetch';

    public function render()
    {
        // The button is no part of what it replaces, so it keeps the focus
        return '<div id="' . e($this->getId('status')) . '">' . $this->makePartial('status', $this->status()) . '</div>'
            . $this->makePartial('button', ['isComplete' => MatomoClient::fromSettings()->isComplete()]);
    }

    public function onFetchPageNumbers()
    {
        $user = UserResolver::backendUser();
        if (!$user || !$user->hasAccess(self::PERMISSION)) {
            throw new ForbiddenException();
        }

        try {
            if (!Cache::add('renick_matomo_fetch_pause', 1, self::PAUSE_SECONDS)) {
                throw MatomoException::because('pause');
            }
            PageNumbers::failures((new PageNumbers())->refresh(MatomoClient::fromSettings(), self::SECONDS))
                ? Flash::warning(trans('renick.matomo::lang.fetch.incomplete'))
                : Flash::success(trans('renick.matomo::lang.fetch.done'));
        } catch (MatomoException $exception) {
            Flash::error($exception->getMessage());
        }

        return ['#' . $this->getId('status') => $this->makePartial('status', $this->status())];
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
