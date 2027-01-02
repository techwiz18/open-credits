<?php

declare(strict_types=1);

namespace OpenCredits\Credits\Admin\Controller;

use OpenCredits\Credits\Job\Backfill;
use OpenCredits\Credits\Job\Prune;
use OpenCredits\Credits\Job\Rebuild;
use OpenCredits\Credits\Service\BackfillRunner;
use OpenCredits\Credits\Service\DemurrageRunner;
use OpenCredits\Credits\Service\HistoryPrune;
use OpenCredits\Credits\Service\Transact;
use XF\Admin\Controller\AbstractController;
use XF\Mvc\ParameterBag;

class Tools extends AbstractController
{
    /** Resumable tools: the job that runs each one and its admin page. */
    private const RUNS = [
        'rebuild' => [Rebuild::class, 'oc-tools/rebuild-form'],
        'backfill' => [Backfill::class, 'oc-tools/backfill'],
        'prune' => [Prune::class, 'oc-tools/prune'],
    ];

    protected function preDispatchController($action, ParameterBag $params)
    {
        $this->assertAdminPermission('ocCredits');
        $this->setSectionContext('ocTools');
    }

    public function actionIndex(): \XF\Mvc\Reply\AbstractReply
    {
        $tools = [
            [
                'label' => \XF::phrase('ocadm_tool_rebuild_title')->render(),
                'hint' => \XF::phrase('ocadm_tool_rebuild_hint')->render(),
                'link' => $this->buildLink('oc-tools/rebuild-form'),
            ],
            [
                'label' => \XF::phrase('ocadm_tool_backfill_title')->render(),
                'hint' => \XF::phrase('ocadm_tool_backfill_hint')->render(),
                'link' => $this->buildLink('oc-tools/backfill'),
            ],
            [
                'label' => \XF::phrase('ocadm_tool_adjust_title')->render(),
                'hint' => \XF::phrase('ocadm_tool_adjust_hint')->render(),
                'link' => $this->buildLink('oc-tools/adjust'),
            ],
            [
                'label' => \XF::phrase('ocadm_tool_prune_title')->render(),
                'hint' => \XF::phrase('ocadm_tool_prune_hint')->render(),
                'link' => $this->buildLink('oc-tools/prune'),
            ],
            [
                'label' => \XF::phrase('ocadm_tool_demurrage_title')->render(),
                'hint' => \XF::phrase('ocadm_tool_demurrage_hint')->render(),
                'link' => $this->buildLink('oc-tools/demurrage'),
            ],
        ];

        return $this->view(
            'OpenCredits\Credits:Tools\Index',
            'oc_tools_index',
            ['tools' => $tools]
        );
    }

    public function actionRebuildForm(): \XF\Mvc\Reply\AbstractReply
    {
        $result = $this->lastResult(Rebuild::KEY);

        return $this->view(
            'OpenCredits\Credits:Tools\Rebuild',
            'oc_tools_rebuild',
            [
                'ran' => $this->finished($result),
                'lastRun' => (bool)$result,
                'rows' => $result['rows'] ?? 0,
            ]
        );
    }

    public function actionRebuild(): \XF\Mvc\Reply\AbstractReply
    {
        $this->assertPostOnly();

        /** @var Transact $svc */
        $svc = $this->service('OpenCredits\Credits:Transact');

        return $this->pendingRun('rebuild')
            ?? $this->queueRun('rebuild', ['state' => $svc->rebuildStart()]);
    }

    public function actionBackfill(): \XF\Mvc\Reply\AbstractReply
    {
        $result = $this->lastResult(Backfill::KEY);
        $ran = $this->finished($result);

        return $this->view(
            'OpenCredits\Credits:Tools\Backfill',
            'oc_tools_backfill',
            [
                'ran' => $ran,
                'lastRun' => (bool)$result,
                'awarded' => $result['awarded'] ?? 0,
                'skipped' => $result['skipped'] ?? [],
                'preview' => $ran ? [] : $this->backfillRunner()->preview(),
            ]
        );
    }

    public function actionBackfillSave(): \XF\Mvc\Reply\AbstractReply
    {
        $this->assertPostOnly();

        $eventIds = $this->filter('event_ids', 'array-uint');
        $username = trim($this->filter('username', 'str'));
        $force = $this->filter('force', 'bool');

        $scopeUserId = 0;
        if (strlen($username)) {
            $target = $this->finder('XF:User')->where('username', $username)->fetchOne();
            if (!$target) {
                return $this->error('User not found. Check the spelling and try again.');
            }
            $scopeUserId = (int)$target->user_id;
        }

        // Before start(): it resets markers, which would rewind a waiting run.
        $pending = $this->pendingRun('backfill');
        if ($pending) {
            return $pending;
        }

        $started = $this->backfillRunner()->start($eventIds, $scopeUserId, $force);

        switch ($started['verdict']) {
            case 'no_events':
                return $this->error('Select at least one event to backfill.');
            case 'no_eligible_events':
                return $this->error('No eligible events selected. Only active post/thread events can be backfilled.');
            case 'inactive_currencies':
                return $this->error('No eligible events selected. The chosen events use inactive currencies.');
        }

        return $this->queueRun('backfill', ['state' => $started['state']]);
    }

    protected function backfillRunner(): BackfillRunner
    {
        /** @var Transact $svc */
        $svc = $this->service('OpenCredits\Credits:Transact');

        return $svc->backfillRunner();
    }

    public function actionAdjust(): \XF\Mvc\Reply\AbstractReply
    {
        $currencies = $this->finder('OpenCredits\Credits:Currency')
            ->where('active', 1)
            ->order('currency_id')
            ->fetch();

        return $this->view(
            'OpenCredits\Credits:Tools\Adjust',
            'oc_tools_adjust',
            [
                'ran' => false,
                'currencies' => $currencies,
                'username' => '',
                'currencyId' => $currencies->first()?->currency_id ?? 1,
                'amount' => '',
                'note' => '',
            ]
        );
    }

    public function actionAdjustSave(): \XF\Mvc\Reply\AbstractReply
    {
        $this->assertPostOnly();

        $username = trim($this->filter('username', 'str'));
        $currencyId = $this->filter('currency_id', 'uint');
        $amount = $this->filter('amount', 'float');
        $note = trim($this->filter('note', 'str'));

        $currencies = $this->finder('OpenCredits\Credits:Currency')
            ->where('active', 1)
            ->order('currency_id')
            ->fetch();

        $viewParams = [
            'ran' => false,
            'currencies' => $currencies,
            'username' => $username,
            'currencyId' => $currencyId,
            'amount' => $this->filter('amount', 'str'),
            'note' => $note,
        ];

        if (!strlen($username)) {
            return $this->error('Enter a username.');
        }
        $target = $this->finder('XF:User')->where('username', $username)->fetchOne();
        if (!$target) {
            return $this->error('User not found. Check the spelling and try again.');
        }
        if ($currencyId <= 0 || !isset($currencies[$currencyId])) {
            return $this->error('Select an active currency.');
        }
        if ($amount == 0.0) {
            return $this->error('Enter a non-zero amount. Positive grants, negative removes.');
        }
        $currency = $currencies[$currencyId];
        if (round($amount, (int)$currency->decimals) == 0.0) {
            return $this->error(
                'That amount is smaller than ' . $currency->title . '\'s smallest unit'
                . ' — enter a larger amount.'
            );
        }

        /** @var Transact $svc */
        $svc = $this->service('OpenCredits\Credits:Transact');
        try {
            $ok = $svc->adjust(
                (int)$target->user_id,
                $currencyId,
                $amount,
                'admin_adjust',
                0,
                $note !== '' ? $note : 'Admin adjustment'
            );
        } catch (\Throwable $e) {
            \XF::logException($e, false, 'OpenCredits admin adjust failed: ');
            return $this->error('Adjustment failed due to a server error. Please try again.');
        }

        if (!$ok) {
            return $this->error('Adjustment refused — check the currency allows the resulting balance (no overdraft when negatives are disabled).');
        }

        return $this->view(
            'OpenCredits\Credits:Tools\Adjust',
            'oc_tools_adjust',
            array_merge($viewParams, [
                'ran' => true,
                'newBalance' => $svc->getBalance((int)$target->user_id, $currencyId),
                'targetUsername' => $target->username,
            ])
        );
    }

    public function actionDemurrage(): \XF\Mvc\Reply\AbstractReply
    {
        return $this->view(
            'OpenCredits\Credits:Tools\Demurrage',
            'oc_tools_demurrage',
            [
                'ran' => false,
                'preview' => $this->demurrageRunner()->preview(),
                'result' => null,
            ]
        );
    }

    public function actionDemurrageSave(): \XF\Mvc\Reply\AbstractReply
    {
        $this->assertPostOnly();

        $runner = $this->demurrageRunner();
        try {
            // Bounded so a large board cannot exceed the web request limit;
            // an unfinished pass reports its progress and can be resumed.
            $result = $runner->run(500, true, 25);
        } catch (\Throwable $e) {
            \XF::logException($e, false, 'OpenCredits demurrage failed: ');
            return $this->error(
                'Demurrage failed due to a server error. Completed batches are kept — fix the cause and re-run.'
            );
        }

        // A busy first step means another runner owns the pass: report it
        // as ran so the template shows the busy message instead of the
        // form again. An interval skip (not busy) still shows the form.
        $ran = (bool)$result['ran'] || $result['verdict'] === 'busy';
        return $this->view(
            'OpenCredits\Credits:Tools\Demurrage',
            'oc_tools_demurrage',
            [
                'ran' => $ran,
                'busy' => $result['verdict'] === 'busy',
                'preview' => $runner->preview(),
                'result' => $result,
            ]
        );
    }

    protected function demurrageRunner(): DemurrageRunner
    {
        /** @var Transact $svc */
        $svc = $this->service('OpenCredits\Credits:Transact');

        return $svc->demurrageRunner();
    }

    public function actionPrune(): \XF\Mvc\Reply\AbstractReply
    {
        $retention = (int)$this->app()->options()->ocHistoryRetentionDays;
        $days = $retention > 0 ? $retention : 365;
        $result = $this->lastResult(Prune::KEY);
        $ran = $this->finished($result);

        return $this->view(
            'OpenCredits\Credits:Tools\Prune',
            'oc_tools_prune',
            [
                'ran' => $ran,
                'lastRun' => (bool)$result,
                'days' => $days,
                'snapshots' => $result['snapshots'] ?? 0,
                'deleted' => $result['deleted'] ?? 0,
                'preview' => $ran ? [] : $this->historyPrune()->preview($days),
            ]
        );
    }

    public function actionPruneSave(): \XF\Mvc\Reply\AbstractReply
    {
        $this->assertPostOnly();

        $days = $this->filter('days', 'uint');
        if ($days < 1) {
            return $this->error('Enter at least 1 day.');
        }

        return $this->pendingRun('prune')
            ?? $this->queueRun('prune', ['state' => $this->historyPrune()->start($days), 'days' => $days]);
    }

    public function actionCancelRun(): \XF\Mvc\Reply\AbstractReply
    {
        $this->assertPostOnly();

        $run = self::RUNS[$this->filter('tool', 'str')] ?? null;
        if (!$run) {
            return $this->notFound();
        }
        [$job, $page] = $run;
        // Committed batches stay; only the remaining work is dropped.
        $jobs = $this->app()->jobManager();
        $queued = $jobs->getUniqueJob($job::KEY);
        if ($queued) {
            $jobs->cancelAndDequeueJob($queued);
        }

        return $this->redirect($this->buildLink($page));
    }

    /** The refusal offering resume or cancel, when a run is still unfinished. */
    protected function pendingRun(string $tool): ?\XF\Mvc\Reply\AbstractReply
    {
        [$job] = self::RUNS[$tool];
        if (!$this->app()->jobManager()->getUniqueJob($job::KEY)) {
            return null;
        }

        return $this->view(
            'OpenCredits\Credits:Tools\Pending',
            'oc_tools_pending',
            ['tool' => $tool, 'resumeLink' => $this->runLink($tool)]
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function queueRun(string $tool, array $data): \XF\Mvc\Reply\AbstractReply
    {
        [$job] = self::RUNS[$tool];
        // A cancelled run must not show the previous run's counts.
        $this->app()->simpleCache()->deleteValue('OpenCredits/Credits', $job::KEY);
        $this->app()->jobManager()->enqueueUnique($job::KEY, $job, $data);

        return $this->redirect($this->runLink($tool));
    }

    /** XenForo's progress page, returning to the tool's result page. */
    protected function runLink(string $tool): string
    {
        [$job, $page] = self::RUNS[$tool];

        return $this->buildLink('tools/run-job', null, [
            'only' => $job::KEY,
            '_xfRedirect' => $this->buildLink($page, null, ['finished' => 1]),
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function lastResult(string $key): ?array
    {
        return $this->app()->simpleCache()->getValue('OpenCredits/Credits', $key);
    }

    /**
     * @param array<string, mixed>|null $result
     */
    protected function finished(?array $result): bool
    {
        return $result !== null && $this->filter('finished', 'bool');
    }

    protected function historyPrune(): HistoryPrune
    {
        /** @var Transact $svc */
        $svc = $this->service('OpenCredits\Credits:Transact');

        return $svc->historyPrune();
    }

}
