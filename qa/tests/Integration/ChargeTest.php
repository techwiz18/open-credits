<?php

declare(strict_types=1);

namespace OpenCredits\Credits\Tests\Integration;

use OpenCredits\Credits\Service\RequestCache;
use OpenCredits\Credits\Service\Transact;

/**
 * DB-backed proof for the [charge] BBCode service (#5): a charge moves the
 * amount from the reader to the author, records a single payment, refuses
 * overdrafts, and is idempotent per content (even if the price changes).
 *
 * Runs against the licensed dev forum (see tests/README.md); skips without
 * OC_XF_ROOT. Uses two real members (the service locks xf_user rows) and a
 * synthetic content id, then removes every row it wrote and rebuilds.
 */
class ChargeTest extends IntegrationTestCase
{
    protected const CONTENT_ID = 900000001;
    protected const CONTENT_TYPE = 'post';
    protected const SEED_TRIGGER = 'octest_charge_seed';

    /** @var \XF\Db\AbstractAdapter */
    protected $db;

    /** @var Transact */
    protected $transact;

    protected int $currencyId = 0;
    protected int $payerId = 0;
    protected int $authorId = 0;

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

        $userIds = $this->db->fetchAllColumn(
            "SELECT user_id FROM xf_user WHERE user_state = 'valid' ORDER BY user_id LIMIT 2"
        );
        if (count($userIds) < 2) {
            $this->markTestSkipped('Need at least two valid members to run the charge test.');
        }
        $this->payerId = (int)$userIds[0];
        $this->authorId = (int)$userIds[1];

        $this->cleanup();
        $this->transact->rebuildAllBalancesFully();
        // Fund the payer with a seeded ledger row so the test is independent
        // of existing balances; cleanup removes it again.
        $this->transact->adjust(
            $this->payerId,
            $this->currencyId,
            100.00,
            self::SEED_TRIGGER,
            self::CONTENT_ID,
            'octest charge seed'
        );
    }

    protected function tearDown(): void
    {
        if (!$this->payerId) {
            return;
        }
        $this->cleanup();
        $this->transact->rebuildAllBalancesFully();
    }

    public function testChargeMovesFundsAndRecordsPayment(): void
    {
        $payerBefore = $this->transact->getBalance($this->payerId, $this->currencyId);
        $authorBefore = $this->transact->getBalance($this->authorId, $this->currencyId);

        $result = $this->transact->chargeForContent(
            $this->payerId,
            $this->authorId,
            $this->currencyId,
            10.00,
            self::CONTENT_TYPE,
            self::CONTENT_ID
        );

        $this->assertSame('ok', $result);
        $this->assertEqualsWithDelta($payerBefore - 10.00, $this->transact->getBalance($this->payerId, $this->currencyId), 0.0001);
        $this->assertEqualsWithDelta($authorBefore + 10.00, $this->transact->getBalance($this->authorId, $this->currencyId), 0.0001);

        $this->assertTrue(
            $this->transact->hasPaidForContent($this->payerId, self::CONTENT_TYPE, self::CONTENT_ID, $this->currencyId)
        );
    }

    public function testChargeWritesBothLedgerLegsThroughLedgerWrite(): void
    {
        $result = $this->transact->chargeForContent(
            $this->payerId,
            $this->authorId,
            $this->currencyId,
            10.00,
            self::CONTENT_TYPE,
            self::CONTENT_ID
        );

        $this->assertSame('ok', $result);
        $rows = $this->db->fetchAll(
            'SELECT user_id, currency_id, amount, note FROM xf_oc_transaction'
            . ' WHERE content_type = ? AND content_id = ? AND `trigger` = ? ORDER BY transaction_id',
            [self::CONTENT_TYPE, self::CONTENT_ID, 'charge']
        );
        $this->assertCount(2, $rows, 'One purchase writes exactly two ledger legs');
        $this->assertSame($this->payerId, (int)$rows[0]['user_id']);
        $this->assertSame($this->currencyId, (int)$rows[0]['currency_id']);
        $this->assertEqualsWithDelta(-10.0, (float)$rows[0]['amount'], 0.0001);
        $this->assertSame('Charge: post #' . self::CONTENT_ID, $rows[0]['note']);
        $this->assertSame($this->authorId, (int)$rows[1]['user_id']);
        $this->assertSame($this->currencyId, (int)$rows[1]['currency_id']);
        $this->assertEqualsWithDelta(10.0, (float)$rows[1]['amount'], 0.0001);
        $this->assertSame('Charge: post #' . self::CONTENT_ID, $rows[1]['note']);
    }

    public function testInactiveCurrencyPurchaseWritesNothing(): void
    {
        $originalActive = (int)$this->db->fetchOne(
            'SELECT active FROM xf_oc_currency WHERE currency_id = ?',
            [$this->currencyId]
        );
        $payerBefore = $this->transact->getBalance($this->payerId, $this->currencyId);
        $authorBefore = $this->transact->getBalance($this->authorId, $this->currencyId);
        $this->db->update('xf_oc_currency', ['active' => 0], 'currency_id = ?', [$this->currencyId]);
        RequestCache::reset();
        try {
            $result = $this->transact->chargeForContent(
                $this->payerId,
                $this->authorId,
                $this->currencyId,
                10.00,
                self::CONTENT_TYPE,
                self::CONTENT_ID
            );

            $this->assertSame('invalid', $result);
            $this->assertSame(
                0,
                (int)$this->db->fetchOne(
                    'SELECT COUNT(*) FROM xf_oc_charge WHERE content_type = ? AND content_id = ?',
                    [self::CONTENT_TYPE, self::CONTENT_ID]
                ),
                'A failed commit writes no charge row'
            );
            $this->assertSame(
                0,
                (int)$this->db->fetchOne(
                    'SELECT COUNT(*) FROM xf_oc_transaction WHERE content_type = ? AND content_id = ? AND `trigger` = ?',
                    [self::CONTENT_TYPE, self::CONTENT_ID, 'charge']
                ),
                'A failed commit writes no ledger rows'
            );
            $this->assertEqualsWithDelta($payerBefore, $this->transact->getBalance($this->payerId, $this->currencyId), 0.0001);
            $this->assertEqualsWithDelta($authorBefore, $this->transact->getBalance($this->authorId, $this->currencyId), 0.0001);
        } finally {
            $this->db->update('xf_oc_currency', ['active' => $originalActive], 'currency_id = ?', [$this->currencyId]);
            RequestCache::reset();
        }
    }

    public function testChargeIsIdempotent(): void
    {
        $first = $this->transact->chargeForContent(
            $this->payerId,
            $this->authorId,
            $this->currencyId,
            10.00,
            self::CONTENT_TYPE,
            self::CONTENT_ID
        );
        $this->assertSame('ok', $first);

        $payerAfterFirst = $this->transact->getBalance($this->payerId, $this->currencyId);
        $second = $this->transact->chargeForContent(
            $this->payerId,
            $this->authorId,
            $this->currencyId,
            10.00,
            self::CONTENT_TYPE,
            self::CONTENT_ID
        );

        $this->assertSame('already_paid', $second);
        $this->assertEqualsWithDelta($payerAfterFirst, $this->transact->getBalance($this->payerId, $this->currencyId), 0.0001);

        // A price change must not re-charge or re-lock an existing buyer.
        $third = $this->transact->chargeForContent(
            $this->payerId,
            $this->authorId,
            $this->currencyId,
            25.00,
            self::CONTENT_TYPE,
            self::CONTENT_ID
        );
        $this->assertSame('already_paid', $third);
        $this->assertEqualsWithDelta($payerAfterFirst, $this->transact->getBalance($this->payerId, $this->currencyId), 0.0001);
    }

    public function testChargeRefusesOverdraft(): void
    {
        $result = $this->transact->chargeForContent(
            $this->payerId,
            $this->authorId,
            $this->currencyId,
            100000.00,
            self::CONTENT_TYPE,
            self::CONTENT_ID
        );

        $this->assertSame('no_funds', $result);
        $this->assertFalse(
            $this->transact->hasPaidForContent($this->payerId, self::CONTENT_TYPE, self::CONTENT_ID, $this->currencyId)
        );
        $this->assertSame(
            0,
            (int)$this->db->fetchOne(
                'SELECT COUNT(*) FROM xf_oc_transaction WHERE content_type = ? AND content_id = ? AND `trigger` = ?',
                [self::CONTENT_TYPE, self::CONTENT_ID, 'charge']
            ),
            'A refused charge writes no ledger rows'
        );
    }

    public function testSelfChargeIsFree(): void
    {
        $result = $this->transact->chargeForContent(
            $this->payerId,
            $this->payerId,
            $this->currencyId,
            10.00,
            self::CONTENT_TYPE,
            self::CONTENT_ID
        );

        $this->assertSame('self', $result);
    }

    private function cleanup(): void
    {
        $this->db->delete('xf_oc_charge', 'content_type = ? AND content_id = ?', [
            self::CONTENT_TYPE,
            self::CONTENT_ID,
        ]);
        $this->db->delete(
            'xf_oc_transaction',
            'content_id = ? AND `trigger` IN (?, ?)',
            [self::CONTENT_ID, 'charge', self::SEED_TRIGGER]
        );
    }
}
