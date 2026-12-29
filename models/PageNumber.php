<?php namespace Renick\Matomo\Models;

use Model;

/**
 * Views and visits of one page in one period. Written only by PageNumbers, through the query builder.
 *
 * @property string $period
 * @property string $host
 * @property string $path
 * @property int $views
 * @property int $visits
 */
class PageNumber extends Model
{
    public $table = 'renick_matomo_page_numbers';

    public $timestamps = false;

    protected $guarded = ['*'];

    protected $casts = ['views' => 'integer', 'visits' => 'integer'];
}
