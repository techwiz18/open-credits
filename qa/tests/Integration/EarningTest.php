<?php

declare(strict_types=1);

namespace OpenCredits\Credits\Tests\Integration;

use OpenCredits\Credits\Service\EarningContext;
use OpenCredits\Credits\Service\Ledger;
use OpenCredits\Credits\Service\RequestCache;
use OpenCredits\Credits\Service\Transact;

/**
 * The earning module's award entry points against the licensed dev forum:
 * standing from the locked user row, visibility and first-post facts from the
 * earning context, scope, daily caps, dedupe, clamp and alert dispatch.
 */
class EarningTest extends IntegrationTestCase
{
    protected const TRIGGER = 'octest_earn';

    /** @var \XF\Db\AbstractAdapter */
    protected $db;

    protected ?Transact $transact = null;
    protected int $userId = 0;
    protected int $currencyId = 0;

    /** @var int[] Throwaway currencies created by a test. */
    protected array $currencies = [];

    /** @var array<string, mixed> */
    protected array $originalOptions = [];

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

        $options = \XF::app()->options();
        foreach ([
            'ocInflationEnabled',
            'ocInflationBalanceCap',
            'ocInflationFaucetDaily',
            'ocInflationDemurrageRate',
            'ocInflationDemurrageDays',
            'ocSendEarnAlerts',
        ] as $key) {
            $this->originalOptions[$key] = $options->{$key} ?? null;
        }
        $options->ocInflationEnabled = true;
        $options->ocInflationBalanceCap = 0;
        $options->ocInflationFaucetDaily = 0;
        $options->ocInflationDemurrageRate = 0;
        $options->ocInflationDemurrageDays = 7;
        $options->ocSendEarnAlerts = 0;

        $this->deleteTriggerEvents();
        $this->removeThrowawayUser();
        $user = \XF::repository('XF:User')->setupBaseUser();
        $user->username = 'octest_earn';
        $user->email = 'octest-earn-' . time() . '@example.invalid';
        $user->user_group_id = 2;
        $user->Auth->setPassword(bin2hex(random_bytes(16)));
        $user->save();
        $this->userId = (int)$user->user_id;

        // Creating the member fires its own register award; clear it so each
        // test starts from a zero balance with an empty faucet and inbox.
        $this->clearMemberRows();

        $this->db->insert('xf_oc_event', [
            'currency_id' => $this->currencyId,
            'trigger' => self::TRIGGER,
            'amount' => 10.00,
            'max_per_day' => 0,
            'active' => 1,
            'send_alert' => 0,
        ]);
        RequestCache::reset();
    }

    protected function tearDown(): void
    {
        if ($this->db && $this->userId) {
            $this->clearMemberRows();
            $this->deleteTriggerEvents();
        }
        if ($this->db && $this->currencies) {
            $in = implode(',', array_map('intval', $this->currencies));
            $this->db->query("DELETE FROM xf_oc_currency WHERE currency_id IN ({$in})");
            $this->currencies = [];
            \XF::em()->clearEntityCache();
        }
        $options = \XF::app()->options();
        foreach ($this->originalOptions as $key => $value) {
            $options->{$key} = $value;
        }
        $this->removeThrowawayUser();
        RequestCache::reset();
    }

    public function testAwardEnforcesStandingFromTheLockedUserRow(): void
    {
        // A direct DB change leaves the request's identity-map User entity
        // stale; the award path must still see the locked row's state.
        $this->db->update('xf_user', ['is_banned' => 1], 'user_id = ?', [$this->userId]);

        $this->assertFalse(
            $this->transact->awardByTrigger(self::TRIGGER, $this->userId),
            'A banned locked row must not earn even when the cached entity looks valid'
        );
        $this->assertEqualsWithDelta(
            0.0,
            $this->transact->getBalance($this->userId, $this->currencyId),
            0.0001
        );
    }

    public function testContextEntryDefaultsToVisibleNotFirstPost(): void
    {
        $context = new EarningContext(self::TRIGGER, $this->userId);
        $this->assertTrue($context->isVisible);
        $this->assertFalse($context->isFirstPost);

        $this->assertTrue($this->transact->award($context));
        $this->assertEqualsWithDelta(
            10.0,
            $this->transact->getBalance($this->userId, $this->currencyId),
            0.0001
        );
        $this->assertSame(1, $this->awardRowCount());
    }

    public function testHiddenAndFirstPostContextsEarnNothing(): void
    {
        $this->assertFalse(
            $this->transact->award(new EarningContext(self::TRIGGER, $this->userId, isVisible: false))
        );
        $this->assertFalse(
            $this->transact->award(new EarningContext(self::TRIGGER, $this->userId, isFirstPost: true))
        );
        $this->assertEqualsWithDelta(
            0.0,
            $this->transact->getBalance($this->userId, $this->currencyId),
            0.0001
        );
        $this->assertSame(0, $this->awardRowCount());
    }

    public function testForumScopeUsesContextNode(): void
    {
        $this->updateEvent(['forum_ids' => '77']);

        $this->assertFalse(
            $this->transact->award(new EarningContext(self::TRIGGER, $this->userId, nodeId: 9)),
            'A forum-scoped event refuses a different node.'
        );
        $this->assertTrue(
            $this->transact->awardByTrigger(self::TRIGGER, $this->userId, 0, '', 77),
            'A forum-scoped event pays its matching node through the direct entry.'
        );
        $this->assertEqualsWithDelta(
            10.0,
            $this->transact->getBalance($this->userId, $this->currencyId),
            0.0001
        );
    }

    public function testGroupScopeUsesEarnerGroupsOrExplicitContextGroups(): void
    {
        $this->updateEvent(['usergroup_ids' => '[3]']);

        $this->assertFalse(
            $this->transact->awardByTrigger(self::TRIGGER, $this->userId),
            'The member is only in group 2, so the group-scoped event refuses.'
        );
        $this->assertTrue(
            $this->transact->award(new EarningContext(self::TRIGGER, $this->userId, userGroupIds: [3])),
            'Explicit context groups satisfy the same scope.'
        );
        $this->assertEqualsWithDelta(
            10.0,
            $this->transact->getBalance($this->userId, $this->currencyId),
            0.0001
        );
    }

    public function testDailyCapAppliesAcrossBothEntryPoints(): void
    {
        $this->updateEvent(['max_per_day' => 1]);

        $this->assertTrue($this->transact->award(new EarningContext(self::TRIGGER, $this->userId)));
        $this->assertFalse(
            $this->transact->awardByTrigger(self::TRIGGER, $this->userId),
            'The daily cap shared by both entries refuses the second award.'
        );
        $this->assertEqualsWithDelta(
            10.0,
            $this->transact->getBalance($this->userId, $this->currencyId),
            0.0001
        );
        $this->assertSame(1, $this->awardRowCount());
    }

    public function testDedupeKeyPaysOnceAcrossBothEntryPoints(): void
    {
        $context = new EarningContext(
            self::TRIGGER,
            $this->userId,
            42,
            'post',
            0,
            [],
            'reaction:5'
        );

        $this->assertTrue($this->transact->award($context));
        $this->assertFalse(
            $this->transact->awardByTrigger(self::TRIGGER, $this->userId, 42, 'post', 0, [], 'reaction:5'),
            'The same dedupe key refuses the repeat award.'
        );
        $this->assertEqualsWithDelta(
            10.0,
            $this->transact->getBalance($this->userId, $this->currencyId),
            0.0001
        );

        $this->assertTrue(
            $this->transact->awardByTrigger(self::TRIGGER, $this->userId, 42, 'post', 0, [], 'reaction:6'),
            'A different dedupe key pays again.'
        );
        $this->assertEqualsWithDelta(
            20.0,
            $this->transact->getBalance($this->userId, $this->currencyId),
            0.0001
        );
    }

    public function testContextAwardIsClampedByCapAndFaucet(): void
    {
        $options = \XF::app()->options();
        $options->ocInflationBalanceCap = 4;

        $this->assertTrue($this->transact->award(new EarningContext(self::TRIGGER, $this->userId)));
        $this->assertEqualsWithDelta(
            4.0,
            $this->transact->getBalance($this->userId, $this->currencyId),
            0.0001,
            'The balance cap trims the award to 4.'
        );
        $this->assertFalse(
            $this->transact->award(new EarningContext(self::TRIGGER, $this->userId)),
            'At the cap no further award is credited.'
        );

        $options->ocInflationBalanceCap = 0;
        $options->ocInflationFaucetDaily = 5;
        $this->assertTrue(
            $this->transact->award(new EarningContext(self::TRIGGER, $this->userId)),
            'The faucet has 1 left after the morning award.'
        );
        $this->assertEqualsWithDelta(
            5.0,
            $this->transact->getBalance($this->userId, $this->currencyId),
            0.0001
        );
        $this->assertFalse(
            $this->transact->award(new EarningContext(self::TRIGGER, $this->userId)),
            'An exhausted faucet clamps the next award to zero.'
        );
    }

    public function testAwardAlertCarriesCreditedAmountAndCurrencyMetadata(): void
    {
        $options = \XF::app()->options();
        $options->ocSendEarnAlerts = 1;
        $options->ocInflationBalanceCap = 4;
        $this->updateEvent(['send_alert' => 1]);

        $this->assertTrue($this->transact->award(new EarningContext(self::TRIGGER, $this->userId)));

        $alerts = $this->alertRows();
        $this->assertCount(1, $alerts, 'A flagged award sends one alert when alerts are enabled.');
        $alert = $alerts[0];
        $this->assertSame('user', $alert['content_type']);
        $this->assertSame($this->userId, (int)$alert['content_id']);
        $this->assertSame($this->userId, (int)$alert['alerted_user_id']);
        $this->assertSame(0, (int)$alert['user_id'], 'Award alerts have no sender.');
        $this->assertSame('', $alert['username']);
        $this->assertSame('oc_earn', $alert['action']);
        $this->assertSame('OpenCredits/Credits', $alert['depends_on_addon_id']);

        $currency = $this->db->fetchRow(
            'SELECT title, prefix, suffix, decimals FROM xf_oc_currency WHERE currency_id = ?',
            [$this->currencyId]
        );
        $extra = json_decode((string)$alert['extra_data'], true);
        $this->assertEqualsWithDelta(
            4.0,
            (float)$extra['amount'],
            0.0001,
            'The alert reports the clamped, credited amount, not the event amount.'
        );
        $this->assertSame($this->currencyId, (int)$extra['currency_id']);
        $this->assertSame((string)$currency['title'], $extra['currency_title']);
        $this->assertSame((string)$currency['prefix'], $extra['prefix']);
        $this->assertSame((string)$currency['suffix'], $extra['suffix']);
        $this->assertSame((int)$currency['decimals'], (int)$extra['decimals']);
        $this->assertSame(Ledger::label(self::TRIGGER), $extra['reason']);
    }

    public function testAwardAlertRespectsGlobalOptionAndEventFlag(): void
    {
        $options = \XF::app()->options();
        $options->ocSendEarnAlerts = 0;
        $this->updateEvent(['send_alert' => 1]);

        $this->assertTrue($this->transact->award(new EarningContext(self::TRIGGER, $this->userId)));
        $this->assertSame([], $this->alertRows(), 'The global option suppresses award alerts.');

        $options->ocSendEarnAlerts = 1;
        $this->updateEvent(['send_alert' => 0]);

        $this->assertTrue($this->transact->awardByTrigger(self::TRIGGER, $this->userId));
        $this->assertSame([], $this->alertRows(), 'The event send_alert flag gates the alert.');
    }

    public function testAwardAlertRoundsCreditedAmountToCurrencyDecimals(): void
    {
        $options = \XF::app()->options();
        $options->ocSendEarnAlerts = 1;
        $currencyId = $this->createCurrency('OC Award Alert', 'A', 'z', 0);
        $trigger = self::TRIGGER . '_round';
        $this->db->insert('xf_oc_event', [
            'currency_id' => $currencyId,
            'trigger' => $trigger,
            'amount' => 10.6,
            'max_per_day' => 0,
            'active' => 1,
            'send_alert' => 1,
        ]);
        RequestCache::reset();

        $this->assertTrue($this->transact->awardByTrigger($trigger, $this->userId));

        $alerts = $this->alertRows();
        $this->assertCount(1, $alerts);
        $alert = $alerts[0];
        $this->assertSame(0, (int)$alert['user_id']);
        $this->assertSame('', $alert['username']);
        $extra = json_decode((string)$alert['extra_data'], true);
        $this->assertSame(
            ['amount', 'currency_id', 'currency_title', 'prefix', 'suffix', 'decimals', 'reason'],
            array_keys($extra)
        );
        $this->assertEqualsWithDelta(11.0, (float)$extra['amount'], 0.0001);
        $this->assertSame($currencyId, (int)$extra['currency_id']);
        $this->assertSame('OC Award Alert', $extra['currency_title']);
        $this->assertSame('A', $extra['prefix']);
        $this->assertSame('z', $extra['suffix']);
        $this->assertSame(0, (int)$extra['decimals']);
        $this->assertSame(Ledger::label($trigger), $extra['reason']);
    }

    public function testPrivilegedAdjustStillIgnoresStanding(): void
    {
        $user = \XF::em()->find('XF:User', $this->userId);
        $user->set('user_state', 'rejected');
        $user->save();

        $this->assertFalse($this->transact->awardByTrigger(self::TRIGGER, $this->userId));
        $this->assertTrue(
            $this->transact->adjust($this->userId, $this->currencyId, 5.0, 'admin_adjust'),
            'A privileged non-award adjustment keeps its current behavior.'
        );
        $this->assertEqualsWithDelta(
            5.0,
            $this->transact->getBalance($this->userId, $this->currencyId),
            0.0001
        );
    }

    protected function updateEvent(array $fields): void
    {
        $this->db->update(
            'xf_oc_event',
            $fields,
            '`trigger` = ? AND currency_id = ?',
            [self::TRIGGER, $this->currencyId]
        );
        RequestCache::reset();
    }

    protected function awardRowCount(): int
    {
        return (int)$this->db->fetchOne(
            'SELECT COUNT(*) FROM xf_oc_transaction WHERE user_id = ? AND currency_id = ? AND `trigger` = ?',
            [$this->userId, $this->currencyId, self::TRIGGER]
        );
    }

    /** @return array<int, array<string, mixed>> */
    protected function alertRows(): array
    {
        return $this->db->fetchAll(
            "SELECT * FROM xf_user_alert WHERE alerted_user_id = ? AND action = 'oc_earn' ORDER BY alert_id",
            [$this->userId]
        );
    }

    protected function clearMemberRows(): void
    {
        $this->db->query('DELETE FROM xf_oc_transaction WHERE user_id = ?', [$this->userId]);
        $this->db->query('DELETE FROM xf_oc_faucet WHERE user_id = ?', [$this->userId]);
        $this->db->query('DELETE FROM xf_oc_balance WHERE user_id = ?', [$this->userId]);
        $this->db->query('DELETE FROM xf_oc_daily_claim WHERE user_id = ?', [$this->userId]);
        $this->db->query('DELETE FROM xf_user_alert WHERE alerted_user_id = ?', [$this->userId]);
        $this->db->query(
            "DELETE FROM xf_user_alert WHERE content_type = 'user' AND content_id = ?",
            [$this->userId]
        );
    }

    protected function deleteTriggerEvents(): void
    {
        $this->db->query(
            'DELETE FROM xf_oc_event WHERE `trigger` LIKE ?',
            ['octest_earn%']
        );
    }

    protected function createCurrency(string $title, string $prefix, string $suffix, int $decimals): int
    {
        $this->db->insert('xf_oc_currency', [
            'title' => $title,
            'prefix' => $prefix,
            'suffix' => $suffix,
            'decimals' => $decimals,
            'allow_negative' => 0,
            'active' => 1,
            'is_primary' => 0,
            'visible' => 1,
        ]);
        $currencyId = (int)$this->db->lastInsertId();
        $this->currencies[] = $currencyId;
        \XF::em()->clearEntityCache();

        return $currencyId;
    }

    private function removeThrowawayUser(): void
    {
        $existing = \XF::em()->findOne('XF:User', ['username' => 'octest_earn']);
        if ($existing) {
            $existing->delete();
        }
    }
}
