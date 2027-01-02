<?php

declare(strict_types=1);

namespace OpenCredits\Credits\Tests\Integration;

use OpenCredits\Credits\Entity\Currency;
use OpenCredits\Credits\Service\Transact;
use XF\PrintableException;

/**
 * The currency lifecycle rules belong to the entity, so every save and delete
 * obeys them without going through the admin controller.
 */
class CurrencyLifecycleTest extends IntegrationTestCase
{
    private const TITLE = 'OC Lifecycle Test';

    /** @var \XF\Db\AbstractAdapter */
    protected $db;

    /** @var Transact */
    protected $transact;

    protected int $userId = 0;
    protected int $originalPrimary = 0;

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
        $this->cleanup();

        $this->originalPrimary = (int)$this->db->fetchOne(
            'SELECT currency_id FROM xf_oc_currency WHERE is_primary = 1 LIMIT 1'
        );
        $this->userId = (int)$this->db->fetchOne(
            "SELECT user_id FROM xf_user WHERE user_state = 'valid' ORDER BY user_id LIMIT 1"
        );
        if (!$this->originalPrimary || !$this->userId) {
            $this->markTestSkipped('No primary currency and valid member to test.');
        }
    }

    protected function tearDown(): void
    {
        if (!$this->db) {
            return;
        }
        if ($this->originalPrimary) {
            $this->db->query(
                'UPDATE xf_oc_currency SET is_primary = (currency_id = ?)',
                $this->originalPrimary
            );
        }
        $this->cleanup();
        $this->transact->requestCache()->invalidate();
        // A switch rewrites every member's mirror, so put them all back.
        $this->transact->ledgerWrite()->recopyPrimaryMirror();
    }

    public function testLoweringPrecisionOverFractionalBalancesIsRefused(): void
    {
        $currency = $this->createCurrency();
        $this->insertBalance($currency->currency_id, 10.55);

        $currency->decimals = 1;

        $this->assertSaveRefused($currency, 'ocadm_currency_precision_x');
        $this->assertSame(2, (int)$this->column($currency->currency_id, 'decimals'));
    }

    public function testLoweringPrecisionThatRoundsNothingSaves(): void
    {
        $currency = $this->createCurrency();
        $this->insertBalance($currency->currency_id, 10.50);

        $currency->decimals = 1;
        $currency->save();

        $this->assertSame(1, (int)$this->column($currency->currency_id, 'decimals'));
    }

    public function testPrecisionBeyondTheStoredScaleIsRefused(): void
    {
        $currency = $this->createCurrency();
        $currency->decimals = 3;

        $this->assertFalse($currency->preSave());
        $this->assertArrayHasKey('decimals', $currency->getErrors());
    }

    /**
     * @dataProvider hiddenPrimaryProvider
     */
    public function testPrimaryMustBeActiveAndVisible(string $flag): void
    {
        $currency = $this->createCurrency();
        $currency->is_primary = true;
        $currency->set($flag, false);

        $this->assertSaveRefused($currency, 'ocadm_currency_primary_state');
        $this->assertSame($this->originalPrimary, $this->primaryId());
    }

    public static function hiddenPrimaryProvider(): array
    {
        return ['inactive' => ['active'], 'invisible' => ['visible']];
    }

    public function testUnflaggingTheOnlyPrimaryIsRefused(): void
    {
        /** @var Currency $primary */
        $primary = \XF::em()->find('OpenCredits\Credits:Currency', $this->originalPrimary);
        $primary->is_primary = false;

        $this->assertSaveRefused($primary, 'ocadm_currency_primary_required');
        $this->assertSame($this->originalPrimary, $this->primaryId());
    }

    public function testSwitchingPrimaryClearsOthersAndSeedsDemurrage(): void
    {
        $currency = $this->createCurrency();
        $this->assertSame($this->originalPrimary, $this->transact->primaryCurrencyId());

        $currency->is_primary = true;
        $currency->save();

        $this->assertSame(
            [$currency->currency_id],
            array_map('intval', $this->db->fetchAllColumn(
                'SELECT currency_id FROM xf_oc_currency WHERE is_primary = 1'
            ))
        );
        $this->assertSame($currency->currency_id, $this->transact->primaryCurrencyId());
        $this->assertSame(\XF::$time, (int)$this->db->fetchOne(
            'SELECT last_run FROM xf_oc_inflation WHERE currency_id = ?',
            $currency->currency_id
        ));
    }

    public function testSwitchingPrimaryCopiesBalancesWithoutRebuildingThem(): void
    {
        $currency = $this->createCurrency();
        // A cached balance with no ledger row: a full rebuild would drop it.
        $this->insertBalance($currency->currency_id, 12.34);

        $currency->is_primary = true;
        $currency->save();

        $this->assertSame('12.34', $this->db->fetchOne(
            'SELECT oc_credits FROM xf_user WHERE user_id = ?',
            $this->userId
        ));
        $this->assertSame('12.34', $this->db->fetchOne(
            'SELECT balance FROM xf_oc_balance WHERE user_id = ? AND currency_id = ?',
            [$this->userId, $currency->currency_id]
        ));
    }

    public function testDeletingThePrimaryIsRefused(): void
    {
        // A throwaway primary, so a lost guard cannot delete the forum's own.
        $currency = $this->createCurrency();
        $currency->is_primary = true;
        $currency->save();

        $this->assertDeleteRefused($currency, 'ocadm_currency_delete_primary');
    }

    /**
     * @dataProvider dependentRowProvider
     * @param array<string, mixed> $row
     */
    public function testDeletingACurrencyInUseIsRefused(string $table, array $row, string $phrase): void
    {
        $currency = $this->createCurrency();
        if (array_key_exists('user_id', $row)) {
            $row['user_id'] = $this->userId;
        }
        $this->db->insert($table, $row + ['currency_id' => $currency->currency_id]);

        $this->assertDeleteRefused($currency, $phrase);
    }

    public static function dependentRowProvider(): array
    {
        return [
            'earning event' => [
                'xf_oc_event',
                ['trigger' => 'oc_lifecycle_test', 'amount' => 1, 'active' => 0],
                'ocadm_currency_delete_events',
            ],
            'history' => [
                'xf_oc_transaction',
                ['user_id' => 0, 'amount' => 1, 'trigger' => 'oc_lifecycle_test', 'log_date' => 1],
                'ocadm_currency_delete_history',
            ],
            'redeem code' => [
                'xf_oc_code',
                ['code' => 'OCLIFECYCLETEST', 'amount' => 1],
                'ocadm_currency_delete_codes',
            ],
            'balance' => [
                'xf_oc_balance',
                ['user_id' => 0, 'balance' => 1],
                'ocadm_currency_delete_in_use',
            ],
            'snapshot' => [
                'xf_oc_snapshot',
                ['user_id' => 0, 'balance' => 1],
                'ocadm_currency_delete_in_use',
            ],
            'purchase' => [
                'xf_oc_charge',
                [
                    'content_type' => 'oc_test', 'content_id' => 1, 'user_id' => 0,
                    'author_user_id' => 0, 'amount' => 1, 'charge_date' => 1,
                ],
                'ocadm_currency_delete_in_use',
            ],
        ];
    }

    public function testDeletingAnUnusedCurrencySucceeds(): void
    {
        $currency = $this->createCurrency();
        $id = $currency->currency_id;

        $currency->delete();

        $this->assertFalse($this->column($id, 'currency_id'));
    }

    protected function assertSaveRefused(Currency $currency, string $phrase): void
    {
        try {
            $currency->save();
            $this->fail("Expected the save to be refused with $phrase.");
        } catch (PrintableException $e) {
            $this->assertPhrases([$phrase], $e);
        }
    }

    protected function assertDeleteRefused(Currency $currency, string $phrase): void
    {
        $id = $currency->currency_id;
        try {
            $currency->delete();
            $this->fail("Expected the delete to be refused with $phrase.");
        } catch (PrintableException $e) {
            $this->assertPhrases([$phrase], $e);
        }
        $this->assertSame($id, (int)$this->column($id, 'currency_id'));
    }

    /**
     * @param string[] $expected
     */
    protected function assertPhrases(array $expected, PrintableException $e): void
    {
        $this->assertSame($expected, array_map(static function ($message): string {
            return $message instanceof \XF\Phrase ? $message->getName() : (string)$message;
        }, array_values($e->getMessages())));
    }

    protected function createCurrency(): Currency
    {
        /** @var Currency $currency */
        $currency = \XF::em()->create('OpenCredits\Credits:Currency');
        $currency->title = self::TITLE;
        $currency->save();
        return $currency;
    }

    protected function insertBalance(int $currencyId, float $balance): void
    {
        $this->db->insert('xf_oc_balance', [
            'user_id' => $this->userId,
            'currency_id' => $currencyId,
            'balance' => $balance,
        ]);
    }

    protected function primaryId(): int
    {
        return (int)$this->db->fetchOne(
            'SELECT currency_id FROM xf_oc_currency WHERE is_primary = 1 LIMIT 1'
        );
    }

    protected function column(int $currencyId, string $column)
    {
        return $this->db->fetchOne(
            "SELECT $column FROM xf_oc_currency WHERE currency_id = ?",
            $currencyId
        );
    }

    protected function cleanup(): void
    {
        $ids = $this->db->fetchAllColumn(
            'SELECT currency_id FROM xf_oc_currency WHERE title = ?',
            self::TITLE
        );
        if (!$ids) {
            return;
        }
        $in = implode(',', array_map('intval', $ids));
        foreach ([
            'xf_oc_transaction',
            'xf_oc_balance',
            'xf_oc_snapshot',
            'xf_oc_charge',
            'xf_oc_code',
            'xf_oc_event',
            'xf_oc_inflation',
            'xf_oc_currency',
        ] as $table) {
            $this->db->query("DELETE FROM {$table} WHERE currency_id IN ({$in})");
        }
    }
}
