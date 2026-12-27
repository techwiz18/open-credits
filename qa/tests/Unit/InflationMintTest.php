<?php

declare(strict_types=1);

namespace OpenCredits\Credits\Tests\Unit;

use OpenCredits\Credits\Service\InflationMint;
use OpenCredits\Credits\Service\LedgerWrite;
use PHPUnit\Framework\TestCase;

/**
 * Shared member-mint orchestration: inflation settings/applicability, the
 * locked balance and faucet reads, the all-or-nothing verdict, the LedgerWrite
 * commit, and faucet tracking only after a successful commit.
 */
class InflationMintTest extends TestCase
{
    /**
     * @return array{0: InflationMint, 1: InflationMintTestDb, 2: InflationMintTestLedger}
     */
    private function makeMint(array $options = [], int $primaryId = 1, int $dayStart = 86400): array
    {
        $options += [
            'ocInflationEnabled' => true,
            'ocInflationBalanceCap' => 0,
            'ocInflationFaucetDaily' => 0,
            'ocInflationDemurrageRate' => 0,
            'ocInflationDemurrageDays' => 7,
        ];
        $db = new InflationMintTestDb();
        $ledger = new InflationMintTestLedger();
        $mint = new InflationMint(
            $db,
            (object)$options,
            static function () use ($primaryId): int {
                return $primaryId;
            },
            $ledger,
            static function () use ($dayStart): int {
                return $dayStart;
            }
        );

        return [$mint, $db, $ledger];
    }

    public function testAllOrNothingReturnsCappedWithoutCommitOrFaucetWrite(): void
    {
        [$mint, $db, $ledger] = $this->makeMint(['ocInflationBalanceCap' => 10]);
        $db->results['xf_oc_balance'] = 90.0;

        $verdict = $mint->commitAllOrNothing(7, 1, 20.0, 2, ['trigger' => 'redeem']);

        $this->assertSame('capped', $verdict);
        $this->assertSame([], $ledger->commits);
        $this->assertSame([], $db->writes);
    }

    public function testFaucetClampIsAllOrNothingToo(): void
    {
        [$mint, $db, $ledger] = $this->makeMint(['ocInflationFaucetDaily' => 4]);
        $db->results['xf_oc_balance'] = 0.0;
        $db->results['xf_oc_faucet'] = 1.0;

        $verdict = $mint->commitAllOrNothing(7, 1, 10.0, 2, ['trigger' => 'redeem']);

        $this->assertSame('capped', $verdict);
        $this->assertSame([], $ledger->commits);
        $this->assertSame([], $db->writes);
    }

    public function testFaucetOffCommitsThroughLedgerWithoutFaucetTracking(): void
    {
        [$mint, $db, $ledger] = $this->makeMint(['ocInflationBalanceCap' => 10]);
        $db->results['xf_oc_balance'] = 4.0;

        $verdict = $mint->commitAllOrNothing(7, 1, 5.0, 2, [
            'trigger' => 'redeem',
            'content_type' => 'code',
            'content_id' => 3,
            'note' => 'code #3',
        ]);

        $this->assertSame('ok', $verdict);
        $this->assertCount(1, $ledger->commits);
        $this->assertSame([
            'trigger' => 'redeem',
            'content_type' => 'code',
            'content_id' => 3,
            'note' => 'code #3',
            'currency_id' => 1,
            'legs' => [['user_id' => 7, 'amount' => 5.0]],
            'decimals' => 2,
        ], $ledger->commits[0]);
        $this->assertSame([], $db->writes);
        $this->assertCount(1, $db->reads, 'Only the locked balance is read when the faucet is off');
    }

    public function testFaucetOnRecordsOnlyAfterSuccessfulCommit(): void
    {
        [$mint, $db, $ledger] = $this->makeMint(['ocInflationFaucetDaily' => 4]);
        $db->results['xf_oc_balance'] = 0.0;
        $db->results['xf_oc_faucet'] = 1.0;

        $verdict = $mint->commitAllOrNothing(7, 1, 3.0, 2, ['trigger' => 'redeem']);

        $this->assertSame('ok', $verdict);
        $this->assertCount(1, $ledger->commits);
        $this->assertCount(1, $db->writes);
        $this->assertStringContainsString('xf_oc_faucet', $db->writes[0][0]);
        $this->assertSame([7, 1, 86400, 3.0], $db->writes[0][1]);
    }

    public function testFailedCommitRecordsNoFaucetRow(): void
    {
        [$mint, $db, $ledger] = $this->makeMint(['ocInflationFaucetDaily' => 4]);
        $db->results['xf_oc_balance'] = 0.0;
        $db->results['xf_oc_faucet'] = 1.0;
        $ledger->verdict = 'insufficient';

        $verdict = $mint->commitAllOrNothing(7, 1, 3.0, 2, ['trigger' => 'redeem']);

        $this->assertSame('insufficient', $verdict);
        $this->assertCount(1, $ledger->commits);
        $this->assertSame([], $db->writes);
    }

    public function testNonPrimaryCurrencyAndDisabledInflationBypassClamp(): void
    {
        [$secondary, $secondaryDb, $secondaryLedger] = $this->makeMint(
            ['ocInflationBalanceCap' => 1, 'ocInflationFaucetDaily' => 1],
            1
        );
        $this->assertSame('ok', $secondary->commitAllOrNothing(7, 2, 5.0, 2, ['trigger' => 'redeem']));
        $this->assertSame([], $secondaryDb->reads);
        $this->assertSame([], $secondaryDb->writes);
        $this->assertSame(2, $secondaryLedger->commits[0]['currency_id']);

        [$disabled, $disabledDb, $disabledLedger] = $this->makeMint([
            'ocInflationEnabled' => false,
            'ocInflationBalanceCap' => 1,
            'ocInflationFaucetDaily' => 1,
        ]);
        $this->assertSame('ok', $disabled->commitAllOrNothing(7, 1, 5.0, 2, ['trigger' => 'redeem']));
        $this->assertSame([], $disabledDb->reads);
        $this->assertSame([], $disabledDb->writes);
        $this->assertCount(1, $disabledLedger->commits);
    }

    public function testPartialCreditTrimsToCapAndTracksFaucetEvenWhenFaucetOff(): void
    {
        [$mint, $db, $ledger] = $this->makeMint(['ocInflationBalanceCap' => 10]);
        $db->results['xf_oc_balance'] = 7.0;
        $credited = null;

        $verdict = $mint->commitPartial(7, 1, 5.0, 2, [
            'trigger' => 'custom_bonus',
            'content_type' => 'post',
            'content_id' => 4,
            'note' => 'test note',
            'overdraft' => 'currency',
        ], true, $credited);

        $this->assertSame('ok', $verdict);
        $this->assertSame(3.0, $credited);
        $this->assertSame([
            'trigger' => 'custom_bonus',
            'content_type' => 'post',
            'content_id' => 4,
            'note' => 'test note',
            'overdraft' => 'currency',
            'currency_id' => 1,
            'legs' => [['user_id' => 7, 'amount' => 3.0]],
            'decimals' => 2,
        ], $ledger->commits[0]);
        $this->assertCount(1, $db->reads, 'Faucet off reads only the locked balance');
        $this->assertCount(1, $db->writes);
        $this->assertStringContainsString('xf_oc_faucet', $db->writes[0][0]);
        $this->assertSame([7, 1, 86400, 3.0], $db->writes[0][1]);
    }

    public function testPartialCreditClampToZeroLeavesNoRowsAndClearsCredited(): void
    {
        [$mint, $db, $ledger] = $this->makeMint(['ocInflationBalanceCap' => 10]);
        $db->results['xf_oc_balance'] = 10.0;
        $credited = 99.0;

        $verdict = $mint->commitPartial(7, 1, 5.0, 2, ['trigger' => 'custom_bonus'], true, $credited);

        $this->assertSame('zero', $verdict);
        $this->assertNull($credited);
        $this->assertSame([], $ledger->commits);
        $this->assertSame([], $db->writes);
    }

    public function testPartialCreditFaucetOnClampsAndRecordsCommittedAmount(): void
    {
        [$mint, $db, $ledger] = $this->makeMint(['ocInflationFaucetDaily' => 4]);
        $db->results['xf_oc_balance'] = 0.0;
        $db->results['xf_oc_faucet'] = 1.0;
        $credited = null;

        $verdict = $mint->commitPartial(7, 1, 5.0, 2, ['trigger' => 'custom_bonus'], true, $credited);

        $this->assertSame('ok', $verdict);
        $this->assertSame(3.0, $credited);
        $this->assertSame([['user_id' => 7, 'amount' => 3.0]], $ledger->commits[0]['legs']);
        $this->assertCount(2, $db->reads, 'Balance and today\'s faucet row are locked');
        $this->assertSame([7, 1, 86400, 3.0], $db->writes[0][1]);
    }

    public function testTrustedPartialAdjustmentBypassesInflationAndKeepsOverdraftPolicy(): void
    {
        [$mint, $db, $ledger] = $this->makeMint([
            'ocInflationBalanceCap' => 1,
            'ocInflationFaucetDaily' => 1,
        ]);
        $credited = null;

        $verdict = $mint->commitPartial(7, 1, 5.0, 2, [
            'trigger' => 'admin_adjust',
            'overdraft' => 'currency',
        ], false, $credited);

        $this->assertSame('ok', $verdict);
        $this->assertSame(5.0, $credited);
        $this->assertSame([], $db->reads);
        $this->assertSame([], $db->writes);
        $this->assertSame('currency', $ledger->commits[0]['overdraft']);
        $this->assertSame([['user_id' => 7, 'amount' => 5.0]], $ledger->commits[0]['legs']);
    }

    public function testNegativePartialAdjustmentSkipsInflationAndHasNoFaucetRow(): void
    {
        [$mint, $db, $ledger] = $this->makeMint([
            'ocInflationBalanceCap' => 1,
            'ocInflationFaucetDaily' => 4,
        ]);
        $credited = null;

        $verdict = $mint->commitPartial(7, 1, -5.0, 2, [
            'trigger' => 'admin_adjust',
            'overdraft' => 'currency',
        ], true, $credited);

        $this->assertSame('ok', $verdict);
        $this->assertSame(-5.0, $credited);
        $this->assertSame([], $db->reads);
        $this->assertSame([], $db->writes);
        $this->assertSame('currency', $ledger->commits[0]['overdraft']);
        $this->assertSame([['user_id' => 7, 'amount' => -5.0]], $ledger->commits[0]['legs']);
    }

    public function testFailedPartialCommitLeavesCreditedNullAndRecordsNoFaucet(): void
    {
        [$mint, $db, $ledger] = $this->makeMint(['ocInflationFaucetDaily' => 4]);
        $db->results['xf_oc_balance'] = 0.0;
        $db->results['xf_oc_faucet'] = 0.0;
        $ledger->verdict = 'insufficient';
        $credited = null;

        $verdict = $mint->commitPartial(7, 1, 3.0, 2, ['trigger' => 'custom_bonus'], true, $credited);

        $this->assertSame('insufficient', $verdict);
        $this->assertNull($credited);
        $this->assertCount(1, $ledger->commits);
        $this->assertSame([], $db->writes);
    }

    public function testDisabledOrNonPrimaryPartialBypassesInflationAndFaucet(): void
    {
        [$secondary, $secondaryDb, $secondaryLedger] = $this->makeMint(
            ['ocInflationBalanceCap' => 1, 'ocInflationFaucetDaily' => 1],
            1
        );
        $credited = null;
        $this->assertSame('ok', $secondary->commitPartial(
            7,
            2,
            5.0,
            2,
            ['trigger' => 'custom_bonus'],
            true,
            $credited
        ));
        $this->assertSame(5.0, $credited);
        $this->assertSame([], $secondaryDb->reads);
        $this->assertSame([], $secondaryDb->writes);
        $this->assertSame(2, $secondaryLedger->commits[0]['currency_id']);

        [$disabled, $disabledDb, $disabledLedger] = $this->makeMint([
            'ocInflationEnabled' => false,
            'ocInflationBalanceCap' => 1,
            'ocInflationFaucetDaily' => 1,
        ]);
        $credited = null;
        $this->assertSame('ok', $disabled->commitPartial(
            7,
            1,
            5.0,
            2,
            ['trigger' => 'custom_bonus'],
            true,
            $credited
        ));
        $this->assertSame(5.0, $credited);
        $this->assertSame([], $disabledDb->reads);
        $this->assertSame([], $disabledDb->writes);
        $this->assertCount(1, $disabledLedger->commits);
    }

    public function testSettingsAndApplicabilityComeFromOneModule(): void
    {
        [$mint] = $this->makeMint([
            'ocInflationBalanceCap' => -5,
            'ocInflationFaucetDaily' => 12,
            'ocInflationDemurrageRate' => 150,
            'ocInflationDemurrageDays' => 0,
        ], 3);

        $this->assertSame([
            'enabled' => true,
            'cap' => 0.0,
            'faucet' => 12.0,
            'rate' => 100.0,
            'days' => 1,
        ], $mint->settings());
        $this->assertTrue($mint->applies(3));
        $this->assertFalse($mint->applies(1));
        $this->assertFalse($mint->applies(0));
    }
}

class InflationMintTestDb
{
    /** @var array<int, array{0: string, 1: array<int, mixed>}> */
    public array $reads = [];

    /** @var array<int, array{0: string, 1: array<int, mixed>}> */
    public array $writes = [];

    /** @var array<string, mixed> */
    public array $results = [];

    /**
     * @param array<int, mixed> $params
     * @return mixed
     */
    public function fetchOne($sql, array $params = [])
    {
        $this->reads[] = [(string)$sql, $params];
        foreach ($this->results as $needle => $value) {
            if (strpos((string)$sql, (string)$needle) !== false) {
                return $value;
            }
        }
        return 0;
    }

    /**
     * @param array<int, mixed> $params
     */
    public function query($sql, array $params = []): void
    {
        $this->writes[] = [(string)$sql, $params];
    }
}

class InflationMintTestLedger extends LedgerWrite
{
    /** @var array<int, array<string, mixed>> */
    public array $commits = [];

    public string $verdict = 'ok';

    public function __construct()
    {
    }

    public function commit(array $movement, ?array &$applied = null): string
    {
        $this->commits[] = $movement;
        if ($this->verdict === 'ok') {
            $applied = [];
            foreach ($movement['legs'] as $leg) {
                $applied[] = [
                    'user_id' => (int)$leg['user_id'],
                    'amount' => (float)$leg['amount'],
                    'content_id' => $leg['content_id'] ?? null,
                ];
            }
        }
        return $this->verdict;
    }
}
