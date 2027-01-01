<?php namespace Renick\Matomo\Tests\Unit;

use Model;

/** A record with a public page, without a table. */
class ArticleModel extends Model
{
    public $table = 'renick_matomo_test_articles';

    protected $guarded = [];

    public static function stored(array $attributes = []): self
    {
        $article = new self($attributes + ['slug' => 'first']);
        $article->exists = true;

        return $article;
    }

    public function publicPath()
    {
        return '/news/' . $this->slug;
    }

    public static function allPaths(self $article): array
    {
        return ["/news/{$article->slug}", '/old/first', ''];
    }
}
