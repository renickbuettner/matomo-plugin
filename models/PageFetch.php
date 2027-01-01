<?php namespace Renick\Matomo\Models;

use Model;

/**
 * State of the page numbers of one period. Written only by PageNumbers.
 *
 * @property string $period
 * @property string $source which Matomo and website, see MatomoClient::source()
 * @property string $date_from first day, as Y-m-d
 * @property string $date_to last day
 * @property int $pages
 * @property \Carbon\Carbon|null $fetched_at last time it worked
 * @property \Carbon\Carbon $tried_at last time somebody tried
 * @property string|null $error why the last time failed: a key below lang.error, and the status if there is one
 */
class PageFetch extends Model
{
    public $table = 'renick_matomo_page_fetches';

    public $timestamps = false;

    protected $fillable = ['period', 'source', 'date_from', 'date_to', 'pages', 'fetched_at', 'tried_at', 'error'];

    protected $dates = ['fetched_at', 'tried_at'];

    public function errorText(): string
    {
        [$reason, $status] = explode(':', $this->error . ':');

        return trans('renick.matomo::lang.error.' . $reason, ['status' => $status]);
    }
}
