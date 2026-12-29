<?php
/** @var \Renick\Matomo\Classes\Pages\PageVisits $visits */
use Renick\Matomo\Classes\Compat\Format;
use Renick\Matomo\Classes\Pages\PageNumbers;
use Renick\Matomo\Classes\Pages\PageVisits;
use Renick\Matomo\Classes\Visits;

$text = static fn (string $key, array $replace = []) => e(trans('renick.matomo::lang.visits.' . $key, $replace));
$number = static fn (?int $value) => $value === null ? $text('none') : e(Format::number($value));
$fetch = $visits->fetch();
$year = $visits->fetch(PageNumbers::LAST_YEAR);
$isYearFromAnotherRun = $year && $fetch && $year->date_to !== $fetch->date_to;
$change = $visits->change();
?>
<div class="matomo-visits">
<?php if ($visits->state() === PageVisits::KNOWN): ?>
    <dl style="display: flex; flex-wrap: wrap; gap: .75rem 2rem; margin: 0 0 .5rem">
        <?php foreach (['views', 'visits'] as $what): ?>
            <div>
                <dt style="font-weight: normal"><?= $text($what) ?>, <?= $text('last30') ?></dt>
                <dd style="margin: 0; font-size: 1.5rem; line-height: 1.3"><?= $number($visits->{$what}()) ?></dd>
            </div>
        <?php endforeach ?>
        <div>
            <dt style="font-weight: normal"><?= $text('views') ?>, <?= $text('last12m') ?></dt>
            <dd style="margin: 0; font-size: 1.5rem; line-height: 1.3"><?= $year ? $number($visits->views(PageNumbers::LAST_YEAR)) : $text('not_fetched_short') ?></dd>
        </div>
    </dl>
    <p style="margin: 0 0 .25rem">
        <?php if ($change === null): ?>
            <?= $text('change_unknown') ?>
        <?php else: ?>
            <?= $text($change === 0 ? 'change_none' : ($change > 0 ? 'change_more' : 'change_less'), [
                'percent' => Format::number(abs($change)),
                'before' => Format::number($visits->views(PageNumbers::BEFORE_30)),
            ]) ?>
        <?php endif ?>
    </p>
<?php else: ?>
    <p style="margin: 0 0 .25rem">
        <?= $text($visits->state()) ?>
        <?php if ($visits->state() === PageVisits::NOT_SET_UP && Visits::settingsLink() !== ''): ?>
            <a href="<?= e(Visits::settingsLink()) ?>"><?= $text('open_settings') ?></a>
        <?php endif ?>
    </p>
<?php endif ?>
<?php if ($isYearFromAnotherRun && $visits->state() === PageVisits::KNOWN): ?>
    <p class="form-text" style="margin: 0">
        <?= $text('last12m') ?>:
        <?= $text('fetched', ['from' => Format::day($year->date_from), 'to' => Format::day($year->date_to), 'time' => Format::time($year->fetched_at)]) ?>
    </p>
<?php endif ?>
<?php if ($fetch && $visits->state() !== PageVisits::NO_ADDRESS): ?>
    <p class="form-text" style="margin: 0">
        <?= $text('fetched', ['from' => Format::day($fetch->date_from), 'to' => Format::day($fetch->date_to), 'time' => Format::time($fetch->fetched_at)]) ?>
        <?php if ($visits->isStale()): ?><strong><?= $text('stale') ?></strong><?php endif ?>
        <a href="<?= e($visits->reportLink()) ?>" target="_blank" rel="noopener noreferrer"><?= $text($visits->hasOwnReport() ? 'report' : 'report_all') ?></a>
    </p>
<?php endif ?>
</div>
