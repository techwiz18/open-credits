<?php

declare(strict_types=1);

namespace OpenCredits\Credits\Tests\Integration;

use OpenCredits\Credits\Job\Prune;
use OpenCredits\Credits\Service\HistoryPrune;
use OpenCredits\Credits\Service\Transact;

/**
 * DB-backed proof for the history-pruning invariant (#10B): pruning old
 * ledger rows into per-member snapshots must not change any balance once the
 * cache is rebuilt from snapshots + surviving rows.
 *
 * Runs against the licensed dev forum (see tests/README.md). Configure with
 *   OC_XF_ROOT=/var/www/html ./vendor/bin/phpunit -c phpunit-integration.xml
 * and it skips cleanly everywhere else (including public CI).
 *
 * Isolation: every row is written under a throwaway member created for the
 * test, so no real member's ledger, snapshot, or balance is touched.
 * tearDown() removes the member, its rows, and rebuilds.
 */
class PruneHistoryTest extends IntegrationTestCase
{
    /** @var \XF\Db\AbstractAdapter */
    protected $db;

    /** @var Transact */
    protected $transact;

    /** @var HistoryPrune */
    protected $prune;

    protected int $userId = 0;
    protected int $currencyId = 0;
    protected int $throwawayCurrencyId = 0;
    protected string $throwawayTitle = '';

    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists('XF', false) || !\XF::app()) {
            $this->markTestSkipped('Set OC_XF_ROOT to a licensed XenForo install to run integration tests.');
        }
        if (!\XF::$time) {
            \XF::$time = time();
        }

        $this->db = \XF::db();
        $this->transact = \XF::app()->service('OpenCredits\Credits:Transact');
        $this->currencyId = $this->transact->primaryCurrencyId();
        $this->prune = $this->transact->historyPrune();

        // Real member row: the balance rebuild only counts live members,
        // so a synthetic id would never rebuild (orphan balances stay gone).
        $this->removeThrowawayUser();
        $this->removeStaleThrowawayCurrencies();
        $user = \XF::repository('XF:User')->setupBaseUser();
        $user->username = 'octest_prune';
        $user->email = 'octest-prune-' . time() . '@example.invalid';
        $user->user_group_id = 2;
        $user->Auth->setPassword(bin2hex(random_bytes(16)));
        $user->save();
        $this->userId = (int)$user->user_id;

        $this->deleteSyntheticRows();
    }

    protected function tearDown(): void
    {
        if (!$this->userId) {
            return;
        }
        $this->deleteSyntheticRows();
        $this->removeThrowawayCurrency();
        $this->removeThrowawayUser();
        $this->userId = 0;
        $this->transact->rebuildAllBalancesFully();
    }

    public function testTheJobPrunesAndSavesItsCounts(): void
    {
        $this->seed('octest_seed', 5.00, 1);
        $jobs = \XF::app()->jobManager();
        // A window this old touches only the synthetic row.
        $days = (int)floor((\XF::$time - 100) / 86400);

        $jobs->enqueueUnique(Prune::KEY, Prune::class, ['state' => $this->prune->start($days), 'days' => $days]);
        $jobs->runUnique(Prune::KEY, 8);

        $this->assertEmpty($jobs->getUniqueJob(Prune::KEY));
        $saved = \XF::app()->simpleCache()->getValue('OpenCredits/Credits', Prune::KEY);
        $this->assertSame(['days' => $days, 'snapshots' => 1, 'deleted' => 1], $saved);
    }

    public function testPrunePreservesBalanceThroughRebuild(): void
    {
        $old = 1; // before any real ledger row; only synthetic rows live here
        $this->seed('octest_seed', 50.00, $old);
        $this->seed('octest_seed', -20.00, $old);
        $this->seed('octest_seed', 5.00, $old);
        // Newer than the cutoff: must survive the prune untouched.
        $this->seed('octest_seed', 7.00, \XF::$time);

        $this->transact->rebuildAllBalancesFully();
        $before = $this->transact->getBalance($this->userId, $this->currencyId);
        $this->assertEqualsWithDelta(42.00, $before, 0.0001, 'Seeded ledger should total 42.00');

        $result = $this->prune->prune(2, $this->userId - 1, 1);
        $this->assertSame(3, $result['deleted'], 'Only the three pre-cutoff rows are pruned');
        $this->assertSame(1, $result['snapshots'], 'One snapshot for the synthetic member');

        $this->transact->rebuildAllBalancesFully();
        $after = $this->transact->getBalance($this->userId, $this->currencyId);

        // The invariant: snapshots + surviving rows rebuild to the same balance.
        $this->assertEqualsWithDelta($before, $after, 0.0001, 'Rebuild after prune must preserve the balance');
        $this->assertEqualsWithDelta(42.00, $after, 0.0001);

        $snapshot = (float)$this->db->fetchOne(
            'SELECT balance FROM xf_oc_snapshot WHERE user_id = ? AND currency_id = ?',
            [$this->userId, $this->currencyId]
        );
        $this->assertEqualsWithDelta(35.00, $snapshot, 0.0001, 'Snapshot holds the pruned subtotal');

        $survivors = (int)$this->db->fetchOne(
            'SELECT COUNT(*) FROM xf_oc_transaction WHERE user_id = ?',
            $this->userId
        );
        $this->assertSame(1, $survivors, 'The post-cutoff row survives');
    }

    public function testPruneKeepsRedeemAndBackfillRows(): void
    {
        $old = 1;
        $this->seed('octest_seed', 10.00, $old);                          // pruned
        $this->seed('redeem', 30.00, $old);                               // never pruned
        $this->seed('octest_seed', 15.00, $old, 'Historical backfill');   // never pruned

        $this->transact->rebuildAllBalancesFully();
        $before = $this->transact->getBalance($this->userId, $this->currencyId);
        $this->assertEqualsWithDelta(55.00, $before, 0.0001);

        $result = $this->prune->prune(2, $this->userId - 1, 1);
        $this->assertSame(1, $result['deleted'], 'Redeem and backfill rows are excluded');

        $kept = (int)$this->db->fetchOne(
            'SELECT COUNT(*) FROM xf_oc_transaction WHERE user_id = ?',
            $this->userId
        );
        $this->assertSame(2, $kept, 'Redeem and backfill rows remain in the ledger');

        $this->transact->rebuildAllBalancesFully();
        $after = $this->transact->getBalance($this->userId, $this->currencyId);
        $this->assertEqualsWithDelta($before, $after, 0.0001, 'Balance is unchanged after prune + rebuild');
    }

    public function testPruneKeepsReactionDedupeMarkers(): void
    {
        $old = 1;
        // Reaction awards carry the per-reactor dedupe key in `note`. Pruning
        // them would let un-react/re-react pay the author again.
        $this->seed('reaction_received', 2.00, $old, 'reaction:42');
        $this->seed('post', 1.00, $old);

        $this->transact->rebuildAllBalancesFully();
        $before = $this->transact->getBalance($this->userId, $this->currencyId);

        $result = $this->prune->prune(2, $this->userId - 1, 1);
        $this->assertSame(1, $result['deleted'], 'Only the normal row is pruned');

        $kept = $this->db->fetchAll(
            'SELECT note FROM xf_oc_transaction WHERE user_id = ?',
            [$this->userId]
        );
        $this->assertCount(1, $kept, 'The reaction dedupe marker survives');
        $this->assertSame('reaction:42', $kept[0]['note']);

        $this->transact->rebuildAllBalancesFully();
        $this->assertEqualsWithDelta($before, $this->transact->getBalance($this->userId, $this->currencyId), 0.0001);
    }

    public function testPruneDeletesNetZeroRows(): void
    {
        $old = 1;
        $this->seed('octest_seed', 5.00, $old);
        $this->seed('octest_seed', -5.00, $old);

        $this->transact->rebuildAllBalancesFully();
        $this->assertEqualsWithDelta(0.00, $this->transact->getBalance($this->userId, $this->currencyId), 0.0001);

        $result = $this->prune->prune(2, $this->userId - 1, 1);
        $this->assertSame(2, $result['deleted'], 'Net-zero rows are still pruned');

        $remaining = (int)$this->db->fetchOne(
            'SELECT COUNT(*) FROM xf_oc_transaction WHERE user_id = ?',
            $this->userId
        );
        $this->assertSame(0, $remaining);

        $this->transact->rebuildAllBalancesFully();
        $this->assertEqualsWithDelta(0.00, $this->transact->getBalance($this->userId, $this->currencyId), 0.0001);
    }

    public function testPruneNeverDeletesCurrentDayRows(): void
    {
        $this->seed('daily_login', 5.00, \XF::$time); // current day, must survive
        $this->seed('octest_seed', 1.00, 1);           // old, should be pruned

        $this->transact->rebuildAllBalancesFully();
        $before = $this->transact->getBalance($this->userId, $this->currencyId);

        // A cutoff inside the current day would previously delete the row and
        // allow a second daily-login award. Scope the batch to the synthetic
        // user so the test does not touch real ledger rows.
        $result = $this->prune->prune(\XF::$time - 1, $this->userId - 1, 1);
        $this->assertSame(1, $result['deleted'], 'Only the old row is pruned');

        $survivors = (int)$this->db->fetchOne(
            "SELECT COUNT(*) FROM xf_oc_transaction WHERE user_id = ? AND `trigger` = 'daily_login'",
            $this->userId
        );
        $this->assertSame(1, $survivors, 'Current-day daily login survives the prune');

        $this->transact->rebuildAllBalancesFully();
        $this->assertEqualsWithDelta($before, $this->transact->getBalance($this->userId, $this->currencyId), 0.0001);
    }

    public function testPreviewMatchesWhatTheRunDeletes(): void
    {
        // A throwaway currency keeps the global preview deterministic: no
        // other row can share its title, so the counted rows are ours.
        $currencyId = $this->createThrowawayCurrency();
        $old = 1;
        $this->seed('octest_seed', 10.00, $old, '', $currencyId);
        $this->seed('octest_seed', -4.00, $old, '', $currencyId);
        $this->seed('octest_seed', 6.00, $old, '', $currencyId);
        // Current day: the cutoff guard must keep it, so preview must not
        // count it either.
        $this->seed('octest_seed', 9.00, \XF::$time, '', $currencyId);
        // Guest/system rows are outside the run's member bound: neither
        // previewed nor pruned.
        $this->seed('octest_seed', 8.00, $old, '', $currencyId, 0);

        $days = 2;
        $previewed = null;
        foreach ($this->prune->preview($days) as $row) {
            if ($row['currency'] === $this->throwawayTitle) {
                $previewed = $row['rows'];
            }
        }
        $this->assertSame(3, $previewed, 'Preview counts only the prunable member rows');

        $result = $this->prune->prune($this->prune->cutoff($days), $this->userId - 1, 1);
        $this->assertSame($previewed, $result['deleted'], 'The run deletes exactly what preview counted');

        $survivors = (int)$this->db->fetchOne(
            'SELECT COUNT(*) FROM xf_oc_transaction WHERE user_id = ? AND currency_id = ?',
            [$this->userId, $currencyId]
        );
        $this->assertSame(1, $survivors, 'The current-day row survives the prune');

        $guestSurvivors = (int)$this->db->fetchOne(
            'SELECT COUNT(*) FROM xf_oc_transaction WHERE user_id = 0 AND currency_id = ?',
            [$currencyId]
        );
        $this->assertSame(1, $guestSurvivors, 'The user_id = 0 row is never pruned');
    }

    private function seed(
        string $trigger,
        float $amount,
        int $logDate,
        string $note = '',
        int $currencyId = 0,
        ?int $userId = null
    ): void {
        $this->db->insert('xf_oc_transaction', [
            'user_id' => $userId ?? $this->userId,
            'currency_id' => $currencyId > 0 ? $currencyId : $this->currencyId,
            'amount' => number_format($amount, 2, '.', ''),
            'trigger' => $trigger,
            'content_id' => 0,
            'note' => $note,
            'log_date' => $logDate,
            'content_type' => '',
        ]);
    }

    private function createThrowawayCurrency(): int
    {
        $this->throwawayTitle = 'octest_prune_' . bin2hex(random_bytes(4));
        $this->db->insert('xf_oc_currency', [
            'title' => $this->throwawayTitle,
            'prefix' => '',
            'suffix' => '',
            'decimals' => 2,
            'allow_negative' => 1,
            'active' => 1,
            'is_primary' => 0,
            'visible' => 0,
        ]);
        $this->throwawayCurrencyId = (int)$this->db->lastInsertId();

        return $this->throwawayCurrencyId;
    }

    private function removeThrowawayCurrency(): void
    {
        if (!$this->throwawayCurrencyId) {
            return;
        }
        $this->db->delete('xf_oc_transaction', 'currency_id = ?', [$this->throwawayCurrencyId]);
        $this->db->delete('xf_oc_snapshot', 'currency_id = ?', [$this->throwawayCurrencyId]);
        $this->db->delete('xf_oc_currency', 'currency_id = ?', [$this->throwawayCurrencyId]);
        $this->throwawayCurrencyId = 0;
    }

    /** Sweep a currency a previous crashed run left behind. */
    private function removeStaleThrowawayCurrencies(): void
    {
        $ids = $this->db->fetchAll(
            "SELECT currency_id FROM xf_oc_currency WHERE title LIKE 'octest\\_prune\\_%'"
        );
        foreach ($ids as $row) {
            $this->db->delete('xf_oc_transaction', 'currency_id = ?', [(int)$row['currency_id']]);
            $this->db->delete('xf_oc_snapshot', 'currency_id = ?', [(int)$row['currency_id']]);
            $this->db->delete('xf_oc_currency', 'currency_id = ?', [(int)$row['currency_id']]);
        }
    }

    private function deleteSyntheticRows(): void
    {
        $this->db->delete('xf_oc_transaction', 'user_id = ?', [$this->userId]);
        $this->db->delete('xf_oc_snapshot', 'user_id = ?', [$this->userId]);
        $this->db->delete('xf_oc_balance', 'user_id = ?', [$this->userId]);
        $this->db->delete('xf_oc_faucet', 'user_id = ?', [$this->userId]);
        $this->db->delete('xf_oc_daily_claim', 'user_id = ?', [$this->userId]);
    }

    private function removeThrowawayUser(): void
    {
        $existing = \XF::em()->findOne('XF:User', ['username' => 'octest_prune']);
        if ($existing) {
            $existing->delete();
        }
    }
}
