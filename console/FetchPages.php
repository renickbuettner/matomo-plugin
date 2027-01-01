<?php namespace Renick\Matomo\Console;

use Illuminate\Console\Command;
use Renick\Matomo\Classes\MatomoClient;
use Renick\Matomo\Classes\MatomoException;
use Renick\Matomo\Classes\Pages\PageNumbers;

class FetchPages extends Command
{
    /** Matomo adds up the days of a period if it has no finished report. */
    private const SECONDS = 180;

    protected $signature = 'renick:matomo:fetch-pages';

    protected $description = 'Fetch how often each page was visited, for the fields and columns in the backend';

    public function handle(): int
    {
        try {
            $report = (new PageNumbers())->refresh(MatomoClient::fromSettings(), self::SECONDS);
        } catch (MatomoException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        foreach ($report as $period => $result) {
            $label = trans('renick.matomo::lang.visits.' . $period);

            if ($result instanceof MatomoException) {
                $this->warn($label . ': ' . $result->getMessage());
                continue;
            }
            $this->info($label . ': ' . trans('renick.matomo::lang.fetch.stored', ['pages' => $result]));
        }

        return PageNumbers::failures($report) ? self::FAILURE : self::SUCCESS;
    }
}
