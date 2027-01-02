<?php

declare(strict_types=1);

namespace OpenCredits\Credits\Job;

use OpenCredits\Credits\Service\Transact;
use XF\Job\AbstractJob;

/**
 * A resumable admin Tools run. The job only carries the state between requests
 * and saves the counts when it finishes; the work is a module's time-limited
 * step. Queued manual and unique, so closing the page leaves it waiting and
 * each tool has one unfinished run.
 */
abstract class ToolRun extends AbstractJob
{
    /** Unique job key, also the simple cache key for the last finished run. */
    public const KEY = '';

    protected $defaultData = ['state' => []];

    public function run($maxRunTime)
    {
        // Saved after every batch: a killed or failed request would otherwise
        // lose the counts of the batches it had already committed.
        $result = $this->step($this->data['state'], (float)$maxRunTime, function (array $state): void {
            $this->data['state'] = $state;
            $this->saveIncrementalData();
        });
        $this->data['state'] = $result['state'];
        if (!$result['done']) {
            return $this->resume();
        }

        $this->app->simpleCache()->setValue('OpenCredits/Credits', static::KEY, $this->finish($result['state']));

        return $this->complete();
    }

    /**
     * One time-limited step of the module, calling $onBatch after each batch.
     *
     * @param array<string, mixed> $state
     * @return array{done: bool, state: array<string, mixed>}
     */
    abstract protected function step(array $state, float $maxRunTime, callable $onBatch): array;

    /**
     * The counts the tool's result page shows.
     *
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    abstract protected function finish(array $state): array;

    public function canCancel()
    {
        return true;
    }

    public function canTriggerByChoice()
    {
        return false;
    }

    protected function transact(): Transact
    {
        /** @var Transact $svc */
        $svc = $this->app->service('OpenCredits\Credits:Transact');

        return $svc;
    }
}
