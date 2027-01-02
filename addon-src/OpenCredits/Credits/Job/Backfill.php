<?php

declare(strict_types=1);

namespace OpenCredits\Credits\Job;

/** Resumable historical backfill; the state comes from BackfillRunner::start(). */
class Backfill extends ToolRun
{
    public const KEY = 'ocBackfill';

    protected function step(array $state, float $maxRunTime, callable $onBatch): array
    {
        return $this->transact()->backfillRunner()->step($state, $maxRunTime, 5000, $onBatch);
    }

    protected function finish(array $state): array
    {
        return ['awarded' => $state['awarded'], 'skipped' => $state['skipped']];
    }

    public function getStatusMessage()
    {
        $state = $this->data['state'];

        return sprintf(
            '%s... %d/%d (%s)',
            \XF::phrase('ocadm_tool_backfill_title'),
            $state['total'] - count($state['events']),
            $state['total'],
            \XF::language()->numberFormat($state['awarded'])
        );
    }
}
