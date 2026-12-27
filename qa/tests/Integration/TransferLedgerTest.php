<?php

declare(strict_types=1);

namespace OpenCredits\Credits\Tests\Integration;

use OpenCredits\Credits\Service\RequestCache;
use OpenCredits\Credits\Service\Transact;

/**
 * Transfers through the LedgerWrite seam: both balances and both ledger rows
 * commit together, each row carrying the counterparty as content_id, and the
 * refusals (self-transfer, non-positive or zero-rounded amounts, inactive
 * currency, insufficient funds) move nothing.
 */
class TransferLedgerTest extends IntegrationTestCase
{
    protected const TRIGGER = 'transfer';

    /** @var \XF\Db\AbstractAdapter */
    protected $db;

    /** @var Transact */
    protected $transact;

    protected int $currencyId = 0;
    protected int $senderId = 0;
    protected int $receiverId = 0;

    /** @var int[] Throwaway currencies created by a test. */
    protected array $currencies = [];

    /** @var mixed */
    protected $originalAlertOption;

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
        $this->originalAlertOption = $options->ocSendEarnAlerts ?? null;
        $options->ocSendEarnAlerts = 0;

        $this->removeThrowawayUsers();
        $this->senderId = $this->createUser('octest_transfer_sender');
        $this->receiverId = $this->createUser('octest_transfer_receiver');
        $this->seedBalance($this->senderId, $this->currencyId, 100.0);
    }

    protected function tearDown(): void
    {
        foreach ([$this->senderId, $this->receiverId] as $userId) {
            if ($userId > 0) {
                $this->db->delete('xf_oc_transaction', 'user_id = ?', [$userId]);
                $this->db->delete('xf_user_alert', 'alerted_user_id = ?', [$userId]);
                $this->db->query(
                    "DELETE FROM xf_user_alert WHERE content_type = 'user' AND content_id = ?",
                    [$userId]
                );
            }
        }
        if ($this->currencies) {
            $in = implode(',', array_map('intval', $this->currencies));
            foreach (['xf_oc_transaction', 'xf_oc_balance', 'xf_oc_faucet'] as $table) {
                $this->db->query("DELETE FROM {$table} WHERE currency_id IN ({$in})");
            }
            $this->db->query("DELETE FROM xf_oc_currency WHERE currency_id IN ({$in})");
            $this->currencies = [];
        }
        \XF::app()->options()->ocSendEarnAlerts = $this->originalAlertOption;
        $this->removeThrowawayUsers();
    }

    public function testTransferWritesBothLedgerRowsWithCounterpartyIds(): void
    {
        $this->assertTrue(
            $this->transact->transfer($this->senderId, $this->receiverId, 12.5, $this->currencyId)
        );

        $this->assertEqualsWithDelta(87.5, $this->transact->getBalance($this->senderId, $this->currencyId), 0.0001);
        $this->assertEqualsWithDelta(12.5, $this->transact->getBalance($this->receiverId, $this->currencyId), 0.0001);

        $rows = $this->db->fetchAll(
            'SELECT user_id, currency_id, amount, `trigger`, content_type, content_id, note'
            . ' FROM xf_oc_transaction WHERE user_id IN (?, ?) AND `trigger` = ?'
            . ' ORDER BY transaction_id',
            [$this->senderId, $this->receiverId, self::TRIGGER]
        );
        $this->assertCount(2, $rows);
        $this->assertSame($this->senderId, (int)$rows[0]['user_id']);
        $this->assertEqualsWithDelta(-12.5, (float)$rows[0]['amount'], 0.0001);
        $this->assertSame($this->receiverId, (int)$rows[0]['content_id']);
        $this->assertSame('', (string)$rows[0]['content_type']);
        $this->assertSame('', (string)$rows[0]['note']);
        $this->assertSame($this->receiverId, (int)$rows[1]['user_id']);
        $this->assertEqualsWithDelta(12.5, (float)$rows[1]['amount'], 0.0001);
        $this->assertSame($this->senderId, (int)$rows[1]['content_id']);
    }

    public function testTransferRefusesSelfNonPositiveAndInsufficientTransfers(): void
    {
        $attempts = [
            'self' => [$this->senderId, $this->senderId, 5.0],
            'zero' => [$this->senderId, $this->receiverId, 0.0],
            'negative' => [$this->senderId, $this->receiverId, -5.0],
            'overdraft' => [$this->senderId, $this->receiverId, 100.01],
        ];
        foreach ($attempts as $label => [$from, $to, $amount]) {
            $this->assertFalse(
                $this->transact->transfer($from, $to, $amount, $this->currencyId),
                "{$label} transfer must be refused"
            );
        }

        $this->assertEqualsWithDelta(100.0, $this->transact->getBalance($this->senderId, $this->currencyId), 0.0001);
        $this->assertEqualsWithDelta(0.0, $this->transact->getBalance($this->receiverId, $this->currencyId), 0.0001);
        $this->assertSame(0, $this->transferRows());
    }

    public function testTransferRefusesAmountThatRoundsToZero(): void
    {
        $currency = $this->createCurrency('OC Transfer Test Zero', 0, true);
        $this->seedBalance($this->senderId, $currency, 10.0);

        $this->assertFalse($this->transact->transfer($this->senderId, $this->receiverId, 0.4, $currency));
        $this->assertEqualsWithDelta(10.0, $this->transact->getBalance($this->senderId, $currency), 0.0001);
        $this->assertEqualsWithDelta(0.0, $this->transact->getBalance($this->receiverId, $currency), 0.0001);
        $this->assertSame(0, $this->transferRows());
    }

    public function testTransferRefusesInactiveCurrency(): void
    {
        $currency = $this->createCurrency('OC Transfer Test Inactive', 2, false);

        $this->assertFalse($this->transact->transfer($this->senderId, $this->receiverId, 5.0, $currency));
        $this->assertEqualsWithDelta(100.0, $this->transact->getBalance($this->senderId, $this->currencyId), 0.0001);
        $this->assertSame(0, $this->transferRows());
    }

    public function testTransferAlertCarriesAmountCurrencySenderAndReason(): void
    {
        \XF::app()->options()->ocSendEarnAlerts = 1;
        $sender = \XF::em()->find('XF:User', $this->senderId);

        $this->assertTrue(
            $this->transact->transfer($this->senderId, $this->receiverId, 12.5, $this->currencyId)
        );

        $alerts = $this->alertRows($this->receiverId);
        $this->assertCount(1, $alerts);
        $alert = $alerts[0];
        $this->assertSame('user', $alert['content_type']);
        $this->assertSame($this->receiverId, (int)$alert['content_id']);
        $this->assertSame($this->receiverId, (int)$alert['alerted_user_id']);
        $this->assertSame($this->senderId, (int)$alert['user_id']);
        $this->assertSame((string)$sender->username, $alert['username']);
        $this->assertSame('oc_earn', $alert['action']);
        $this->assertSame('OpenCredits/Credits', $alert['depends_on_addon_id']);

        $currency = $this->db->fetchRow(
            'SELECT title, prefix, suffix, decimals FROM xf_oc_currency WHERE currency_id = ?',
            [$this->currencyId]
        );
        $extra = json_decode((string)$alert['extra_data'], true);
        $this->assertSame(
            ['amount', 'currency_id', 'currency_title', 'prefix', 'suffix', 'decimals', 'reason'],
            array_keys($extra)
        );
        $this->assertEqualsWithDelta(12.5, (float)$extra['amount'], 0.0001);
        $this->assertSame($this->currencyId, (int)$extra['currency_id']);
        $this->assertSame((string)$currency['title'], $extra['currency_title']);
        $this->assertSame((string)$currency['prefix'], $extra['prefix']);
        $this->assertSame((string)$currency['suffix'], $extra['suffix']);
        $this->assertSame((int)$currency['decimals'], (int)$extra['decimals']);
        $this->assertSame('Transfer from ' . $sender->username, $extra['reason']);
    }

    public function testTransferAlertRoundsToCurrencyDecimalsAndKeepsMetadata(): void
    {
        $currency = $this->createCurrency('OC Transfer Alert', 0, true, 'T', 'c');
        $this->seedBalance($this->senderId, $currency, 100.0);
        \XF::app()->options()->ocSendEarnAlerts = 1;

        $this->assertTrue(
            $this->transact->transfer($this->senderId, $this->receiverId, 12.6, $currency)
        );

        $alerts = $this->alertRows($this->receiverId);
        $this->assertCount(1, $alerts);
        $extra = json_decode((string)$alerts[0]['extra_data'], true);
        $this->assertEqualsWithDelta(13.0, (float)$extra['amount'], 0.0001);
        $this->assertSame($currency, (int)$extra['currency_id']);
        $this->assertSame('OC Transfer Alert', $extra['currency_title']);
        $this->assertSame('T', $extra['prefix']);
        $this->assertSame('c', $extra['suffix']);
        $this->assertSame(0, (int)$extra['decimals']);
        $this->assertSame('Transfer from octest_transfer_sender', $extra['reason']);
    }

    public function testTransferAlertRespectsGlobalOption(): void
    {
        \XF::app()->options()->ocSendEarnAlerts = 0;
        $this->assertTrue(
            $this->transact->transfer($this->senderId, $this->receiverId, 12.5, $this->currencyId)
        );
        $this->assertSame([], $this->alertRows($this->receiverId), 'The global option suppresses transfer alerts.');

        \XF::app()->options()->ocSendEarnAlerts = 1;
        $this->assertTrue(
            $this->transact->transfer($this->senderId, $this->receiverId, 5.0, $this->currencyId)
        );
        $this->assertCount(1, $this->alertRows($this->receiverId));
    }

    /** @return array<int, array<string, mixed>> */
    protected function alertRows(int $userId): array
    {
        return $this->db->fetchAll(
            "SELECT * FROM xf_user_alert WHERE alerted_user_id = ? AND action = 'oc_earn' ORDER BY alert_id",
            [$userId]
        );
    }

    protected function transferRows(): int
    {
        return (int)$this->db->fetchOne(
            'SELECT COUNT(*) FROM xf_oc_transaction WHERE user_id IN (?, ?) AND `trigger` = ?',
            [$this->senderId, $this->receiverId, self::TRIGGER]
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
        // The register award fires on insert; clear it so the test starts
        // from a zero balance.
        $this->db->delete('xf_oc_transaction', 'user_id = ?', [$userId]);
        $this->db->delete('xf_oc_balance', 'user_id = ?', [$userId]);
        $this->db->delete('xf_oc_faucet', 'user_id = ?', [$userId]);
        RequestCache::reset();

        return $userId;
    }

    protected function seedBalance(int $userId, int $currencyId, float $amount): void
    {
        $this->assertTrue($this->transact->adjust($userId, $currencyId, $amount, 'octest_transfer_seed'));
    }

    protected function createCurrency(
        string $title,
        int $decimals,
        bool $active,
        string $prefix = 'T',
        string $suffix = ''
    ): int {
        $this->db->insert('xf_oc_currency', [
            'title' => $title,
            'prefix' => $prefix,
            'suffix' => $suffix,
            'decimals' => $decimals,
            'allow_negative' => 0,
            'active' => $active ? 1 : 0,
            'is_primary' => 0,
            'visible' => 1,
        ]);
        $currencyId = (int)$this->db->lastInsertId();
        $this->currencies[] = $currencyId;
        \XF::em()->clearEntityCache();

        return $currencyId;
    }

    protected function removeThrowawayUsers(): void
    {
        foreach (['octest_transfer_sender', 'octest_transfer_receiver'] as $username) {
            $existing = \XF::em()->findOne('XF:User', ['username' => $username]);
            if ($existing) {
                $existing->delete();
            }
        }
        RequestCache::reset();
    }
}
