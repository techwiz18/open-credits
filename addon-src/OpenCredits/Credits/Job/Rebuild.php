<?php

declare(strict_types=1);

namespace OpenCredits\Credits\Job;

/** Resumable balance rebuild for the Tools page. */
class Rebuild extends ToolRun
{
    public const KEY = 'ocRebuild';

    protected function step(array $state, float $maxRunTime): array
    {
        return $this->transact()->rebuildStep($state, $maxRunTime);
    }

    protected function finish(array $state): array
    {
        return ['rows' => $state['rows']];
    }

    public function getStatusMessage()
    {
        return sprintf(
            '%s... (%s)',
            \XF::phrase('ocadm_tool_rebuild_title'),
            \XF::language()->numberFormat($this->data['state']['rows'])
        );
    }
}
