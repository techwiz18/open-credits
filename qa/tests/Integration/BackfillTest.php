<?php

declare(strict_types=1);

namespace OpenCredits\Credits\Tests\Integration;

use OpenCredits\Credits\Job\Backfill;
use OpenCredits\Credits\Service\BackfillRunner;
use OpenCredits\Credits\Service\WalletHistory;
use PHPUnit\Framework\TestCase;

/**
 * DB-backed checks for the historical backfill: event scoping, the first-post
 * rule, event-id completion markers, re-run idempotency, and the per-member
 * double-pay guard. Everything drives Service\BackfillRunner; the controller
 * is only covered by BackfillAdaptersTest.
 *
 * Runs against the licensed dev forum and cleans its own backfill rows and
 * markers in tearDown(); skips without OC_XF_ROOT.
 */
class BackfillTest extends TestCase
{
    /** @var \XF\Db\AbstractAdapter */
    protected $db;

    protected int $eventId = 0;

    protected function setUp(): void
    {
        if (!class_exists('XF', false) || !\XF::app()) {
            $this->markTestSkipped('Set OC_XF_ROOT to a licensed XenForo install to run integration tests.');
        }
        if (!\XF::$time) {
            \XF::$time = time();
        }
        $this->db = \XF::db();

        $event = \XF::finder('OpenCredits\Credits:CreditEvent')
            ->with('Currency')
            ->where('trigger', 'post')
            ->where('active', 1)
            ->fetchOne();
        if (!$event || !$event->Currency || !$event->Currency->active) {
            $this->markTestSkipped('No active post event with an active currency.');
        }
        $this->eventId = (int)$event->event_id;

        $this->cleanup();
    }

    protected function tearDown(): void
    {
        if ($this->eventId) {
            $this->cleanup();
        }
    }

    public function testPreviewMatchesRunUsers(): void
    {
        $users = $this->previewUserCount();
        if ($users === 0) {
            $this->markTestSkipped('No backfillable content for the post event.');
        }

        $this->backfill([$this->eventId], 0, false);

        // Preview and run share the candidate query and the AwardScope tally,
        // so the promised user count must equal the paid distinct users.
        $paid = (int)$this->db->fetchOne(
            "SELECT COUNT(DISTINCT user_id) FROM xf_oc_transaction WHERE event_id = ? AND note = 'Historical backfill'",
            [$this->eventId]
        );
        $this->assertSame($users, $paid);
    }

    public function testRunBackfillsOnceAndSkipsReruns(): void
    {
        if ($this->previewUserCount() === 0) {
            $this->markTestSkipped('No backfillable content for the post event.');
        }

        $result = $this->backfill([$this->eventId], 0, false);
        $this->assertSame('done', $result['verdict']);

        $rows = (int)$this->db->fetchOne(
            "SELECT COUNT(*) FROM xf_oc_transaction WHERE event_id = ? AND note = 'Historical backfill'",
            [$this->eventId]
        );
        $this->assertGreaterThan(0, $rows);
        $this->assertSame($rows, $result['awarded'], 'The runner reports the rows it wrote.');

        $marker = $this->db->fetchRow(
            'SELECT * FROM xf_oc_backfill WHERE event_id = ? AND user_id = 0',
            [$this->eventId]
        );
        $this->assertNotEmpty($marker);
        $this->assertGreaterThan(0, (int)$marker['completed_date']);

        // Re-run: the completed marker means no new rows, and the event is
        // reported as skipped instead of silently paid again.
        $again = $this->backfill([$this->eventId], 0, false);
        $this->assertSame('done', $again['verdict']);
        $this->assertSame([$this->eventId], $again['skipped']);
        $this->assertSame(0, $again['awarded']);
        $rowsAgain = (int)$this->db->fetchOne(
            "SELECT COUNT(*) FROM xf_oc_transaction WHERE event_id = ? AND note = 'Historical backfill'",
            [$this->eventId]
        );
        $this->assertSame($rows, $rowsAgain);
    }

    public function testMemberRunAfterSiteWideIsSkipped(): void
    {
        if ($this->previewUserCount() === 0) {
            $this->markTestSkipped('No backfillable content for the post event.');
        }

        $this->backfill([$this->eventId], 0, false);
        $rows = (int)$this->db->fetchOne(
            "SELECT COUNT(*) FROM xf_oc_transaction WHERE event_id = ? AND note = 'Historical backfill'",
            [$this->eventId]
        );

        // A completed site-wide run already paid this member.
        $userId = (int)$this->db->fetchOne('SELECT user_id FROM xf_user ORDER BY user_id LIMIT 1');
        $this->backfill([$this->eventId], $userId, false);
        $again = (int)$this->db->fetchOne(
            "SELECT COUNT(*) FROM xf_oc_transaction WHERE event_id = ? AND note = 'Historical backfill'",
            [$this->eventId]
        );
        $this->assertSame($rows, $again);
    }

    public function testBackfillHistoryIsLabelledAndUnlinked(): void
    {
        if ($this->previewUserCount() === 0) {
            $this->markTestSkipped('No backfillable content for the post event.');
        }

        $this->backfill([$this->eventId], 0, false);

        $row = $this->db->fetchRow(
            'SELECT user_id, currency_id FROM xf_oc_transaction'
            . " WHERE event_id = ? AND note = 'Historical backfill' ORDER BY transaction_id LIMIT 1",
            [$this->eventId]
        );
        $this->assertNotEmpty($row);

        $user = \XF::em()->find('XF:User', (int)$row['user_id']);
        $entries = (new WalletHistory(\XF::app()))
            ->page($user, (int)$row['currency_id'], 1, 1000)['entries'];

        $backfilled = array_values(array_filter($entries, function (array $entry): bool {
            return $entry['label'] === 'Historical backfill';
        }));
        $this->assertNotEmpty($backfilled);
        $this->assertNull($backfilled[0]['detailThread']);
        $this->assertNull($backfilled[0]['detailUser']);
    }

    public function testFailedLegAbortsTheBatchAndStaysResumable(): void
    {
        if ($this->previewUserCount() === 0) {
            $this->markTestSkipped('No backfillable content for the post event.');
        }

        // Snapshot the event while its currency is active, the way run() does
        // before a batch starts.
        $event = $this->db->fetchRow(
            'SELECT e.event_id, e.currency_id, e.trigger, e.amount, e.forum_ids, e.usergroup_ids,'
            . ' c.decimals AS currency_decimals'
            . ' FROM xf_oc_event AS e'
            . ' INNER JOIN xf_oc_currency AS c ON c.currency_id = e.currency_id'
            . ' WHERE e.event_id = ?',
            [$this->eventId]
        );
        $this->assertNotEmpty($event);
        $currencyId = (int)$event['currency_id'];

        $this->db->delete('xf_oc_backfill', 'event_id = ? AND user_id = 0', [$this->eventId]);
        $this->db->insert('xf_oc_backfill', [
            'event_id' => $this->eventId,
            'user_id' => 0,
            'last_user_id' => 0,
            'started_date' => \XF::$time,
            'completed_date' => 0,
        ]);
        $backfillId = (int)$this->db->lastInsertId();

        // Deactivated between load and commit: every leg fails closed inside
        // LedgerWrite, which is what a mid-run deactivation looks like.
        $this->db->update('xf_oc_currency', ['active' => 0], 'currency_id = ?', [$currencyId]);
        try {
            $completed = false;
            try {
                // Batch size 0: one range over every user id. The dev forum's
                // ids outgrow any fixed range as throwaway members come and go.
                $this->batchRunner()->batch($event, 0, 0, 0, $backfillId);
                $completed = true;
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString("'currency_inactive'", $e->getMessage());
            }
            $this->assertFalse($completed, 'A failed leg must abort the batch, not complete it.');

            $marker = $this->db->fetchRow(
                'SELECT * FROM xf_oc_backfill WHERE backfill_id = ?',
                [$backfillId]
            );
            $this->assertSame(0, (int)$marker['completed_date'], 'A failed batch stays resumable.');
            $paid = (int)$this->db->fetchOne(
                "SELECT COUNT(*) FROM xf_oc_transaction WHERE event_id = ? AND note = 'Historical backfill'",
                [$this->eventId]
            );
            $this->assertSame(0, $paid, 'A rolled-back batch writes no ledger rows.');
        } finally {
            $this->db->update('xf_oc_currency', ['active' => 1], 'currency_id = ?', [$currencyId]);
        }
    }

    public function testConcurrentResumeDoesNotRepayTheAdvancedRange(): void
    {
        if ($this->previewUserCount() === 0) {
            $this->markTestSkipped('No backfillable content for the post event.');
        }

        $event = $this->db->fetchRow(
            'SELECT e.event_id, e.currency_id, e.trigger, e.amount, e.forum_ids, e.usergroup_ids,'
            . ' c.decimals AS currency_decimals'
            . ' FROM xf_oc_event AS e'
            . ' INNER JOIN xf_oc_currency AS c ON c.currency_id = e.currency_id'
            . ' WHERE e.event_id = ?',
            [$this->eventId]
        );
        $this->assertNotEmpty($event);

        $this->db->delete('xf_oc_backfill', 'event_id = ? AND user_id = 0', [$this->eventId]);
        $this->db->insert('xf_oc_backfill', [
            'event_id' => $this->eventId,
            'user_id' => 0,
            'last_user_id' => 0,
            'started_date' => \XF::$time,
            'completed_date' => 0,
        ]);
        $backfillId = (int)$this->db->lastInsertId();

        try {
            // A concurrent resume advanced the marker after this call read its
            // (stale) boundary of 0. The batch must continue from the locked
            // marker, not pay the range the other run owns.
            $maxUserId = (int)$this->db->fetchOne('SELECT MAX(user_id) FROM xf_user');
            $this->db->update(
                'xf_oc_backfill',
                ['last_user_id' => $maxUserId],
                'backfill_id = ?',
                [$backfillId]
            );

            $runner = $this->batchRunner();
            $batch = $runner->batch($event, 0, 0, 0, $backfillId);
            $this->assertSame(0, $batch['rows'], 'A stale boundary must not repay the advanced range.');

            // The other resume then completes: a second stale call is skipped.
            $again = $runner->batch($event, 0, 0, 0, $backfillId);
            $this->assertSame(0, $again['rows'], 'A completed event is never paid again.');

            $paid = (int)$this->db->fetchOne(
                "SELECT COUNT(*) FROM xf_oc_transaction WHERE event_id = ? AND note = 'Historical backfill'",
                [$this->eventId]
            );
            $this->assertSame(0, $paid, 'No ledger row was written for the stale range.');
        } finally {
            $this->cleanup();
        }
    }

    public function testResumedForcedRunPaysNoOneTwice(): void
    {
        if ($this->previewUserCount() === 0) {
            $this->markTestSkipped('No backfillable content for the post event.');
        }

        $first = $this->backfill([$this->eventId], 0, false);
        $this->assertGreaterThan(0, $first['awarded']);

        // One user id per batch and no time budget: every step is one request
        // of a run that is resumed over and over.
        $started = $this->runner()->start([$this->eventId], 0, true);
        $state = $started['state'];
        $steps = 0;
        do {
            $result = $this->runner()->step($state, 0, 1);
            $state = $result['state'];
            $steps++;
        } while (!$result['done']);

        $this->assertGreaterThan(1, $steps);
        $this->assertSame($first['awarded'], $state['awarded'], 'The forced run pays each member once.');
        $this->assertSame(
            $first['awarded'] * 2,
            $this->backfillRowCount(),
            'One row per member from each of the two runs, none from resuming.'
        );
    }

    public function testContentCreatedAfterTheRunStartedIsNotCounted(): void
    {
        $post = $this->db->fetchRow(
            'SELECT p.post_id, p.user_id, p.post_date FROM xf_post AS p'
            . ' INNER JOIN xf_thread AS t ON t.thread_id = p.thread_id'
            . " WHERE t.title = 'OC seed thread' AND p.position > 0 AND p.message_state = 'visible'"
            . ' ORDER BY p.post_id LIMIT 1'
        );
        if (!$post) {
            $this->markTestSkipped('Seeded reply missing: run ./scripts/dev.sh test seed.');
        }

        $this->backfill([$this->eventId], 0, false);
        $before = $this->backfilledAmount((int)$post['user_id']);
        $this->cleanup();

        $state = $this->runner()->start([$this->eventId], 0, false)['state'];
        $this->db->update('xf_post', ['post_date' => \XF::$time + 60], 'post_id = ?', [$post['post_id']]);
        try {
            while (!($result = $this->runner()->step($state, 0))['done']) {
                $state = $result['state'];
            }
        } finally {
            $this->db->update('xf_post', ['post_date' => $post['post_date']], 'post_id = ?', [$post['post_id']]);
        }

        $amount = (float)$this->db->fetchOne('SELECT amount FROM xf_oc_event WHERE event_id = ?', [$this->eventId]);
        $this->assertEqualsWithDelta($before - $amount, $this->backfilledAmount((int)$post['user_id']), 0.0001);
    }

    public function testTheJobPaysTheRunAndSavesItsCounts(): void
    {
        if ($this->previewUserCount() === 0) {
            $this->markTestSkipped('No backfillable content for the post event.');
        }
        $state = $this->runner()->start([$this->eventId], 0, false)['state'];

        $this->runJobToEnd(Backfill::KEY, Backfill::class, $state);

        $saved = \XF::app()->simpleCache()->getValue('OpenCredits/Credits', Backfill::KEY);
        $this->assertGreaterThan(0, $saved['awarded']);
        $this->assertSame($this->backfillRowCount(), $saved['awarded']);
        $this->assertSame([], $saved['skipped']);
    }

    /** Drives a queued run through XenForo's job manager, as the progress page does. */
    protected function runJobToEnd(string $key, string $jobClass, array $state): void
    {
        $jobs = \XF::app()->jobManager();
        $jobs->enqueueUnique($key, $jobClass, ['state' => $state]);
        $runs = 0;
        while ($jobs->getUniqueJob($key) && $runs++ < 50) {
            $jobs->runUnique($key, 8);
        }
        $this->assertEmpty($jobs->getUniqueJob($key), 'The job completes.');
    }

    public function testAHalfFinishedMarkerKeepsItsOriginalCutoff(): void
    {
        $post = $this->db->fetchRow(
            'SELECT p.user_id, p.post_date FROM xf_post AS p'
            . ' INNER JOIN xf_thread AS t ON t.thread_id = p.thread_id'
            . " WHERE t.title = 'OC seed thread' AND p.position > 0 AND p.message_state = 'visible'"
            . ' ORDER BY p.post_id LIMIT 1'
        );
        if (!$post) {
            $this->markTestSkipped('Seeded reply missing: run ./scripts/dev.sh test seed.');
        }
        // A cancelled run (or one left by an older release) that started
        // before this post existed.
        $this->db->insert('xf_oc_backfill', [
            'event_id' => $this->eventId,
            'user_id' => (int)$post['user_id'],
            'last_user_id' => 0,
            'started_date' => (int)$post['post_date'],
            'completed_date' => 0,
        ]);
        $older = (int)$this->db->fetchOne(
            'SELECT COUNT(*) FROM xf_post WHERE user_id = ? AND post_date < ?',
            [$post['user_id'], $post['post_date']]
        );

        $this->backfill([$this->eventId], (int)$post['user_id'], false);

        $this->assertSame(0, $older, 'The seeded author has nothing older than the marker.');
        $this->assertSame(0.0, $this->backfilledAmount((int)$post['user_id']));
    }

    /**
     * A whole run in one go, as an admin who never closes the page sees it.
     *
     * @param int[] $eventIds
     * @return array{verdict: string, awarded: int, skipped: int[]}
     */
    protected function backfill(array $eventIds, int $scopeUserId, bool $force): array
    {
        $started = $this->runner()->start($eventIds, $scopeUserId, $force);
        $this->assertSame('ok', $started['verdict']);
        $state = $started['state'];
        do {
            $result = $this->runner()->step($state, 60);
            $state = $result['state'];
        } while (!$result['done']);

        return ['verdict' => 'done', 'awarded' => $state['awarded'], 'skipped' => $state['skipped']];
    }

    protected function backfillRowCount(): int
    {
        return (int)$this->db->fetchOne(
            "SELECT COUNT(*) FROM xf_oc_transaction WHERE event_id = ? AND note = 'Historical backfill'",
            [$this->eventId]
        );
    }

    protected function backfilledAmount(int $userId): float
    {
        return (float)$this->db->fetchOne(
            "SELECT COALESCE(SUM(amount), 0) FROM xf_oc_transaction WHERE event_id = ? AND user_id = ?"
            . " AND note = 'Historical backfill'",
            [$this->eventId, $userId]
        );
    }

    protected function runner(): BackfillRunner
    {
        return \XF::app()->service('OpenCredits\Credits:Transact')->backfillRunner();
    }

    /**
     * The real runner with runBatch exposed, so the resume-marker lock can be
     * exercised without a second concurrent process.
     */
    protected function batchRunner(): BackfillRunner
    {
        $svc = \XF::app()->service('OpenCredits\Credits:Transact');

        return new class($this->db, $svc->ledgerWrite()) extends BackfillRunner {
            public function batch(
                array $event,
                int $onlyUserId,
                int $startAfterUserId,
                int $batchSize,
                int $backfillId
            ): array {
                return $this->runBatch($event, $onlyUserId, $startAfterUserId, $batchSize, $backfillId);
            }
        };
    }

    /** The member count the admin preview promises for the post event. */
    protected function previewUserCount(): int
    {
        foreach ($this->runner()->preview() as $row) {
            if ((int)$row['event_id'] === $this->eventId) {
                return (int)$row['users'];
            }
        }
        return 0;
    }

    protected function cleanup(): void
    {
        $this->db->delete(
            'xf_oc_transaction',
            "note = 'Historical backfill' AND event_id = ?",
            [$this->eventId]
        );
        $this->db->delete('xf_oc_backfill', 'event_id = ?', [$this->eventId]);
        \XF::app()->service('OpenCredits\Credits:Transact')->rebuildAllBalancesFully();
    }
}
