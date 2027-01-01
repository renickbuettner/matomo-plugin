<?php namespace Renick\Matomo\Classes\Compat;

use Lang;
use Log;
use Renick\Matomo\Classes\MatomoException;
use Throwable;

/**
 * Backend lang keys for the widget title field were removed in newer October versions.
 */
trait WidgetTitle
{
    protected function titleProperty(string $defaultLabelKey): array
    {
        return [
            'title' => $this->langOr('backend::lang.dashboard.widget_title_label', 'renick.matomo::lang.report_widgets.title_label'),
            'default' => $defaultLabelKey,
            'type' => 'string',
            'validationPattern' => '^.+$',
            'validationMessage' => $this->langOr('backend::lang.dashboard.widget_title_error', 'renick.matomo::lang.report_widgets.title_error'),
        ];
    }

    /** Shows a generic message. The client already wrote its own failures to the log; other texts could contain what Matomo answered. */
    protected function reportLoadError(Throwable $e): void
    {
        if (!$e instanceof MatomoException) {
            Log::warning('[Renick.Matomo] ' . get_class($e) . ' in ' . basename($e->getFile()) . ':' . $e->getLine());
        }
        $this->vars['error'] = $e instanceof MatomoException && $e->reason() === 'not_set_up'
            ? trans('renick.matomo::lang.visits.not_set_up')
            : trans('renick.matomo::lang.report_widgets.load_error');
    }

    private function langOr(string $key, string $fallback): string
    {
        return Lang::has($key) ? $key : $fallback;
    }
}
