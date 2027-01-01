<?php namespace Renick\Matomo\Classes\Pages;

use Cache;
use File;
use Log;
use Renick\Matomo\Classes\MatomoClient;
use Renick\Matomo\Classes\MatomoException;
use Renick\Matomo\Models\PageFetch;

/**
 * The same fetch as refresh(), one request to Matomo per call, for somebody who watches a progress bar and may stop it.
 * Between the calls the state is in the cache and the months wait in files.
 */
trait FetchesInSteps
{
    /**
     * @return array{id: string, total: int, next: string}
     * @throws MatomoException if nothing can be asked
     */
    public function start(MatomoClient $client): array
    {
        if (!$client->isComplete()) {
            throw MatomoException::because('not_set_up');
        }
        $id = bin2hex(random_bytes(16));
        if (!self::acquire($id, self::STEP_LOCK_SECONDS)) {
            throw MatomoException::because('busy');
        }
        // Left over by a run nobody finished. Only who holds the lock is here
        File::deleteDirectory(self::folder());

        $ranges = array_map(static fn (array $range) => [$range[0]->toDateString(), $range[1]->toDateString()], self::ranges());
        [$from, $to] = $ranges[self::MONTHS];
        $queue = array_merge(array_diff(array_keys($ranges), [self::MONTHS]), self::monthsBetween($from, $to), [self::STEP_STORE]);
        $this->remember($id, ['source' => $client->source(), 'ranges' => $ranges, 'queue' => $queue, 'total' => count($queue), 'report' => [], 'months' => []]);

        return ['id' => $id, 'total' => count($queue), 'next' => $queue[0]];
    }

    /**
     * @param int $seconds patience for the request
     * @return array{done: int, total: int, next: ?string, report: array<string, int|MatomoException>} no next step: finished
     * @throws MatomoException if the run is gone or belongs to other settings
     */
    public function step(MatomoClient $client, string $id, int $seconds): array
    {
        $state = $this->stateOf($id);
        if ($state === null || $state['source'] !== $client->source()) {
            $this->cancel($id);

            throw MatomoException::because('stopped');
        }
        if (!self::renew($id, self::LOCK_SECONDS)) {
            throw MatomoException::because('stopped');
        }

        $step = array_shift($state['queue']);
        $isEnd = false;
        if (isset($state['ranges'][$step])) {
            $start = microtime(true);
            $result = $this->refreshPeriod($client, $step, $state['ranges'][$step], $seconds, $id);
            $state['report'][$step] = $result instanceof MatomoException ? [$result->reason(), $result->replace()] : $result;
            $isEnd = self::endsTheRun($result, microtime(true) - $start);
        } else {
            try {
                if ($step === self::STEP_STORE) {
                    $state['report'][self::MONTHS] = $this->storeMonths($client, $state['ranges'][self::MONTHS], $state['months'], $id);
                } elseif ($this->keepMonth($client, $step, $state['ranges'][self::MONTHS][1], $seconds, $id)) {
                    $state['months'][] = $step;
                }
            } catch (MatomoException $exception) {
                $this->noteFailure(self::MONTHS, $exception);
                $state['report'][self::MONTHS] = [$exception->reason(), $exception->replace()];
                $isEnd = true;
            }
        }

        $done = $state['total'] - count($state['queue']);
        $next = $isEnd ? null : ($state['queue'][0] ?? null);
        if ($next === null) {
            $this->cancel($id);
        } else {
            $this->remember($id, $state);
            self::renew($id, self::STEP_LOCK_SECONDS);
        }

        $report = array_map(static fn ($result) => is_int($result) ? $result : MatomoException::because(...$result), $state['report']);

        return ['done' => $done, 'total' => $state['total'], 'next' => $next, 'report' => $report];
    }

    /** Ends a run. What is stored already stays, the months only change at the very end. */
    public function cancel(string $id): bool
    {
        if (!self::release($id)) {
            return false;
        }
        // Only its own files: the next run may have started already
        File::deleteDirectory(self::folder($id));
        @rmdir(self::folder());
        Cache::forget(self::stateKey($id));

        return true;
    }

    private function stateOf(string $id): ?array
    {
        return Cache::get(self::LOCK) === $id ? Cache::get(self::stateKey($id)) : null;
    }

    private function remember(string $id, array $state): void
    {
        Cache::put(self::stateKey($id), $state, self::STEP_LOCK_SECONDS);
    }

    /**
     * @return bool false: Matomo has no entry for this month
     * @throws MatomoException
     */
    private function keepMonth(MatomoClient $client, string $month, string $to, int $seconds, string $id): bool
    {
        $months = $this->askMonth($client, $month, $to, $seconds);
        foreach ($months as $sums) {
            File::makeDirectory(self::folder($id), 0755, true, true);
            $this->keep($sums, fopen(self::folder($id) . "/$month", 'w+') ?: null);
        }

        return $months !== [];
    }

    /**
     * @param array{string, string} $range
     * @param string[] $kept months that have a file
     * @return int number of pages
     * @throws MatomoException
     */
    private function storeMonths(MatomoClient $client, array $range, array $kept, string $id): int
    {
        [$from, $to] = $range;
        $files = [];
        // Pages, not rows: most of them are listed in several months
        $seen = [];
        foreach ($kept as $month) {
            // Several web servers share the cache but not always the disk. Without one month the others must not replace all twelve
            if (!is_file(self::folder($id) . "/$month")) {
                Log::error('[Renick.Matomo] The temporary file of ' . $month . ' is gone');

                throw MatomoException::because('not_stored');
            }
            $files[$month] = fopen(self::folder($id) . "/$month", 'r');
        }
        foreach (self::kept($files) as $pages) {
            $seen += array_fill_keys(array_keys($pages), true);
        }

        return $this->storeIfAny($client, self::MONTHS, self::kept($files), count($seen), $from, $to, $id);
    }

    private static function stateKey(string $id): string
    {
        return "renick_matomo_fetch_run_$id";
    }

    /** One for each run, so nothing of an earlier one counts */
    private static function folder(string $id = ''): string
    {
        return storage_path('temp/renick-matomo-fetch' . ($id === '' ? '' : "/$id"));
    }
}
