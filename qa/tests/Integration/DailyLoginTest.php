<?php

declare(strict_types=1);

namespace OpenCredits\Credits\Tests\Integration;

use OpenCredits\Credits\Listener;
use OpenCredits\Credits\Service\Ledger;
use OpenCredits\Credits\Service\RequestCache;
use OpenCredits\Credits\Service\Transact;

/**
 * Daily-login eligibility, locking, claim marking and award at the existing
 * Transact entry point: ineligible members and registration day leave no
 * marker, already-claimed days pay nothing, cap-bound members retry the same
 * day, and faucet-bound members are marked claimed.
 */
class DailyLoginTest extends IntegrationTestCase
{
    protected const USERNAME = 'octest_daily';

    /** @var \XF\Db\AbstractAdapter */
    protected $db;

    protected ?Transact $transact = null;
    protected int $userId = 0;
    protected int $currencyId = 0;
    protected int $eventId = 0;

    /** @var array<string, mixed> */
    protected array $originalOptions = [];

    /** @var int[] Active daily_login events this test suppressed. */
    protected array $suppressedEventIds = [];

    /** @var int[] */
    protected array $extraCurrencyIds = [];

    /** @var int[] */
    protected array $extraEventIds = [];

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

        $this->removeThrowawayUser();
        $user = \XF::repository('XF:User')->setupBaseUser();
        $user->username = self::USERNAME;
        $user->email = 'octest-daily-' . time() . '@example.invalid';
        $user->user_group_id = 2;
        $user->register_date = Transact::dayStart() - 86400;
        $user->Auth->setPassword(bin2hex(random_bytes(16)));
        $user->save();
        $this->userId = (int)$user->user_id;
        $this->clearMemberRows();

        $this->suppressDailyEvents();
        $this->db->insert('xf_oc_event', [
            'currency_id' => $this->currencyId,
            'trigger' => Ledger::TRIGGER_DAILY_LOGIN,
            'amount' => 10.00,
            'max_per_day' => 0,
            'active' => 1,
            'send_alert' => 0,
        ]);
        $this->eventId = (int)$this->db->lastInsertId();
        RequestCache::reset();
    }

    protected function tearDown(): void
    {
        if ($this->db) {
            if ($this->transact && $this->userId) {
                $this->clearMemberRows();
            }
            if ($this->eventId) {
                $this->db->delete('xf_oc_event', 'event_id = ?', [$this->eventId]);
            }
            foreach ($this->extraEventIds as $eventId) {
                $this->db->delete('xf_oc_event', 'event_id = ?', [$eventId]);
            }
            foreach ($this->extraCurrencyIds as $currencyId) {
                foreach (['xf_oc_transaction', 'xf_oc_balance', 'xf_oc_faucet'] as $table) {
                    $this->db->query("DELETE FROM {$table} WHERE currency_id = ?", [$currencyId]);
                }
                $this->db->delete('xf_oc_currency', 'currency_id = ?', [$currencyId]);
            }
            if ($this->suppressedEventIds) {
                $in = implode(',', array_map('intval', $this->suppressedEventIds));
                $this->db->query("UPDATE xf_oc_event SET active = 1 WHERE event_id IN ({$in})");
            }
            if ($this->transact) {
                $this->removeThrowawayUser();
            }
        }
        if (isset($this->originalOptions) && $this->originalOptions && \XF::app()) {
            $options = \XF::app()->options();
            foreach ($this->originalOptions as $key => $value) {
                $options->{$key} = $value;
            }
        }
        RequestCache::reset();
    }

    public function testEligibleMemberIsAwardedOncePerDay(): void
    {
        $this->assertTrue($this->transact->awardDailyLoginIfNeeded($this->userId));
        $this->assertEqualsWithDelta(
            10.0,
            $this->transact->getBalance($this->userId, $this->currencyId),
            0.0001
        );
        $this->assertSame(1, $this->dailyRowCount());
        $this->assertSame(0, $this->claimCount());

        $this->assertFalse(
            $this->transact->awardDailyLoginIfNeeded($this->userId),
            'A second visit the same day pays nothing.'
        );
        $this->assertEqualsWithDelta(
            10.0,
            $this->transact->getBalance($this->userId, $this->currencyId),
            0.0001
        );
        $this->assertSame(1, $this->dailyRowCount());
        $this->assertSame(0, $this->claimCount());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('ineligibleStates')]
    public function testIneligibleMemberPaysNothingAndLeavesNoMarker(string $state, bool $banned): void
    {
        // Direct DB change: the module must read standing from the locked row.
        $this->db->update(
            'xf_user',
            ['user_state' => $state, 'is_banned' => $banned ? 1 : 0],
            'user_id = ?',
            [$this->userId]
        );

        $this->assertFalse(
            $this->transact->awardDailyLoginIfNeeded($this->userId),
            "user_state={$state} banned=" . ($banned ? '1' : '0') . ' must not earn'
        );
        $this->assertEqualsWithDelta(
            0.0,
            $this->transact->getBalance($this->userId, $this->currencyId),
            0.0001
        );
        $this->assertSame(0, $this->dailyRowCount());
        $this->assertSame(0, $this->claimCount(), 'An ineligible member leaves no claim marker.');
    }

    public static function ineligibleStates(): array
    {
        return [
            'banned' => ['valid', true],
            'rejected' => ['rejected', false],
            'disabled' => ['disabled', false],
        ];
    }

    public function testUnbanningLaterTheSameDayStillAwards(): void
    {
        $this->db->update('xf_user', ['is_banned' => 1], 'user_id = ?', [$this->userId]);
        $this->assertFalse($this->transact->awardDailyLoginIfNeeded($this->userId));
        $this->assertSame(0, $this->claimCount());

        $this->db->update('xf_user', ['is_banned' => 0], 'user_id = ?', [$this->userId]);
        $this->assertTrue($this->transact->awardDailyLoginIfNeeded($this->userId));
        $this->assertEqualsWithDelta(
            10.0,
            $this->transact->getBalance($this->userId, $this->currencyId),
            0.0001
        );
    }

    public function testRegistrationDayPaysNothingAndLeavesNoMarker(): void
    {
        $this->db->update(
            'xf_user',
            ['register_date' => Transact::dayStart()],
            'user_id = ?',
            [$this->userId]
        );

        $this->assertFalse($this->transact->awardDailyLoginIfNeeded($this->userId));
        $this->assertEqualsWithDelta(
            0.0,
            $this->transact->getBalance($this->userId, $this->currencyId),
            0.0001
        );
        $this->assertSame(0, $this->dailyRowCount());
        $this->assertSame(0, $this->claimCount());
    }

    public function testAlreadyClaimedDayPaysNothing(): void
    {
        $this->db->insert('xf_oc_daily_claim', [
            'user_id' => $this->userId,
            'day_start' => Transact::dayStart(),
        ]);

        $this->assertFalse($this->transact->awardDailyLoginIfNeeded($this->userId));
        $this->assertEqualsWithDelta(
            0.0,
            $this->transact->getBalance($this->userId, $this->currencyId),
            0.0001
        );
        $this->assertSame(0, $this->dailyRowCount());
        $this->assertSame(1, $this->claimCount());
    }

    public function testAlreadyAwardedDayPaysNothing(): void
    {
        $this->assertTrue($this->transact->adjust(
            $this->userId,
            $this->currencyId,
            1.0,
            Ledger::TRIGGER_DAILY_LOGIN,
            $this->userId,
            '',
            '',
            true
        ));

        $this->assertFalse($this->transact->awardDailyLoginIfNeeded($this->userId));
        $this->assertEqualsWithDelta(
            1.0,
            $this->transact->getBalance($this->userId, $this->currencyId),
            0.0001
        );
        $this->assertSame(1, $this->dailyRowCount());
        $this->assertSame(0, $this->claimCount());
    }

    public function testCapBoundMemberLeavesNoMarkerAndRetriesSameDay(): void
    {
        \XF::app()->options()->ocInflationBalanceCap = 5;
        $this->assertTrue($this->transact->adjust(
            $this->userId,
            $this->currencyId,
            5.0,
            'admin_adjust'
        ));

        $this->assertFalse($this->transact->awardDailyLoginIfNeeded($this->userId));
        $this->assertSame(0, $this->claimCount(), 'A cap-bound daily award leaves no claim marker.');
        $this->assertSame(0, $this->dailyRowCount(), 'A clamped daily award writes no ledger row.');

        $this->assertTrue($this->transact->adjust(
            $this->userId,
            $this->currencyId,
            -5.0,
            'admin_adjust'
        ));
        $this->assertTrue(
            $this->transact->awardDailyLoginIfNeeded($this->userId),
            'Freed cap headroom lets the retry award the same day.'
        );
        $this->assertEqualsWithDelta(
            5.0,
            $this->transact->getBalance($this->userId, $this->currencyId),
            0.0001
        );
        $this->assertSame(1, $this->dailyRowCount());
        $this->assertSame(0, $this->claimCount());
    }

    public function testFaucetBoundMemberIsMarkedClaimedAndRetrySkips(): void
    {
        \XF::app()->options()->ocInflationFaucetDaily = 8;
        $this->assertTrue($this->transact->adjust(
            $this->userId,
            $this->currencyId,
            8.0,
            'octest_daily_consume',
            0,
            '',
            '',
            true
        ));
        $this->assertEqualsWithDelta(
            8.0,
            $this->transact->getBalance($this->userId, $this->currencyId),
            0.0001
        );

        $this->assertFalse($this->transact->awardDailyLoginIfNeeded($this->userId));
        $this->assertSame(1, $this->claimCount(), 'A faucet-bound daily award marks the day claimed.');
        $this->assertSame(0, $this->dailyRowCount(), 'A clamped daily award writes no ledger row.');

        $this->assertFalse($this->transact->awardDailyLoginIfNeeded($this->userId));
        $this->assertSame(1, $this->claimCount(), 'The retry short-circuits on the marker.');
        $this->assertSame(0, $this->dailyRowCount());
        $this->assertEqualsWithDelta(
            8.0,
            $this->transact->getBalance($this->userId, $this->currencyId),
            0.0001
        );
    }

    public function testNoActiveDailyEventsLeavesNoMarker(): void
    {
        $this->db->update('xf_oc_event', ['active' => 0], 'event_id = ?', [$this->eventId]);
        RequestCache::reset();

        $this->assertFalse($this->transact->awardDailyLoginIfNeeded($this->userId));
        $this->assertEqualsWithDelta(
            0.0,
            $this->transact->getBalance($this->userId, $this->currencyId),
            0.0001
        );
        $this->assertSame(0, $this->dailyRowCount());
        $this->assertSame(0, $this->claimCount());
    }

    public function testSecondaryOnlyDailyEventAwardsAndLeavesNoMarker(): void
    {
        $this->db->update('xf_oc_event', ['active' => 0], 'event_id = ?', [$this->eventId]);
        $secondary = $this->createSecondaryDailyEvent(4.0);
        RequestCache::reset();

        $this->assertTrue($this->transact->awardDailyLoginIfNeeded($this->userId));
        $this->assertEqualsWithDelta(
            0.0,
            $this->transact->getBalance($this->userId, $this->currencyId),
            0.0001
        );
        $this->assertEqualsWithDelta(
            4.0,
            $this->transact->getBalance($this->userId, $secondary),
            0.0001
        );
        $this->assertSame(0, $this->claimCount());
    }

    public function testSecondaryDailyEventStillPaysWhenPrimaryFaucetIsExhausted(): void
    {
        \XF::app()->options()->ocInflationFaucetDaily = 8;
        $secondary = $this->createSecondaryDailyEvent(4.0);
        $this->assertTrue($this->transact->adjust(
            $this->userId,
            $this->currencyId,
            8.0,
            'octest_daily_consume',
            0,
            '',
            '',
            true
        ));
        RequestCache::reset();

        $this->assertTrue($this->transact->awardDailyLoginIfNeeded($this->userId));
        $this->assertEqualsWithDelta(
            4.0,
            $this->transact->getBalance($this->userId, $secondary),
            0.0001,
            'The unclamped secondary event still pays while the primary event clamps to zero.'
        );
        $this->assertSame(1, $this->dailyRowCount());
        $this->assertSame(0, $this->claimCount(), 'A successful secondary award leaves no marker.');
    }

    public function testVisitorSetupDelegatesTheAwardForLoggedInMembers(): void
    {
        $user = \XF::em()->find('XF:User', $this->userId);
        $this->assertNotNull($user);

        Listener::visitorSetup($user);
        $this->assertEqualsWithDelta(
            10.0,
            $this->transact->getBalance($this->userId, $this->currencyId),
            0.0001
        );
        $this->assertSame(1, $this->dailyRowCount());

        Listener::visitorSetup($user);
        $this->assertEqualsWithDelta(
            10.0,
            $this->transact->getBalance($this->userId, $this->currencyId),
            0.0001
        );
        $this->assertSame(1, $this->dailyRowCount());
    }

    public function testVisitorSetupLetsTheModuleSuppressRegistrationDay(): void
    {
        $this->db->update(
            'xf_user',
            ['register_date' => Transact::dayStart()],
            'user_id = ?',
            [$this->userId]
        );
        $user = \XF::em()->find('XF:User', $this->userId);
        $this->assertNotNull($user);

        Listener::visitorSetup($user);
        $this->assertEqualsWithDelta(
            0.0,
            $this->transact->getBalance($this->userId, $this->currencyId),
            0.0001
        );
        $this->assertSame(0, $this->dailyRowCount());
        $this->assertSame(0, $this->claimCount());
    }

    protected function suppressDailyEvents(): void
    {
        $this->suppressedEventIds = array_map('intval', $this->db->fetchAllColumn(
            "SELECT event_id FROM xf_oc_event WHERE `trigger` = ? AND active = 1",
            [Ledger::TRIGGER_DAILY_LOGIN]
        ));
        if ($this->suppressedEventIds) {
            $in = implode(',', array_map('intval', $this->suppressedEventIds));
            $this->db->query("UPDATE xf_oc_event SET active = 0 WHERE event_id IN ({$in})");
        }
    }

    protected function createSecondaryDailyEvent(float $amount): int
    {
        $this->db->insert('xf_oc_currency', [
            'title' => 'OC Daily Test Secondary ' . $this->userId . ' ' . count($this->extraCurrencyIds),
            'prefix' => 'D',
            'suffix' => '',
            'decimals' => 2,
            'allow_negative' => 0,
            'active' => 1,
            'is_primary' => 0,
            'visible' => 1,
        ]);
        $currencyId = (int)$this->db->lastInsertId();
        $this->extraCurrencyIds[] = $currencyId;

        $this->db->insert('xf_oc_event', [
            'currency_id' => $currencyId,
            'trigger' => Ledger::TRIGGER_DAILY_LOGIN,
            'amount' => $amount,
            'max_per_day' => 0,
            'active' => 1,
            'send_alert' => 0,
        ]);
        $this->extraEventIds[] = (int)$this->db->lastInsertId();
        return $currencyId;
    }

    protected function dailyRowCount(): int
    {
        return (int)$this->db->fetchOne(
            'SELECT COUNT(*) FROM xf_oc_transaction WHERE user_id = ? AND `trigger` = ? AND log_date >= ?',
            [$this->userId, Ledger::TRIGGER_DAILY_LOGIN, Transact::dayStart()]
        );
    }

    protected function claimCount(): int
    {
        return (int)$this->db->fetchOne(
            'SELECT COUNT(*) FROM xf_oc_daily_claim WHERE user_id = ?',
            [$this->userId]
        );
    }

    protected function clearMemberRows(): void
    {
        foreach ([
            'xf_oc_transaction',
            'xf_oc_balance',
            'xf_oc_faucet',
            'xf_oc_daily_claim',
            'xf_oc_snapshot',
        ] as $table) {
            $this->db->delete($table, 'user_id = ?', [$this->userId]);
        }
        $this->db->delete('xf_user_alert', 'alerted_user_id = ?', [$this->userId]);
        $this->db->delete('xf_user_alert', "content_type = 'user' AND content_id = ?", [$this->userId]);
    }

    private function removeThrowawayUser(): void
    {
        $existing = \XF::em()->findOne('XF:User', ['username' => self::USERNAME]);
        if ($existing) {
            try {
                $existing->delete();
            } catch (\Throwable $e) {
                $this->db->delete('xf_user', 'user_id = ?', [(int)$existing->user_id]);
            }
        }
    }
}
