<?php

declare(strict_types=1);

namespace OpenCredits\Credits\Tests\Integration;

use OpenCredits\Credits\Job\Rebuild;
use OpenCredits\Credits\Service\RequestCache;
use OpenCredits\Credits\Service\Transact;

/**
 * Balance rebuild through the public Transact entry points: a scoped rebuild
 * recomputes only its user-id range (cached balances and the primary mirror),
 * while a full rebuild restores every live member from the ledger.
 */
class RebuildBalancesTest extends IntegrationTestCase
{
    protected const TRIGGER = 'octest_rebuild_seed';

    /** @var \XF\Db\AbstractAdapter */
    protected $db;

    /** @var Transact */
    protected $transact;

    protected int $currencyId = 0;
    protected int $userIdA = 0;
    protected int $userIdB = 0;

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
        $this->removeUser('octest_rebuild_a');
        $this->removeUser('octest_rebuild_b');
        $this->userIdA = $this->createUser('octest_rebuild_a');
        $this->userIdB = $this->createUser('octest_rebuild_b');
    }

    protected function tearDown(): void
    {
        if ($this->db) {
            $this->removeUser('octest_rebuild_a');
            $this->removeUser('octest_rebuild_b');
        }
        RequestCache::reset();
    }

    public function testScopedRebuildOnlyRebuildsUsersInRange(): void
    {
        $this->seedBalance($this->userIdA, 10.0);
        $this->seedBalance($this->userIdB, 20.0);
        $this->corruptBalance($this->userIdA, 99.0);
        $this->corruptBalance($this->userIdB, 99.0);

        $result = $this->transact->rebuildAllBalances($this->userIdA - 1, 1);

        $this->assertSame(1, $result['rows']);
        $this->assertEqualsWithDelta(10.0, $this->storedBalance($this->userIdA), 0.0001);
        $this->assertEqualsWithDelta(10.0, $this->storedMirror($this->userIdA), 0.0001);
        $this->assertEqualsWithDelta(99.0, $this->storedBalance($this->userIdB), 0.0001, 'Outside the range stays untouched.');
        $this->assertEqualsWithDelta(99.0, $this->storedMirror($this->userIdB), 0.0001);
    }

    public function testTheJobRebuildsAndSavesTheRowCount(): void
    {
        $expected = $this->transact->rebuildAllBalancesFully();
        $jobs = \XF::app()->jobManager();

        $jobs->enqueueUnique(Rebuild::KEY, Rebuild::class, ['state' => $this->transact->rebuildStart()]);
        $jobs->runUnique(Rebuild::KEY, 8);

        $this->assertEmpty($jobs->getUniqueJob(Rebuild::KEY), 'A small forum finishes in one run.');
        $saved = \XF::app()->simpleCache()->getValue('OpenCredits/Credits', Rebuild::KEY);
        $this->assertSame(['rows' => $expected], $saved);
    }

    public function testRebuildStepResumesUntilEveryRangeIsDone(): void
    {
        $expected = $this->transact->rebuildAllBalancesFully();

        $state = $this->transact->rebuildStart();
        $steps = 0;
        do {
            $result = $this->transact->rebuildStep($state, 0, 1);
            $state = $result['state'];
            $steps++;
        } while (!$result['done']);

        $this->assertGreaterThan(1, $steps, 'A zero budget stops after one user-id range.');
        $this->assertSame($expected, $state['rows'], 'Resumed steps rebuild the same rows as one full run.');
    }

    public function testFullRebuildRestoresEveryLiveMember(): void
    {
        $this->seedBalance($this->userIdA, 10.0);
        $this->seedBalance($this->userIdB, 20.0);
        $this->corruptBalance($this->userIdA, 99.0);
        $this->corruptBalance($this->userIdB, 99.0);

        $this->transact->rebuildAllBalances();

        $this->assertEqualsWithDelta(10.0, $this->storedBalance($this->userIdA), 0.0001);
        $this->assertEqualsWithDelta(10.0, $this->storedMirror($this->userIdA), 0.0001);
        $this->assertEqualsWithDelta(20.0, $this->storedBalance($this->userIdB), 0.0001);
        $this->assertEqualsWithDelta(20.0, $this->storedMirror($this->userIdB), 0.0001);
    }

    protected function seedBalance(int $userId, float $amount): void
    {
        $this->assertTrue($this->transact->adjust($userId, $this->currencyId, $amount, self::TRIGGER));
    }

    protected function corruptBalance(int $userId, float $balance): void
    {
        $this->db->update(
            'xf_oc_balance',
            ['balance' => $balance],
            'user_id = ? AND currency_id = ?',
            [$userId, $this->currencyId]
        );
        $this->db->update('xf_user', ['oc_credits' => $balance], 'user_id = ?', [$userId]);
    }

    protected function storedBalance(int $userId): float
    {
        return (float)$this->db->fetchOne(
            'SELECT balance FROM xf_oc_balance WHERE user_id = ? AND currency_id = ?',
            [$userId, $this->currencyId]
        );
    }

    protected function storedMirror(int $userId): float
    {
        return (float)$this->db->fetchOne(
            'SELECT oc_credits FROM xf_user WHERE user_id = ?',
            [$userId]
        );
    }

    protected function createUser(string $username): int
    {
        $user = \XF::repository('XF:User')->setupBaseUser();
        $user->username = $username;
        $user->email = $username . '-' . bin2hex(random_bytes(4)) . '@example.invalid';
        $user->user_group_id = 2;
        $user->Auth->setPassword(bin2hex(random_bytes(16)));
        $user->save();

        $userId = (int)$user->user_id;
        foreach (['xf_oc_transaction', 'xf_oc_balance', 'xf_oc_faucet'] as $table) {
            $this->db->delete($table, 'user_id = ?', [$userId]);
        }
        RequestCache::reset();

        return $userId;
    }

    protected function removeUser(string $username): void
    {
        $existing = \XF::em()->findOne('XF:User', ['username' => $username]);
        if (!$existing) {
            return;
        }
        $userId = (int)$existing->user_id;
        foreach (['xf_oc_transaction', 'xf_oc_balance', 'xf_oc_faucet'] as $table) {
            $this->db->delete($table, 'user_id = ?', [$userId]);
        }
        $existing->delete();
        RequestCache::reset();
    }
}
