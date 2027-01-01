<?php
/**
 * @var \Renick\Matomo\Classes\Pages\PageVisits $visits
 * @var array $bars see MonthBars::of()
 */
use Renick\Matomo\Classes\Compat\Format;
use Renick\Matomo\Classes\Pages\PageNumbers;
use Renick\Matomo\Classes\Pages\PageVisits;
use Renick\Matomo\Classes\Visits;

$text = static fn (string $key, array $replace = []) => e(trans('renick.matomo::lang.visits.' . $key, $replace));
// In two parts, so a narrow label breaks behind the comma
$label = static fn (string $what, string $period) => '<span>' . $text($what) . ',</span> <span>' . $text($period) . '</span>';
$number = static fn (?int $value) => $value === null ? $text('none') : e(Format::number($value));
$state = $visits->state();
$isKnown = $state === PageVisits::KNOWN;
// Without a page with visitors in the last 30 days, a first run stores the older periods only
$hasFigures = $isKnown || (in_array($state, [PageVisits::NO_DATA, PageVisits::NOT_FETCHED], true) && $visits->hasOlderNumbers());
$fetch = $visits->fetch();
$months = $visits->fetch(PageNumbers::MONTHS);
$change = $visits->change();
$before = $visits->views(PageNumbers::BEFORE_30);
// With so few views one visitor more or less is no news, so the badge has no colour
$isMinor = $change !== null && (abs($change) < 5 || max($visits->views(), $before) < 10);
$isUnlisted = static fn (array $bar) => $bar['views'] === null;
// Without a bar there is nothing to explain
$isRunning = static fn (array $bar) => $bar['isRunning'] && $bar['views'] > 0;
// Not "up to yesterday" as in the figures above: Matomo already counts today in this month
$note = static fn (array $bar) => $text('month_running', [
    'month' => $bar['month'], 'day' => Format::time($months->fetched_at, trans('renick.matomo::lang.day_and_month')),
]);
$days = static fn (string $name, $fetch) => ucfirst($text($name)) . ': ' . $text('fetched', [
    'from' => Format::day($fetch->date_from), 'to' => Format::day($fetch->date_to), 'time' => Format::time($fetch->fetched_at),
]);
?>
<div class="matomo-visits">
<div class="matomo-visits-card">
<?php if ($hasFigures): ?>
    <dl class="matomo-visits-figures">
        <div>
            <dt><?= $label('views', 'last30') ?></dt>
            <?php if (!$isKnown): ?>
                <dd><?= $text('none') ?></dd>
                <dd class="is-note"><?= $text($fetch ? 'no_data_lately' : 'not_fetched_short') ?></dd>
            <?php else: ?>
                <dd class="is-main">
                    <?= $number($visits->views()) ?>
                    <?php if ($change !== null): ?>
                        <?php $direction = $change === 0 ? 'same' : ($change > 0 ? 'more' : 'less') ?>
                        <span class="matomo-visits-change<?= $isMinor ? '' : ' is-' . $direction ?>">
                            <?php if ($change !== 0): ?>
                                <svg width="10" height="10" viewBox="0 0 10 10" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="<?= $change > 0 ? 'M5 9V1M2 4l3-3 3 3' : 'M5 1v8M2 6l3 3 3-3' ?>"/></svg>
                            <?php endif ?>
                            <?= $change > 1000
                                ? $text('change_far_more', ['percent' => Format::number(1000)])
                                : $text('change_' . $direction, ['percent' => Format::number(abs($change))]) ?>
                        </span>
                    <?php endif ?>
                </dd>
                <dd class="is-note">
                    <?= $change === null
                        ? $text('change_unknown')
                        : $text($change === 0 ? 'change_as_before' : 'change_than_before', ['before' => Format::number($before)]) ?>
                </dd>
            <?php endif ?>
        </div>
        <?php if ($isKnown): ?>
            <div>
                <dt><?= $label('visits', 'last30') ?></dt>
                <dd><?= $number($visits->visits()) ?></dd>
            </div>
        <?php endif ?>
        <div>
            <dt><?= $label('views', 'last12m') ?></dt>
            <dd><?= $visits->fetch(PageNumbers::LAST_YEAR) ? $number($visits->views(PageNumbers::LAST_YEAR)) : $text('not_fetched_short') ?></dd>
        </div>
    </dl>
    <?php if ($bars): ?>
        <figure class="matomo-visits-graph">
            <figcaption>
                <?= $text('per_month') ?>
                <span class="matomo-visits-key">
                    <?php if (array_filter($bars, $isUnlisted)): ?>
                        <span class="is-unlisted"><?= $text('none') ?></span>
                    <?php endif ?>
                    <?php foreach (array_filter($bars, $isRunning) as $bar): ?>
                        <span class="is-running"><?= $note($bar) ?></span>
                    <?php endforeach ?>
                </span>
            </figcaption>
            <ol class="matomo-visits-bars">
                <?php foreach ($bars as $bar): ?>
                    <li tabindex="0" aria-label="<?= e($bar['name']) ?>: <?= $number($bar['views']) ?><?= $isRunning($bar) ? '. ' . $note($bar) : '' ?>" style="--height: <?= $bar['height'] ?>%" class="<?= implode(' ', array_keys(array_filter([
                        'is-unlisted' => $isUnlisted($bar), 'is-zero' => $bar['views'] === 0,
                        'is-running' => $isRunning($bar), 'is-lifted' => $bar['isLifted'],
                    ]))) ?>">
                        <span class="matomo-visits-plot">
                            <span class="matomo-visits-bar"></span>
                            <?php if ($bar['hasLabel']): ?><span class="matomo-visits-number" aria-hidden="true"><?= $number($bar['views']) ?></span><?php endif ?>
                            <span class="matomo-visits-name"><?= e($bar['name']) ?>: <strong><?= $number($bar['views']) ?></strong></span>
                        </span>
                        <span class="matomo-visits-month" aria-hidden="true">
                            <b class="is-short"><?= e($bar['short']) ?></b><b class="is-letter"><?= e($bar['letter']) ?></b>
                            <small><?= e($bar['year']) ?></small>
                        </span>
                    </li>
                <?php endforeach ?>
            </ol>
        </figure>
    <?php endif ?>
<?php else: ?>
    <p>
        <?= $text($state) ?>
        <?php if ($state === PageVisits::NOT_SET_UP && Visits::settingsLink() !== ''): ?>
            <a href="<?= e(Visits::settingsLink()) ?>"><?= $text('open_settings') ?></a>
        <?php endif ?>
    </p>
<?php endif ?>
<?php if (($fetch || $hasFigures) && $state !== PageVisits::NO_ADDRESS): ?>
    <div class="matomo-visits-about">
        <?php if ($fetch): ?>
            <p>
                <?= $days('last30', $fetch) ?>
                <?php if ($visits->isStale()): ?><strong><?= $text('stale') ?></strong><?php endif ?>
                <a href="<?= e($visits->reportLink()) ?>" target="_blank" rel="noopener noreferrer"><?= $text($visits->hasOwnReport() ? 'report' : 'report_all') ?></a>
            </p>
        <?php endif ?>
        <?php // After a failure the numbers of a period stay, and then they are older than the others ?>
        <?php foreach ($hasFigures ? ['last12m' => $visits->fetch(PageNumbers::LAST_YEAR), 'per_month' => $bars ? $months : null] : [] as $name => $other): ?>
            <?php if ($other && (!$fetch || $other->date_to !== $fetch->date_to)): ?>
                <p><?= $days($name, $other) ?></p>
            <?php endif ?>
        <?php endforeach ?>
    </div>
<?php endif ?>
</div>
</div>
