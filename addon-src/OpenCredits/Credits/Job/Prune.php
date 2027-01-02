<?php

declare(strict_types=1);

namespace OpenCredits\Credits\Job;

/** Resumable history prune; the state comes from HistoryPrune::start(). */
class Prune extends ToolRun
{
    public const KEY = 'ocPrune';

    protected $defaultData = ['state' => [], 'days' => 0];

    protected function step(array $state, float $maxRunTime, callable $onBatch): array
    {
        return $this->transact()->historyPrune()->step($state, $maxRunTime, 5000, $onBatch);
    }

    protected function finish(array $state): array
    {
        // Unlock rows the per-post listener missed (bulk-deleted threads) are
        // the charge module's cleanup; ledger rows stay as financial history.
        // The prune already committed, so a cleanup failure must not fail it.
        try {
            $this->transact()->contentCharge()->purgeOrphans();
        } catch (\Throwable $e) {
            \XF::logException($e, false, 'OpenCredits prune orphan purge failed: ');
        }

        return [
            'days' => $this->data['days'],
            'snapshots' => $state['snapshots'],
            'deleted' => $state['deleted'],
        ];
    }

    public function getStatusMessage()
    {
        return sprintf(
            '%s... (%s)',
            \XF::phrase('ocadm_tool_prune_title'),
            \XF::language()->numberFormat($this->data['state']['deleted'])
        );
    }
}
