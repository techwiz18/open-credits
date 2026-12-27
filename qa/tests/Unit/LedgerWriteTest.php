<?php

declare(strict_types=1);

namespace OpenCredits\Credits\Tests\Unit;

use OpenCredits\Credits\Service\LedgerWrite;
use OpenCredits\Credits\Service\RequestCache;
use PHPUnit\Framework\TestCase;

/**
 * The ledger row shape: column-width truncation, defaults for optional
 * movement fields, and the per-leg content_id (a transfer writes the other
 * member's id on each leg). Rebuild queries are checked here with a recording
 * DB stub; commit()'s locks and deltas are covered by the integration suite
 * through the public Transact methods.
 */
class LedgerWriteTest extends TestCase
{
    protected function setUp(): void
    {
        RequestCache::reset();
    }

    protected function tearDown(): void
    {
        RequestCache::reset();
    }

    protected function movement(array $overrides = []): array
    {
        return array_merge([
            'currency_id' => 1,
            'trigger' => 'transfer',
            'legs' => [],
        ], $overrides);
    }

    public function testDefaultsFillEveryOptionalColumn(): void
    {
        $row = LedgerWrite::buildRow($this->movement(), ['user_id' => 7, 'amount' => -5.0], 1000);

        $this->assertSame([
            'user_id' => 7,
            'currency_id' => 1,
            'amount' => -5.0,
            'trigger' => 'transfer',
            'content_type' => '',
            'content_id' => 0,
            'event_id' => 0,
            'note' => '',
            'log_date' => 1000,
        ], $row);
    }

    public function testLegContentIdOverridesMovementContentId(): void
    {
        $movement = $this->movement(['content_type' => 'charge', 'content_id' => 99]);

        $from = LedgerWrite::buildRow($movement, ['user_id' => 1, 'amount' => -5.0, 'content_id' => 2], 1000);
        $to = LedgerWrite::buildRow($movement, ['user_id' => 2, 'amount' => 5.0, 'content_id' => 1], 1000);
        $fallback = LedgerWrite::buildRow($movement, ['user_id' => 3, 'amount' => 5.0, 'content_id' => null], 1000);

        $this->assertSame(2, $from['content_id']);
        $this->assertSame(1, $to['content_id']);
        $this->assertSame(99, $fallback['content_id']);
    }

    public function testStringColumnsAreTruncatedToTheirWidth(): void
    {
        $movement = $this->movement([
            'trigger' => str_repeat('t', 60),
            'content_type' => str_repeat('c', 40),
            'note' => str_repeat('n', 300),
        ]);

        $row = LedgerWrite::buildRow($movement, ['user_id' => 1, 'amount' => 1.0], 1000);

        $this->assertSame(50, strlen($row['trigger']));
        $this->assertSame(25, strlen($row['content_type']));
        $this->assertSame(255, strlen($row['note']));
    }

    public function testEventIdIsCarriedForBackfillRows(): void
    {
        $row = LedgerWrite::buildRow(
            $this->movement(['trigger' => 'post', 'event_id' => 12, 'content_type' => 'post']),
            ['user_id' => 1, 'amount' => 4.0],
            1000
        );

        $this->assertSame(12, $row['event_id']);
        $this->assertSame('post', $row['content_type']);
    }

    public function testRebuildBalancesRebuildsEveryMemberAndResyncsMirror(): void
    {
        $db = new LedgerWriteRebuildDbStub(3);
        $cache = RequestCache::instance();
        $cache->storeBalances(7, true, [['currency_id' => 1, 'balance' => '1.00']]);
        $ledger = new LedgerWrite($db, static function (): int {
            return 1;
        }, $cache);

        $this->assertSame(3, $ledger->rebuildBalances());
        $this->assertFalse($cache->hasBalances(7, true), 'A rebuild drops cached balances');
        $this->assertCount(3, $db->queries);
        $this->assertStringContainsString('DELETE FROM xf_oc_balance', $db->queries[0][0]);
        $this->assertSame([], $db->queries[0][1]);
        $this->assertStringContainsString('INSERT INTO xf_oc_balance', $db->queries[1][0]);
        $this->assertSame([], $db->queries[1][1]);
        $this->assertStringContainsString('SET u.oc_credits', $db->queries[2][0]);
        $this->assertSame([1], $db->queries[2][1]);
    }

    public function testRebuildBalancesScopesToOneUserRange(): void
    {
        $db = new LedgerWriteRebuildDbStub(2);
        $ledger = new LedgerWrite($db, static function (): int {
            return 1;
        }, RequestCache::instance());

        $this->assertSame(2, $ledger->rebuildBalances(10, 20));
        $this->assertCount(3, $db->queries);
        $this->assertStringContainsString('WHERE user_id > ? AND user_id <= ?', $db->queries[0][0]);
        $this->assertSame([10, 20], $db->queries[0][1]);
        $this->assertSame([10, 20, 10, 20], $db->queries[1][1]);
        $this->assertStringContainsString('WHERE u.user_id > ? AND u.user_id <= ?', $db->queries[2][0]);
        $this->assertSame([1, 10, 20], $db->queries[2][1]);
    }
}

class LedgerWriteRebuildDbStub
{
    public int $rows;

    /** @var array<int, array{0: string, 1: array<int, mixed>}> */
    public array $queries = [];

    public function __construct(int $rows)
    {
        $this->rows = $rows;
    }

    /**
     * @param array<int, mixed> $params
     * @return object
     */
    public function query($sql, array $params = [])
    {
        $this->queries[] = [(string)$sql, $params];
        $rows = $this->rows;
        return new class($rows) {
            private int $rows;

            public function __construct(int $rows)
            {
                $this->rows = $rows;
            }

            public function rowsAffected(): int
            {
                return $this->rows;
            }
        };
    }
}
